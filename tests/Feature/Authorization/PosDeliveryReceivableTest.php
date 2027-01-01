<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class PosDeliveryReceivableTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Product $product;

    private int $location;

    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['id' => 1, 'name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => 1, 'phone' => '3125550011']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->location = Data::insert('inventory_locations', ['name' => 'Almacén sintético', 'code' => 'DEBT-TEST', 'type' => 'warehouse']);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Producto de prueba', 'sku' => 'DEBT-1', 'description' => '', 'unit' => 'pz', 'sale_price' => '10.00', 'product_role_id' => 1, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false])->save();
        app(InventoryMovementService::class)->record($this->product->id, 10, null, $this->location, 'adjustment_in', $this->actor->id, 'Saldo sintético');
        $this->actingAs($this->actor, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
    }

    private function prepare(): array
    {
        $draft = $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertCreated()->json('data');
        $draft = $this->putJson('/api/cashier/drafts/'.$draft['uuid'], [
            'request_id' => (string) Str::uuid(), 'revision' => $draft['revision'], 'date' => now()->toDateString(),
            'location_id' => $this->location, 'client_name' => 'Cliente de entrega', 'client_phone' => '3125550099', 'client_address' => 'Domicilio sintético 123', 'shipping_cost' => '2.00',
            'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->product->id, 'quantity' => '2', 'price_tier' => 'unit', 'captured_name' => $this->product->name, 'unit_price' => '10.00', 'reference_price' => '10.00', 'price_state' => 'registered']],
        ])->assertOk()->json('data');

        return [$draft, ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'expected_total_cents' => 2200, 'cash_received_cents' => 0, 'transfer_received_cents' => 0, 'method' => 'pending', 'physical_stock_confirmed' => true]];
    }

    public function test_delivery_is_a_definitive_sale_with_debt_and_an_unpaid_printable_and_public_receipt(): void
    {
        [$draft, $body] = $this->prepare();
        $url = '/api/cashier/drafts/'.$draft['uuid'].'/confirm';
        $sale = $this->postJson($url, $body)->assertOk()->assertJsonPath('data.sale.status', 'completed')->assertJsonPath('data.receipt.amount_cents', 0)->assertJsonPath('data.receipt.total_cents', 2200)->assertJsonPath('data.receipt.balance_due_cents', 2200)->assertJsonPath('data.receipt.payment_status', 'pending')->assertJsonPath('data.receipt.change_cents', 0)->json('data');
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.sale.id', $sale['sale']['id']);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('pos_sale_receivables', 1);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => '8.000']);
        $this->assertDatabaseHas('cashier_receipts', ['sale_id' => $sale['sale']['id'], 'amount_cents' => 0]);
        $pdf = $this->get('/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf')->assertOk();
        $text = (new Parser)->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('PENDIENTE DE PAGO', $text);
        $this->assertStringContainsString('VENTA NO PAGADA', $text);
        $link = $this->postJson('/api/cashier/receipt-share', ['type' => 'sale', 'id' => (string) $sale['sale']['id']])->assertOk()->json('data.url');
        $this->get($link)->assertOk()->assertSee('PENDIENTE DE PAGO')->assertSee('Saldo por cobrar')->assertDontSee('Cobrado:');
        $this->getJson('/api/cashier/receivables')->assertOk()->assertJsonPath('data.0.sale_id', $sale['sale']['id'])->assertJsonPath('data.0.total_cents', 2200);
    }

    public function test_settlement_collects_once_without_repeating_the_sale_or_stock_issue(): void
    {
        [$draft, $body] = $this->prepare();
        $sale = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertOk()->json('data');
        $movements = DB::table('inventory_movements')->count();
        $payment = ['request_id' => (string) Str::uuid(), 'method' => 'cash', 'expected_total_cents' => 2200, 'cash_received_cents' => 2500, 'transfer_received_cents' => 0];
        $url = '/api/cashier/sales/'.$sale['sale']['id'].'/settle';
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.payment_status', 'paid')->assertJsonPath('data.receipt.balance_due_cents', 0)->assertJsonPath('data.receipt.change_cents', 300)->assertJsonPath('data.receipt.amount_cents', 2200);
        $this->postJson($url, $payment)->assertOk();
        $this->postJson($url, array_replace($payment, ['request_id' => (string) Str::uuid()]))->assertUnprocessable();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('inventory_movements', $movements);
        $this->assertDatabaseHas('cashier_receipts', ['sale_id' => $sale['sale']['id'], 'amount_cents' => 0, 'method' => 'pending']);
        $this->getJson('/api/cashier/receivables')->assertOk()->assertJsonCount(0, 'data');
        $pdf = $this->get('/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf')->assertOk();
        $this->assertStringNotContainsString('PENDIENTE DE PAGO', (new Parser)->parseContent($pdf->getContent())->getText());
    }

    public function test_pending_delivery_cannot_hide_a_cash_payment(): void
    {
        [$draft, $body] = $this->prepare();
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', array_replace($body, ['cash_received_cents' => 2200]))->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('pos_sale_receivables', 0);
    }

    public function test_pending_delivery_requires_contact_details_and_rejects_a_partial_settlement(): void
    {
        [$draft, $body] = $this->prepare();
        DB::table('pos_drafts')->where('uuid', $draft['uuid'])->update(['client_address' => '']);
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
        DB::table('pos_drafts')->where('uuid', $draft['uuid'])->update(['client_address' => 'Domicilio sintético']);
        $sale = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertOk()->json('data');
        $this->postJson('/api/cashier/sales/'.$sale['sale']['id'].'/settle', ['request_id' => (string) Str::uuid(), 'method' => 'cash', 'expected_total_cents' => 2200, 'cash_received_cents' => 100, 'transfer_received_cents' => 0])->assertUnprocessable();
        $this->assertDatabaseHas('pos_sale_receivables', ['sale_id' => $sale['sale']['id'], 'paid_at' => null]);
    }

    public function test_an_employee_cannot_collect_another_employees_sale_without_access(): void
    {
        [$draft, $body] = $this->prepare();
        $sale = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertOk()->json('data');
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550022']);
        $this->actingAs($other, 'api')->getJson('/api/cashier/receivables')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($other, 'api')->postJson('/api/cashier/sales/'.$sale['sale']['id'].'/settle', ['request_id' => (string) Str::uuid(), 'method' => 'cash', 'expected_total_cents' => 2200, 'cash_received_cents' => 2200, 'transfer_received_cents' => 0])->assertNotFound();
        $this->assertDatabaseHas('pos_sale_receivables', ['sale_id' => $sale['sale']['id'], 'paid_at' => null]);
    }

    public function test_a_cancelled_sale_no_longer_has_a_collectible_balance(): void
    {
        [$draft, $body] = $this->prepare();
        $sale = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertOk()->json('data');
        $id = $this->postJson('/api/cashier/sales/'.$sale['sale']['id'].'/cancellation-requests', ['request_id' => (string) Str::uuid(), 'reason' => 'El cliente canceló el envío'])->assertOk()->json('data.id');
        $reviewer = User::factory()->create(['role_id' => 1, 'phone' => '3125550022']);
        $this->actingAs($reviewer, 'api')->postJson('/api/cashier/cancellation-requests/'.$id.'/approve', ['reason' => 'Cancelación independiente autorizada'])->assertOk();
        $this->actingAs($this->actor, 'api')->getJson('/api/cashier/receivables')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/cashier/sales/'.$sale['sale']['id'])->assertOk()->assertJsonPath('data.receipt.balance_due_cents', 0)->assertJsonPath('data.receipt.payment_status', 'cancelled');
        $this->postJson('/api/cashier/sales/'.$sale['sale']['id'].'/settle', ['request_id' => (string) Str::uuid(), 'method' => 'cash', 'expected_total_cents' => 2200, 'cash_received_cents' => 2200, 'transfer_received_cents' => 0])->assertUnprocessable();
    }

    public function test_cash_register_counts_no_income_until_the_debt_is_actually_collected(): void
    {
        $this->seed(\Database\Seeders\MissingRolesSeeder::class);
        $this->actor->forceFill(['authorization_version' => 2])->save();
        DB::table('authorization_role_assignments')->insert(['user_id' => $this->actor->id, 'role_id' => Role::where('canonical_key', 'root')->value('id'), 'scope_type' => 'global', 'scope_id' => null, 'granted_by' => $this->actor->id, 'reason' => 'Prueba de deuda de envío', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('0', 64)]);
        $register = $this->postJson('/api/cashier/registers', ['name' => 'Caja sintética', 'location_id' => $this->location])->assertOk()->json('data');
        $this->postJson('/api/cashier/shifts', ['uuid' => (string) Str::uuid(), 'register_id' => $register['id'], 'opening_cents' => 0])->assertOk();
        [$draft, $body] = $this->prepare();
        $sale = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertOk()->json('data');
        $this->assertSame(0, (int) DB::table('pos_shift_documents')->sum('cash_cents'));
        $payment = ['request_id' => (string) Str::uuid(), 'method' => 'mixed', 'expected_total_cents' => 2200, 'cash_received_cents' => 2000, 'transfer_received_cents' => 500];
        $url = '/api/cashier/sales/'.$sale['sale']['id'].'/settle';
        $this->postJson($url, $payment)->assertOk();
        $this->postJson($url, $payment)->assertOk();
        $this->assertSame(1700, (int) DB::table('pos_shift_documents')->sum('cash_cents'));
        $this->assertSame(500, (int) DB::table('pos_shift_documents')->sum('transfer_cents'));
        $this->assertDatabaseCount('pos_shift_documents', 2);
    }

    public function test_sale_editor_cannot_replace_receivable_payment_or_change_its_balance(): void
    {
        [$draft, $payment] = $this->prepare();
        $id = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $payment)->assertOk()->json('data.sale.id');
        $movements = DB::table('inventory_movements')->count();
        $body = ['expected_revision' => 0, 'client_name' => 'Cliente de entrega', 'discount' => '0.00', 'tax' => '0.00', 'reason' => 'Prueba de límites', 'items' => [['product_id' => $this->product->id, 'quantity' => '2', 'unit_price' => '10.00']], 'payment' => ['cash_received_cents' => 2200, 'transfer_received_cents' => 0, 'card_received_cents' => 0]];
        $this->getJson('/api/sales/'.$id.'/editor')->assertOk()->assertJsonPath('data.can_correct_payment', false);
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable();
        unset($body['payment']);
        $body['items'][0]['quantity'] = '3';
        $this->putJson('/api/sales/'.$id.'/correction', $body)->assertUnprocessable();
        $this->assertDatabaseHas('pos_sale_receivables', ['sale_id' => $id, 'total_cents' => 2200, 'paid_at' => null]);
        $this->assertDatabaseCount('sale_revisions', 0);
        $this->assertSame($movements, DB::table('inventory_movements')->count());
    }
}
