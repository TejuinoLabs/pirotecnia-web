<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaleCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $first;

    private Product $second;

    private int $location;

    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['id' => 1, 'name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3125554421']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin, 'api');
        Data::insert('product_roles', ['name' => 'Mercancía']);
        $this->location = Data::insert('inventory_locations', ['name' => 'Almacén de correcciones', 'code' => 'CORRECTION', 'type' => 'warehouse']);
        $this->first = new Product;
        $this->first->forceFill(['name' => 'Cañón original', 'description' => 'Prueba', 'sku' => 'COR-A', 'unit' => 'pz', 'sale_price' => '10.00', 'product_role_id' => 1, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false])->save();
        $this->second = $this->first->replicate();
        $this->second->forceFill(['name' => 'Artículo sustituto', 'sku' => 'COR-B', 'sale_price' => '5.00'])->save();
        foreach ([$this->first, $this->second] as $p) {
            app(InventoryMovementService::class)->record($p->id, 20, null, $this->location, 'adjustment_in', $this->admin->id, 'Saldo sintético de prueba');
        }
    }

    private function sale(): int
    {
        return $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Venta al público', 'warehouse_location_id' => $this->location, 'cash_received_cents' => 2000, 'method' => 'cash', 'items' => [['product_id' => $this->first->id, 'quantity' => '2']]])->assertCreated()->json('data.sale.id');
    }

    private function body(int $revision = 0): array
    {
        return ['expected_revision' => $revision, 'client_name' => 'José de prueba', 'client_phone' => '3125550098', 'client_email' => 'cliente@example.test', 'client_address' => 'Dirección de prueba', 'client_permit' => 'PG de prueba', 'discount' => '0.00', 'tax' => '0.00', 'notes' => 'Corrección', 'reason' => 'Sustitución acordada', 'items' => [['product_id' => $this->second->id, 'quantity' => '4', 'unit_price' => '5.00', 'price_tier' => 'unit']]];
    }

    public function test_admin_changes_products_and_client_with_stock_history_and_current_pdf(): void
    {
        $id = $this->sale();
        $oldItem = DB::table('operational_sale_items')->where('sale_id', $id)->value('id');
        $url = '/api/sales/'.$id;
        $key = (string) Str::uuid();
        $this->withHeader('Idempotency-Key', $key)->putJson($url.'/correction', $this->body())->assertOk()->assertJsonPath('data.sale.client_name', 'José de prueba')->assertJsonPath('data.sale.edit_revision', 1)->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.product_id', $this->second->id);
        $this->withHeader('Idempotency-Key', $key)->putJson($url.'/correction', $this->body())->assertOk();
        $this->assertDatabaseCount('sale_revisions', 1);
        $this->assertDatabaseHas('operational_sale_items', ['id' => $oldItem, 'sale_revision' => 0]);
        $this->assertSame(20.0, (float) DB::table('inventory_balances')->where('product_id', $this->first->id)->value('quantity'));
        $this->assertSame(16.0, (float) DB::table('inventory_balances')->where('product_id', $this->second->id)->value('quantity'));
        $this->assertSame(2000, (int) DB::table('cashier_receipts')->value('amount_cents'));
        $snapshot = json_decode(Crypt::decryptString(DB::table('sale_revisions')->value('snapshot')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Cañón original', $snapshot['receipt_before']['items'][0]['product_name']);
        $pdf = $this->get($url.'/receipt.pdf?inline=1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('inline;', $pdf->headers->get('Content-Disposition'));
        $parser = new \Smalot\PdfParser\Parser;
        $text = $parser->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('José de prueba', $text);
        $this->assertStringContainsString('Artículo sustituto', $text);
        $original = $this->get($url.'/receipt.pdf?revision=0')->assertOk();
        $this->assertStringContainsString('Cañón original', $parser->parseContent($original->getContent())->getText());
        DB::table('sales')->where('id', $id)->update(['status' => 'cancelled']);
        $cancelled = $this->get($url.'/receipt.pdf?revision=0')->assertOk();
        $this->assertStringContainsString('CANCELADA', $parser->parseContent($cancelled->getContent())->getText());
    }

    public function test_web_editor_changes_only_quantity_with_blank_customer_contacts_and_retries_safely(): void
    {
        $presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($this->first);
        $id = $this->postJson('/api/cashier/sales', [
            'request_id' => (string) Str::uuid(), 'date' => now()->toDateString(),
            'client_name' => 'Venta al público', 'warehouse_location_id' => $this->location,
            'cash_received_cents' => 2000, 'method' => 'cash',
            'items' => [['product_id' => $this->first->id, 'presentation_id' => $presentation, 'quantity' => '2']],
        ])->assertCreated()->json('data.sale.id');
        $this->actingAs($this->admin, 'web');
        $url = '/inventory/operations/sales/'.$id;
        $editor = $this->getJson($url.'/editor')->assertOk()->json('data');
        $line = $editor['items'][0];
        $body = [
            'expected_revision' => $editor['sale']['edit_revision'],
            'client_name' => $editor['sale']['client_name'], 'client_phone' => '', 'client_email' => '',
            'client_address' => '', 'client_permit' => '', 'notes' => '', 'reason' => '',
            'discount' => '0.00', 'tax' => '0.00', 'physical_stock_confirmed' => false,
            'items' => [[
                'product_id' => $line['product_id'], 'presentation_id' => $line['presentation_id'],
                'price_tier' => $line['price_tier'], 'quantity' => '3', 'unit_price' => (string) $line['unit_price'],
            ]],
        ];
        $key = (string) Str::uuid();
        $this->withHeader('Idempotency-Key', $key)->putJson($url.'/correction', $body)
            ->assertOk()->assertJsonPath('data.sale.edit_revision', 1)
            ->assertJsonPath('data.sale.total', 30)->assertJsonPath('data.sale.client_phone', '')
            ->assertJsonPath('data.sale.client_email', '')
            ->assertJsonPath('data.items.0.price_origin', 'admin_correction');
        $this->withHeader('Idempotency-Key', $key)->putJson($url.'/correction', $body)->assertOk();
        $this->assertDatabaseCount('sale_revisions', 1);
        $this->assertSame(17.0, (float) DB::table('inventory_balances')->where('product_id', $this->first->id)->value('quantity'));
        $this->assertSame(2000, (int) DB::table('cashier_receipts')->where('sale_id', $id)->value('amount_cents'));
    }

    public static function emptyCustomerContacts(): array
    {
        return [
            'name and phone without email' => ['3125550123', ''],
            'name without phone or email' => ['', ''],
            'explicit null contacts' => [null, null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emptyCustomerContacts')]
    public function test_web_editor_saves_customer_contacts_with_empty_optional_fields_and_retries_safely(?string $phone, ?string $email): void
    {
        $id = $this->sale();
        $movements = DB::table('inventory_movements')->count();
        $items = DB::table('operational_sale_items')->where('sale_id', $id)->count();
        $this->actingAs($this->admin, 'web');
        $url = '/inventory/operations/sales/'.$id;
        $editor = $this->getJson($url.'/editor')->assertOk()->json('data');
        $line = $editor['items'][0];
        $body = [
            'expected_revision' => $editor['sale']['edit_revision'],
            'client_name' => 'María de prueba', 'client_phone' => $phone, 'client_email' => $email,
            'client_address' => '', 'client_permit' => '', 'notes' => '', 'reason' => '',
            'discount' => (string) $editor['sale']['discount'], 'tax' => (string) $editor['sale']['tax'],
            'physical_stock_confirmed' => false,
            'items' => [[
                'product_id' => $line['product_id'], 'presentation_id' => $line['presentation_id'],
                'price_tier' => $line['price_tier'], 'quantity' => (string) $line['quantity'],
                'unit_price' => (string) $line['unit_price'],
            ]],
        ];
        $key = (string) Str::uuid();
        foreach (range(1, 2) as $attempt) {
            $this->withHeader('Idempotency-Key', $key)->putJson($url.'/correction', $body)
                ->assertOk()->assertJsonPath('data.sale.client_name', 'María de prueba')
                ->assertJsonPath('data.sale.client_phone', $phone ?? '')
                ->assertJsonPath('data.sale.client_email', '')->assertJsonPath('data.sale.edit_revision', 1);
        }
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertSame($items, DB::table('operational_sale_items')->where('sale_id', $id)->count());
        $this->assertDatabaseCount('cashier_customer_revisions', 1);
        $this->assertDatabaseCount('sale_revisions', 1);
        $this->assertSame(2000, (int) DB::table('cashier_receipts')->where('sale_id', $id)->value('amount_cents'));
        $receipt = Data::json(DB::table('cashier_receipts')->where('sale_id', $id)->value('receipt'));
        $this->assertSame('María de prueba', $receipt['customer']['name']);
        $this->assertSame($phone ?? '', $receipt['customer']['phone']);
        $pdf = $this->get($url.'/receipt.pdf')->assertOk();
        $text = (new \Smalot\PdfParser\Parser)->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('María de prueba', $text);
        if ($phone) {
            $this->assertStringContainsString($phone, $text);
        }
    }

    public function test_admin_recalculates_new_total_up_and_down_and_pdf_uses_latest_amount(): void
    {
        $id = $this->sale();
        $body = $this->body();
        $body['items'] = [['product_id' => $this->first->id, 'quantity' => '3', 'unit_price' => '10.00', 'price_tier' => 'unit']];
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertOk()->assertJsonPath('data.sale.total', 30);
        $receipt = Data::json(DB::table('cashier_receipts')->value('receipt'));
        $this->assertSame(3000, $receipt['total_cents']);
        $this->assertSame(2000, (int) DB::table('cashier_receipts')->value('amount_cents'));
        $pdf = $this->get('/api/sales/'.$id.'/receipt.pdf')->assertOk();
        $this->assertStringContainsString('30.00', (new \Smalot\PdfParser\Parser)->parseContent($pdf->getContent())->getText());
        $body['expected_revision'] = 1;
        $body['items'][0]['quantity'] = '1';
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertOk()->assertJsonPath('data.sale.total', 10);
        $this->assertSame(19.0, (float) DB::table('inventory_balances')->where('product_id', $this->first->id)->value('quantity'));
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseCount('sale_revisions', 2);
    }

    public function test_corrections_keep_shortage_references_without_deleting_items_or_inventing_stock(): void
    {
        $id = $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Pedido con faltante', 'warehouse_location_id' => $this->location, 'cash_received_cents' => 25000, 'physical_stock_confirmed' => true, 'method' => 'cash', 'items' => [['product_id' => $this->first->id, 'quantity' => '25']]])->assertCreated()->json('data.sale.id');
        $oldItem = DB::table('operational_sale_items')->where('sale_id', $id)->value('id');
        $this->assertDatabaseHas('sale_stock_reconciliations', ['sale_item_id' => $oldItem, 'status' => 'pending']);
        $body = $this->body();
        $body['items'][0]['quantity'] = '50';
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable()->assertJsonPath('code', 'PHYSICAL_STOCK_CONFIRMATION_REQUIRED');
        $body['physical_stock_confirmed'] = true;
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertOk();
        $this->assertDatabaseHas('sale_stock_reconciliations', ['sale_item_id' => $oldItem, 'status' => 'cancelled']);
        $this->assertDatabaseHas('operational_sale_items', ['id' => $oldItem]);
        $body['expected_revision'] = 1;
        $body['items'] = [['product_id' => $this->first->id, 'quantity' => '25', 'unit_price' => '10.00', 'price_tier' => 'unit']];
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertOk()->assertJsonCount(1, 'data.items');
        $this->assertSame(0.0, (float) DB::table('inventory_balances')->where('product_id', $this->first->id)->value('quantity'));
        $this->assertSame(20.0, (float) DB::table('inventory_balances')->where('product_id', $this->second->id)->value('quantity'));
        $this->assertDatabaseCount('operational_sale_items', 3);
        $this->assertSame(1, DB::table('sale_stock_reconciliations')->where('status', 'pending')->count());
    }

    public function test_price_discount_and_tax_changes_recalculate_without_inventory_movements(): void
    {
        $id = $this->sale();
        $before = DB::table('inventory_movements')->count();
        $record = DB::table('cashier_receipts')->where('sale_id', $id)->first();
        $receipt = Data::json($record->receipt);
        $receipt['items'][0]['unit_weight_kg'] = '0.100';
        $receipt['items'][0]['total_weight_kg'] = '0.200';
        DB::table('cashier_receipts')->where('id', $record->id)->update(['receipt' => json_encode($receipt)]);
        $body = $this->body();
        $body['items'] = [['product_id' => $this->first->id, 'quantity' => '2', 'unit_price' => '12.50', 'price_tier' => 'unit']];
        $body['discount'] = '1.00';
        $body['tax'] = '2.00';
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertOk()->assertJsonPath('data.sale.total', 26);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $updated = Data::json(DB::table('cashier_receipts')->where('sale_id', $id)->value('receipt'));
        $this->assertSame(2600, $updated['total_cents']);
        $this->assertSame('24.00', $updated['items'][0]['subtotal']);
        $this->assertSame('0.200', $updated['items'][0]['total_weight_kg']);
        $this->assertDatabaseCount('operational_sale_items', 2);
    }

    public function test_client_only_edit_does_not_change_stock_and_repeated_stale_edits_fail(): void
    {
        $id = $this->sale();
        $before = DB::table('inventory_movements')->count();
        $body = $this->body();
        $body['items'] = [['product_id' => $this->first->id, 'quantity' => '2', 'unit_price' => '10.00', 'price_tier' => 'unit']];
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertOk()->assertJsonPath('data.sale.edit_revision', 1);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable()->assertJsonPath('code', 'SALE_REVISION_CONFLICT');
        $this->assertDatabaseCount('sale_revisions', 1);
    }

    public function test_manager_permission_does_not_grant_admin_correction_and_invalid_edits_roll_back(): void
    {
        $id = $this->sale();
        $role = Role::create(['name' => 'sale-manager-test', 'permissions_configured' => true]);
        foreach (['sales.manage', 'sales.view'] as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }
        $other = User::factory()->create(['role_id' => $role->id, 'phone' => '3125554422']);
        $this->actingAs($other, 'api')->putJson('/api/sales/'.$id.'/correction', $this->body())->assertForbidden();
        $this->getJson('/api/sales/'.$id.'/editor')->assertForbidden();
        $this->actingAs($this->admin, 'api');
        $bad = $this->body();
        $bad['items'][0]['quantity'] = '0';
        $this->putJson('/api/sales/'.$id.'/correction', $bad)->assertUnprocessable();
        $this->assertDatabaseCount('sale_revisions', 0);
        $this->getJson('/api/sales/'.$id)->assertJsonPath('sale.edit_revision', 0);
    }

    public function test_pending_cancellation_cannot_be_bypassed_by_an_edit(): void
    {
        $id = $this->sale();
        Data::insert('sale_cancellation_requests', ['sale_id' => $id, 'requested_by' => $this->admin->id, 'request_id' => (string) Str::uuid(), 'status' => 'pending', 'reason' => 'Revisión de cancelación']);
        $this->putJson('/api/sales/'.$id.'/correction', $this->body())->assertUnprocessable();
        $this->assertDatabaseCount('sale_revisions', 0);
    }

    public function test_editor_keeps_registered_inactive_product_and_presentation_without_changing_the_sale(): void
    {
        $presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($this->first);
        $id = $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Venta al público', 'warehouse_location_id' => $this->location, 'cash_received_cents' => 2000, 'method' => 'cash', 'items' => [['product_id' => $this->first->id, 'presentation_id' => $presentation, 'quantity' => '2']]])->assertCreated()->json('data.sale.id');
        $this->assertSame($presentation, (int) DB::table('operational_sale_items')->where('sale_id', $id)->value('presentation_id'));
        $unused = DB::table('product_presentations')->where('id', $presentation)->first();
        $extra = (array) $unused;
        unset($extra['id']);
        $extra['name'] = 'Otra presentación retirada';
        $extra['is_active'] = false;
        $extra['sku'] = 'COR-UNUSED';
        $extra['inventory_product_id'] = $this->second->id;
        $other = DB::table('product_presentations')->insertGetId($extra);
        DB::table('product_presentations')->where('id', $presentation)->update(['is_active' => false]);
        DB::table('products')->where('id', $this->first->id)->update(['active' => false]);
        $before = DB::table('sales')->find($id);
        $movements = DB::table('inventory_movements')->count();
        $editor = $this->getJson('/api/sales/'.$id.'/editor')->assertOk()->json('data');
        $this->assertTrue(collect($editor['products'])->contains('id', $this->first->id));
        $this->assertTrue(collect($editor['presentations'])->contains('id', $presentation));
        $this->assertFalse(collect($editor['presentations'])->contains('id', $other));
        $this->assertSame($presentation, (int) $editor['items'][0]['presentation_id']);
        $this->assertSame($this->first->id, (int) $editor['items'][0]['product_id']);
        $this->assertEquals($before, DB::table('sales')->find($id));
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertDatabaseCount('sale_revisions', 0);
    }

    public function test_general_administrative_sale_has_printable_pdf_without_a_fake_payment(): void
    {
        $id = $this->postJson('/api/sales', ['date' => now()->toDateString(), 'client_name' => 'Cliente de documento', 'status' => 'completed', 'warehouse_location_id' => $this->location, 'items' => [['product_id' => $this->first->id, 'quantity' => '1', 'unit_price' => '10.00']]])->assertCreated()->json('sale.id');
        $pdf = $this->get('/api/sales/'.$id.'/receipt.pdf?inline=1')->assertOk();
        $text = (new \Smalot\PdfParser\Parser)->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('Cliente de documento', $text);
        $this->assertStringContainsString('Esta nota no acredita un cobro', $text);
        $this->assertDatabaseCount('cashier_receipts', 0);
    }

    public function test_sale_recovers_omitted_products_and_corrects_cash_card_transfer_once(): void
    {
        $id = $this->sale();
        $body = $this->body();
        $body['items'] = [
            ['product_id' => $this->first->id, 'quantity' => '2', 'unit_price' => '10.00'],
            ['product_id' => $this->second->id, 'quantity' => '2', 'unit_price' => '5.00'],
        ];
        $body['payment'] = ['cash_received_cents' => 1500, 'transfer_received_cents' => 500, 'card_received_cents' => 1500, 'card_reference' => 'EXTERNAL-SYNTHETIC-1', 'card_payment_confirmed' => true];
        $key = (string) Str::uuid();
        $url = '/api/sales/'.$id.'/correction';
        $this->withHeader('Idempotency-Key', $key)->putJson($url, $body)->assertOk()
            ->assertJsonPath('data.payment.change_cents', 500)
            ->assertJsonPath('data.payment.payment_breakdown.cash_cents', 1000)
            ->assertJsonPath('data.registered_payment_cents', 3000);
        $this->withHeader('Idempotency-Key', $key)->putJson($url, $body)->assertOk();
        $this->assertDatabaseCount('sale_revisions', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertSame(18.0, (float) DB::table('inventory_balances')->where('product_id', $this->first->id)->value('quantity'));
        $this->assertSame(18.0, (float) DB::table('inventory_balances')->where('product_id', $this->second->id)->value('quantity'));
        $snapshot = json_decode(Crypt::decryptString(DB::table('sale_revisions')->value('snapshot')), true);
        $this->assertSame(2000, $snapshot['receipt_before']['amount_cents']);
        $this->assertSame('cash', $snapshot['receipt_before']['method']);
        $pdf = $this->get('/api/sales/'.$id.'/receipt.pdf')->assertOk();
        $text = (new \Smalot\PdfParser\Parser)->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('Tarjeta externa: 15.00', $text);
        $this->assertStringContainsString('30.00', $text);
    }

    public function test_card_payment_requires_evidence_and_failed_correction_rolls_back_stock_and_revision(): void
    {
        $id = $this->sale();
        $body = $this->body();
        $body['payment'] = [];
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable();
        $body['payment'] = ['cash_received_cents' => 1000, 'transfer_received_cents' => 0, 'card_received_cents' => 1000];
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable();
        $this->assertDatabaseCount('sale_revisions', 0);
        $this->assertDatabaseHas('sales', ['id' => $id, 'edit_revision' => 0]);
        $this->assertSame(20.0, (float) DB::table('inventory_balances')->where('product_id', $this->second->id)->value('quantity'));
        $body['payment'] += ['card_reference' => 'SYNTH-2', 'card_payment_confirmed' => true];
        $body['payment']['transfer_received_cents'] = 1100;
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable();
        $this->assertDatabaseCount('sale_revisions', 0);
        $body['payment']['transfer_received_cents'] = 0;
        $body['reason'] = '';
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable();
    }

    public function test_payment_correction_appends_shift_delta_and_closed_shift_rejects_every_change(): void
    {
        $id = $this->sale();
        $register = Data::insert('pos_registers', ['location_id' => $this->location, 'name' => 'Caja sintética']);
        $shift = Data::insert('pos_shifts', ['uuid' => (string) Str::uuid(), 'register_id' => $register, 'location_id' => $this->location, 'owner_id' => $this->admin->id, 'opening_cents' => 0, 'opened_at' => now()]);
        DB::table('pos_shift_documents')->insert(['shift_id' => $shift, 'document_type' => 'sale', 'document_id' => $id, 'cash_cents' => 2000, 'transfer_cents' => 0, 'created_at' => now()]);
        $body = $this->body();
        $body['payment'] = ['cash_received_cents' => 500, 'transfer_received_cents' => 500, 'card_received_cents' => 1000, 'card_reference' => 'SYNTH-SHIFT', 'card_payment_confirmed' => true];
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertOk();
        $this->assertDatabaseHas('pos_shift_documents', ['document_type' => 'sale', 'document_id' => $id, 'cash_cents' => 2000]);
        $this->assertSame(500, (int) DB::table('pos_shift_documents')->sum('cash_cents'));
        $this->assertSame(1000, (int) DB::table('pos_shift_documents')->sum('card_cents'));
        DB::table('pos_shifts')->where('id', $shift)->update(['status' => 'closed']);
        $body['expected_revision'] = 1;
        $body['payment']['cash_received_cents'] = 1000;
        $body['payment']['transfer_received_cents'] = 0;
        $body['items'][0]['quantity'] = '5';
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable();
        $this->assertDatabaseCount('sale_revisions', 1);
        $this->assertDatabaseCount('pos_shift_documents', 2);
        $this->assertDatabaseHas('sales', ['id' => $id, 'edit_revision' => 1, 'total' => 20]);
    }

    public function test_multiple_checkout_registers_three_methods_and_cash_change_idempotently(): void
    {
        $input = ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Pago combinado sintético', 'warehouse_location_id' => $this->location,
            'method' => 'multiple', 'cash_received_cents' => 1200, 'card_received_cents' => 800, 'transfer_received_cents' => 500,
            'card_reference' => 'SYNTHETIC-APPROVED', 'card_payment_confirmed' => true,
            'items' => [['product_id' => $this->first->id, 'quantity' => '2']]];
        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/cashier/sales', $input)->assertCreated()
                ->assertJsonPath('data.receipt.change_cents', 500)
                ->assertJsonPath('data.receipt.card_cents', 800)
                ->assertJsonPath('data.receipt.payment_breakdown.cash_cents', 700);
        }
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $input['request_id'] = (string) Str::uuid();
        $input['card_payment_confirmed'] = false;
        $this->postJson('/api/cashier/sales', $input)->assertUnprocessable();
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_payment_only_correction_does_not_move_inventory_and_rejects_hidden_components(): void
    {
        $id = $this->sale();
        $movements = DB::table('inventory_movements')->count();
        $body = $this->body();
        $body['items'] = [['product_id' => $this->first->id, 'quantity' => '2', 'unit_price' => '10.00']];
        $body['payment'] = ['cash_received_cents' => 500, 'transfer_received_cents' => 1500, 'card_received_cents' => 0];
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertOk()->assertJsonPath('data.payment.method', 'mixed');
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertDatabaseHas('cashier_receipts', ['sale_id' => $id, 'amount_cents' => 2000]);
        $body['expected_revision'] = 1;
        $body['payment']['other_cents'] = 500;
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable();
        $this->assertDatabaseCount('sale_revisions', 1);
    }

    public function test_shift_separates_external_card_from_cash_and_refund_offsets_each_medium(): void
    {
        $register = Data::insert('pos_registers', ['location_id' => $this->location, 'name' => 'Caja tarjeta externa']);
        $shift = Data::insert('pos_shifts', ['uuid' => (string) Str::uuid(), 'register_id' => $register, 'location_id' => $this->location, 'owner_id' => $this->admin->id, 'active_owner' => $this->admin->id, 'opening_cents' => 0, 'opened_at' => now()]);
        $receipt = ['payment_shift_id' => $shift, 'amount_cents' => 2000, 'transfer_received_cents' => 500, 'card_cents' => 1000, 'cash_received_cents' => 1000, 'change_cents' => 500];
        $service = app(\App\Services\Cashier\PosShiftService::class);
        $service->attach($this->admin, $this->location, 'sale', 101, $receipt);
        $this->assertDatabaseHas('pos_shift_documents', ['document_type' => 'sale', 'document_id' => 101, 'cash_cents' => 500, 'card_cents' => 1000, 'transfer_cents' => 500]);
        $service->attach($this->admin, $this->location, 'refund', 101, ['payment_shift_id' => $shift, 'amount_cents' => -2000, 'transfer_received_cents' => -500, 'card_cents' => -1000]);
        $this->assertSame(0, (int) DB::table('pos_shift_documents')->sum('cash_cents'));
        $this->assertSame(0, (int) DB::table('pos_shift_documents')->sum('card_cents'));
        $this->assertSame(0, (int) DB::table('pos_shift_documents')->sum('transfer_cents'));
    }
}
