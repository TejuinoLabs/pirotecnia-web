<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosDraftTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $location;

    private Product $priced;

    private Product $missing;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3120000000']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin, 'api');
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Punto autorizado', 'code' => 'RESOLVE', 'type' => 'warehouse']);
        $this->priced = $this->product('P1', '10.00');
        $this->missing = $this->product('P2', '0.00');
        app(InventoryMovementService::class)->record($this->priced->id, 3, null, $this->location, 'adjustment_in', $this->admin->id, 'Saldo real de la prueba');
    }

    private function product(string $sku, string $price): Product
    {
        $p = new Product;
        $p->forceFill(['name' => 'Producto '.$sku, 'description' => '', 'sku' => $sku, 'unit' => 'caja', 'product_role_id' => 1, 'requires_document_review' => false, 'is_sellable' => true, 'tracks_inventory' => true, 'sale_price' => $price])->save();

        return $p;
    }

    private function sale(Product $p, array $line = []): array
    {
        return ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [array_replace(['product_id' => $p->id, 'quantity' => '5'], $line)]];
    }

    private function openDraft(): array
    {
        return $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertCreated()->json('data');
    }

    private function body(array $draft, array $extra = []): array
    {
        return array_replace(['request_id' => (string) Str::uuid(), 'revision' => $draft['revision'], 'date' => now()->toDateString(), 'location_id' => $this->location,
            'client_name' => 'Cliente sintético', 'client_address' => 'Dato sintético de prueba', 'client_permit' => 'Prueba',
            'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->priced->id, 'price_tier' => 'unit', 'captured_name' => 'Nombre capturado', 'quantity' => '5', 'unit_price' => '10.00', 'reference_price' => '10.00', 'price_state' => 'registered']]], $extra);
    }

    private function payment(array $draft): array
    {
        return ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 10000, 'expected_total_cents' => 5000, 'physical_stock_confirmed' => true];
    }

    public function test_cart_retention_is_off_by_default_and_requires_admin_permission(): void
    {
        $draft = $this->openDraft();
        $this->assertFalse($draft['preserve_cart']);
        $retained = $this->putJson('/api/cashier/drafts/'.$draft['uuid'], $this->body($draft, ['preserve_cart' => true]))->assertOk()->assertJsonPath('data.preserve_cart', true)->json('data');
        $this->assertDatabaseHas('inventory_audits', ['action' => 'pos_cart_retention_changed']);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'settings.manage']);
        $this->putJson('/api/cashier/drafts/'.$draft['uuid'], $this->body($retained, ['preserve_cart' => true]))->assertForbidden();
        $this->putJson('/api/cashier/drafts/'.$draft['uuid'], $this->body($retained, ['preserve_cart' => false]))->assertOk()->assertJsonPath('data.preserve_cart', false);
    }

    public function test_draft_survives_reload_and_idempotent_save_without_catalog_stock_or_sale_writes(): void
    {
        $draft = $this->openDraft();
        $body = $this->body($draft);
        $url = '/api/cashier/drafts/'.$draft['uuid'];
        $saved = $this->putJson($url, $body)->assertOk()->assertJsonPath('data.totals.known_total_cents', 5000)->json('data');
        $this->putJson($url, $body)->assertOk()->assertJsonPath('data', $saved);
        $this->getJson('/api/cashier/drafts/current')->assertOk()->assertJsonPath('data.draft.client_address', 'Dato sintético de prueba')->assertJsonPath('data.draft.items.0.captured_name', 'Nombre capturado');
        $this->assertDatabaseCount('pos_draft_items', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_two_tabs_and_changed_idempotency_body_cannot_overwrite_newer_cart(): void
    {
        $draft = $this->openDraft();
        $body = $this->body($draft);
        $url = '/api/cashier/drafts/'.$draft['uuid'];
        $this->putJson($url, $body)->assertOk();
        $this->putJson($url, array_replace($body, ['request_id' => (string) Str::uuid()]))->assertConflict()->assertJsonPath('code', 'DRAFT_REVISION_CONFLICT');
        $body['client_name'] = 'Cambio obsoleto';
        $this->putJson($url, $body)->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_CONFLICT');
        $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid()])->assertConflict();
    }

    public function test_confirm_reload_and_retry_produce_one_sale_receipt_and_pending_reconciliation(): void
    {
        $draft = $this->openDraft();
        $url = '/api/cashier/drafts/'.$draft['uuid'];
        $saved = $this->putJson($url, $this->body($draft))->assertOk()->json('data');
        $receipt = $this->postJson($url.'/confirm', $this->payment($saved))->assertOk()->assertJsonPath('data.receipt.change_cents', 5000)->json('data.receipt');
        $this->getJson('/api/cashier/drafts/current')->assertOk()->assertJsonPath('data.draft.status', 'confirmed');
        $this->postJson($url.'/confirm')->assertOk()->assertJsonPath('data.receipt', $receipt);
        $this->postJson($url.'/confirm', array_replace($this->payment($saved), ['cash_received_cents' => 20000]))->assertConflict();
        $this->putJson($url, array_replace($this->body($saved), ['items' => []]))->assertConflict();
        $this->deleteJson($url)->assertConflict();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['quantity' => 2, 'status' => 'pending']);
        $this->assertDatabaseHas('inventory_audits', ['action' => 'pos_physical_stock_confirmed']);
        $this->assertDatabaseHas('sales', ['client_address' => 'Dato sintético de prueba']);
        $this->assertStringNotContainsString('cash_received_cents', DB::table('pos_drafts')->value('payment_request'));
    }

    public function test_price_changes_and_pending_or_provisional_lines_cannot_be_charged(): void
    {
        $draft = $this->openDraft();
        $url = '/api/cashier/drafts/'.$draft['uuid'];
        $saved = $this->putJson($url, $this->body($draft))->assertOk()->json('data');
        $this->priced->forceFill(['sale_price' => '11.00'])->save();
        $this->postJson($url.'/confirm', $this->payment($saved))->assertUnprocessable()->assertJsonPath('code', 'DRAFT_BLOCKED');
        $this->assertDatabaseCount('sales', 0);
        $body = $this->body($saved);
        unset($body['items'][0]['product_id']);
        $body['items'][0]['unit_price'] = null;
        $saved = $this->putJson($url, $body)->assertOk()->assertJsonPath('data.can_confirm', false)->json('data');
        $this->postJson($url.'/confirm', $this->payment($saved))->assertUnprocessable();
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_stock_shortage_does_not_require_physical_confirmation_and_retries_once(): void
    {
        $draft = $this->openDraft();
        $url = '/api/cashier/drafts/'.$draft['uuid'];
        $saved = $this->putJson($url, $this->body($draft))->assertOk()->json('data');
        $payment = $this->payment($saved);
        unset($payment['physical_stock_confirmed']);
        $this->postJson($url.'/confirm', $payment)->assertOk()
            ->assertJsonPath('data.receipt.physical_stock_confirmed', false)
            ->assertJsonPath('data.receipt.amount_cents', 5000);
        $this->postJson($url.'/confirm', $payment)->assertOk();
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $this->priced->id, 'quantity' => 2, 'status' => 'pending']);
        $this->assertDatabaseMissing('inventory_audits', ['action' => 'pos_physical_stock_confirmed']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->priced->id, 'location_id' => $this->location, 'quantity' => 0]);
    }

    public function test_insufficient_cash_leaves_no_partial_sale(): void
    {
        $draft = $this->openDraft();
        $url = '/api/cashier/drafts/'.$draft['uuid'];
        $saved = $this->putJson($url, $this->body($draft))->assertOk()->json('data');
        $this->postJson($url.'/confirm', array_replace($this->payment($saved), ['cash_received_cents' => 1]))->assertUnprocessable();
        $this->assertDatabaseHas('pos_drafts', ['uuid' => $draft['uuid'], 'status' => 'open', 'payment_request' => null]);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_draft_is_private_and_revoked_permissions_or_scope_prevent_access_and_confirmation(): void
    {
        $draft = $this->openDraft();
        $url = '/api/cashier/drafts/'.$draft['uuid'];
        $this->putJson($url, $this->body($draft))->assertOk();
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3120000010']);
        $this->actingAs($other, 'api');
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/confirm')->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->actingAs($this->admin, 'api');
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'prices.view']);
        $this->getJson('/api/cashier/drafts/current')->assertForbidden();
    }

    public function test_devices_and_accounts_are_isolated_and_suspension_allows_new_cart(): void
    {
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        $this->withHeader('X-POS-Device', $a);
        $first = $this->openDraft();
        $this->withHeader('X-POS-Device', $b);
        $this->getJson('/api/cashier/drafts/current')->assertOk()->assertJsonPath('data.draft', null);
        $second = $this->openDraft();
        $this->getJson('/api/cashier/drafts/'.$first['uuid'])->assertNotFound();
        $this->withHeader('X-POS-Device', $a);
        $this->getJson('/api/cashier/drafts/current')->assertJsonPath('data.draft.uuid', $first['uuid']);
        $this->postJson('/api/cashier/drafts/'.$first['uuid'].'/suspend')->assertOk();
        $third = $this->openDraft();
        $this->postJson('/api/cashier/drafts/'.$first['uuid'].'/resume')->assertUnprocessable();
        $this->deleteJson('/api/cashier/drafts/'.$third['uuid'])->assertOk();
        $this->postJson('/api/cashier/drafts/'.$first['uuid'].'/resume')->assertOk();
        $other = User::factory()->create(['role_id' => $this->admin->role_id, 'phone' => '3125550002']);
        $this->actingAs($other, 'api')->getJson('/api/cashier/drafts/'.$first['uuid'])->assertNotFound();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('pos_drafts', 3);
    }

    public function test_legacy_draft_is_claimed_explicitly_and_never_auto_restored_on_new_device(): void
    {
        $old = $this->openDraft();
        $this->withHeader('X-POS-Device', (string) Str::uuid());
        $this->getJson('/api/cashier/drafts/current')->assertJsonPath('data.draft', null);
        $this->getJson('/api/cashier/drafts/legacy')->assertJsonCount(1, 'data.drafts');
        $this->postJson('/api/cashier/drafts/'.$old['uuid'].'/claim')->assertOk()->assertJsonPath('data.status', 'suspended');
        $revision = DB::table('pos_drafts')->where('uuid', $old['uuid'])->value('revision');
        $this->postJson('/api/cashier/drafts/'.$old['uuid'].'/claim')->assertOk()->assertJsonPath('data.revision', $revision);
        $this->postJson('/api/cashier/drafts/'.$old['uuid'].'/resume')->assertOk();
        $this->getJson('/api/cashier/drafts/current')->assertJsonPath('data.draft.uuid', $old['uuid']);
    }

    public function test_customer_phone_duplicates_normalize_and_search_supports_email_phone_identifier(): void
    {
        $type = InventoryData::insert('client_types', ['name' => 'Público', 'description' => 'Tipo registrado']);
        $body = ['request_id' => (string) Str::uuid(), 'name' => 'Cliente sintético', 'phone' => '+52 312 555 1234', 'email' => 'prueba@example.test', 'address' => 'Dirección de prueba', 'client_type_id' => $type, 'active' => true];
        $id = $this->postJson('/api/cashier/customers', $body)->assertOk()->json('data.id');
        $this->postJson('/api/cashier/customers', array_replace($body, ['request_id' => (string) Str::uuid(), 'email' => 'otro@example.test', 'phone' => '312-555-1234']))->assertUnprocessable()->assertJsonPath('code', 'CUSTOMER_DUPLICATE');
        foreach (['prueba@example.test', '3125551234', 'Cliente'] as $query) {
            $this->getJson('/api/cashier/customers?q='.urlencode($query))->assertOk()->assertJsonPath('data.customers.0.id', $id);
        }
        $this->getJson('/api/cashier/customers/'.$id)->assertJsonPath('data.email', 'prueba@example.test')->assertJsonPath('data.address', 'Dirección de prueba');
    }

    public function test_legacy_payment_claim_preserves_request_and_confirms_only_once(): void
    {
        $d = $this->openDraft();
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], $this->body($d))->assertOk()->json('data');
        $payment = $this->payment($d);
        DB::table('pos_drafts')->where('uuid', $d['uuid'])->update(['status' => 'payment_pending', 'payment_request' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($payment, JSON_THROW_ON_ERROR))]);
        $this->withHeader('X-POS-Device', (string) Str::uuid());
        $this->getJson('/api/cashier/drafts/legacy')->assertJsonCount(1, 'data.drafts');
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/claim')->assertOk()->assertJsonPath('data.status', 'payment_pending')->assertJsonPath('data.confirmation', $payment);
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $payment)->assertOk();
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $payment)->assertOk();
        $this->assertDatabaseCount('sales', 1);
    }
}
