<?php

namespace Tests\Feature\Authorization;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosContinuityTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->operator = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550339']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->operator, 'api');
        $this->withHeader('X-POS-Device', (string) Str::uuid());
    }

    public function test_recovery_keys_are_stable_per_user_device_and_private(): void
    {
        $a = $this->getJson('/api/cashier/recovery/bootstrap')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
        $b = $this->getJson('/api/cashier/recovery/bootstrap')->assertOk()->json('data');
        $this->assertSame($a['vault_key'], $b['vault_key']);
        $this->withHeader('X-POS-Device', (string) Str::uuid());
        $c = $this->getJson('/api/cashier/recovery/bootstrap')->assertOk()->json('data');
        $this->assertNotSame($a['vault_key'], $c['vault_key']);
    }

    public function test_no_cart_or_credentials_are_accepted_in_incident_logs(): void
    {
        Log::shouldReceive('channel')->with('pos_incidents')->andReturnSelf();
        Log::shouldReceive('warning')->once()->withArgs(function ($message, $context) {
            $encoded = json_encode($context);

            return $message === 'pos_client_incident' && ! str_contains($encoded, 'do-not-log') && ! str_contains($encoded, 'private@example.test') && ! str_contains($encoded, 'payload');
        });
        $id = 'POS-ABCDEF123456';
        $this->postJson('/api/cashier/incidents', ['incident_id' => $id, 'device' => (string) Str::uuid(), 'password' => 'do-not-log', 'events' => [['at' => time() * 1000, 'action' => 'price_save_failed', 'kind' => 'CSRF_EXPIRED', 'status' => 419, 'endpoint' => '/prices', 'payload' => ['client_email' => 'private@example.test', 'token' => 'do-not-log'], 'locks' => ['priceSaving' => false, 'secret' => 'do-not-log']]]])->assertOk()->assertJsonPath('data.incident_id', $id);

    }

    public function test_session_probe_confirms_identity_and_does_not_change_the_token(): void
    {
        $this->getJson('/api/cashier/session')->assertOk()->assertJsonPath('data.user_id', $this->operator->id)->assertJsonPath('data.backend_version', '2026.12.20-p0.1');
        $this->actingAs($this->operator, 'web')->withSession(['authorization_session_version' => $this->operator->session_version ?? 0, '_token' => 'stable-csrf'])->getJson('/inventory/operations/cashier/session')->assertOk()->assertJsonPath('data.csrf_token', 'stable-csrf');
    }

    public function test_throttle_buckets_separate_read_sync_catalog_and_financial(): void
    {
        config(['pos.continuity.limits.read' => 2]);
        $this->getJson('/api/cashier/customers?q=algo')->assertOk();
        $this->getJson('/api/cashier/customers?q=algo')->assertOk();
        $this->getJson('/api/cashier/customers?q=algo')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->getJson('/api/cashier/session')->assertOk();
    }

    public function test_catalog_throttle_keeps_financial_limit_independent(): void
    {
        config(['pos.continuity.limits.catalog' => 2, 'pos.continuity.limits.financial' => 1]);
        $this->postJson('/api/cashier/prices', [])->assertUnprocessable();
        $this->postJson('/api/cashier/prices', [])->assertUnprocessable();
        $this->postJson('/api/cashier/prices', [])->assertTooManyRequests();
        $this->postJson('/api/cashier/sales', [])->assertUnprocessable();
        $this->postJson('/api/cashier/sales', [])->assertTooManyRequests();
    }

    private function pricePayload(): array
    {
        $location = \App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'P0 sintético', 'code' => 'P0-TEST', 'type' => 'warehouse']);
        $type = \App\Services\Inventory\InventoryData::insert('client_types', ['name' => 'Público general', 'description' => 'Tarifa sintética']);
        $role = \App\Services\Inventory\InventoryData::insert('product_roles', ['name' => 'Mercancía']);
        $p = new \App\Models\Product;
        $p->forceFill(['name' => 'Producto P0 sintético', 'sku' => 'P0-TEST-SKU', 'description' => '', 'unit' => 'pza', 'product_role_id' => $role, 'sale_price' => '0.00', 'tracks_inventory' => false, 'is_sellable' => true, 'requires_document_review' => false])->save();

        return ['request_id' => (string) Str::uuid(), 'location_id' => $location, 'client_type_id' => $type, 'product_id' => $p->id, 'price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => '10.00'];
    }

    public function test_repeated_price_request_changes_catalog_once_without_inventory_movements(): void
    {
        $body = $this->pricePayload();
        $this->postJson('/api/cashier/prices', $body)->assertOk();
        $this->postJson('/api/cashier/prices', $body)->assertOk();
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('price_list_items')->count());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('inventory_audits')->where('action', 'pos_type_price_saved')->count());
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('inventory_movements')->count());
    }

    public function test_expired_csrf_is_rejected_then_safe_probe_allows_the_same_price_request(): void
    {
        $this->app->bind(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new \Tests\Support\EnforcedPosCsrf($this->app, $this->app['encrypter']));
        $this->actingAs($this->operator, 'web')->withSession(['authorization_session_version' => $this->operator->session_version ?? 0, '_token' => 'current-csrf']);
        $body = $this->pricePayload();
        $this->withHeader('X-CSRF-TOKEN', 'expired-csrf')->postJson('/inventory/operations/cashier/prices', $body)->assertStatus(419);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('price_list_items')->count());
        $token = $this->getJson('/inventory/operations/cashier/session')->assertOk()->json('data.csrf_token');
        $this->withHeader('X-CSRF-TOKEN', $token)->postJson('/inventory/operations/cashier/prices', $body)->assertOk();
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('price_list_items')->count());
    }

    public function test_financial_reconciliation_reads_committed_result_without_resubmitting_payment(): void
    {
        $body = $this->pricePayload();
        $this->postJson('/api/cashier/prices', $body)->assertOk();
        $payment = ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente sintético', 'warehouse_location_id' => $body['location_id'], 'client_type_id' => $body['client_type_id'], 'method' => 'cash', 'cash_received_cents' => 1000, 'physical_stock_confirmed' => true, 'items' => [['product_id' => $body['product_id'], 'quantity' => '1', 'price_tier' => 'unit']]];
        $sale = $this->postJson('/api/cashier/sales', $payment)->assertSuccessful()->json('data');
        $this->getJson('/api/cashier/recovery/requests/'.$payment['request_id'].'?location_id='.$body['location_id'])->assertOk()->assertJsonPath('data.state', 'CONFIRMED')->assertJsonPath('data.result.sale.id', $sale['sale']['id']);
        $this->getJson('/api/cashier/recovery/requests/'.Str::uuid().'?location_id='.$body['location_id'])->assertOk()->assertJsonPath('data.state', 'UNKNOWN');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('sales')->count());
    }
}
