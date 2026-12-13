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

class PosCatalogCaptureTest extends TestCase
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

    private function capture(array $extra = []): array
    {
        return array_replace([
            'request_id' => (string) Str::uuid(), 'location_id' => $this->location,
            'name' => 'Artículo nuevo identificado', 'sku' => 'NUEVO-1', 'unit' => 'caja',
            'product_role_id' => 1, 'unit_price' => '25.50', 'identity_confirmed' => true,
        ], $extra);
    }

    public function test_capture_without_sku_generates_one_and_replays_same_identity(): void
    {
        $body = $this->capture();
        unset($body['sku']);
        $created = $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->json('data');
        $this->assertMatchesRegularExpression('/^[0-9]{10}$/', $created['sku']);
        $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->assertJsonPath('data', $created);
        $this->assertDatabaseHas('products', ['id' => $created['product_id'], 'sku' => $created['sku']]);
        $this->assertDatabaseHas('product_presentations', ['id' => $created['presentation_id'], 'sku' => $created['sku']]);
        $this->assertDatabaseCount('products', 3);
    }

    public function test_capture_retry_lookup_and_paid_sale_keep_one_identity_receipt_and_no_fictitious_stock(): void
    {
        $body = $this->capture();
        $before = DB::table('inventory_movements')->count();
        $created = $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->json('data');
        $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->assertJsonPath('data', $created);
        $this->assertDatabaseCount('products', 3);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->assertDatabaseHas('products', ['id' => $created['product_id'], 'requires_document_review' => true]);
        $this->getJson('/api/cashier/context?location_id='.$this->location.'&q=NUEVO-1')->assertOk()->assertJsonPath('data.products.data.0.id', $created['product_id']);
        $sale = $this->sale(Product::findOrFail($created['product_id']), ['quantity' => '2']);
        $sale['cash_received_cents'] = 10000;
        $response = $this->postJson('/api/cashier/sales', $sale)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 5100)->assertJsonPath('data.receipt.change_cents', 4900);
        $this->postJson('/api/cashier/sales', $sale)->assertCreated()->assertJsonPath('data.receipt', $response->json('data.receipt'));
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $created['product_id'], 'quantity' => 2, 'status' => 'pending']);
        $this->assertSame($before, DB::table('inventory_movements')->where('movement_type', 'adjustment_in')->count());
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'pos_catalog_captured')->count());
    }

    public function test_existing_product_gets_only_a_new_presentation_and_can_be_sold(): void
    {
        $body = $this->capture(['product_id' => $this->priced->id, 'name' => 'Caja grande', 'sku' => 'CAJA-25']);
        unset($body['product_role_id']);
        $created = $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->json('data');
        $this->assertSame($this->priced->id, $created['catalog_product_id']);
        $this->assertNotNull($created['presentation_id']);
        $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->assertJsonPath('data', $created);
        $this->assertDatabaseCount('products', 3); // Existing inventory adapter design, not another catalog root.
        $this->assertSame(2, Product::whereNull('catalog_parent_id')->count());
        $this->assertEquals(10, $this->priced->fresh()->sale_price);
        $this->getJson('/api/cashier/context?location_id='.$this->location.'&q=CAJA-25')->assertOk()->assertJsonPath('data.products.data.0.id', $this->priced->id);
        $this->postJson('/api/cashier/sales', $this->sale(Product::findOrFail($created['product_id']), ['quantity' => '1', 'presentation_id' => $created['presentation_id']]))->assertCreated()->assertJsonPath('data.receipt.amount_cents', 2550);
    }

    public function test_candidates_require_explicit_duplicate_review_and_never_auto_link(): void
    {
        $this->getJson('/api/cashier/catalog-candidates?q=Producto')->assertOk()->assertJsonCount(2, 'data');
        $body = $this->capture(['name' => $this->priced->name]);
        $this->postJson('/api/cashier/catalog-capture', $body)->assertUnprocessable()->assertJsonPath('code', 'POSSIBLE_DUPLICATE');
        $this->assertDatabaseCount('products', 2);
        $body['duplicate_reviewed'] = true;
        $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated();
        $this->assertDatabaseCount('products', 3);
    }

    public function test_capture_rejects_invalid_identity_price_sku_and_location_without_writes(): void
    {
        foreach ([['identity_confirmed' => false], ['unit_price' => '0.00'], ['sku' => 'P1'], ['name' => '   '], ['product_role_id' => 999999]] as $extra) {
            $this->postJson('/api/cashier/catalog-capture', $this->capture($extra))->assertUnprocessable();
        }
        $this->postJson('/api/cashier/catalog-capture', $this->capture(['location_id' => 999999]))->assertNotFound();
        $this->priced->forceFill(['is_sellable' => false])->save();
        $this->postJson('/api/cashier/catalog-capture', $this->capture(['product_id' => $this->priced->id]))->assertUnprocessable();
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_cashier_without_catalog_permission_cannot_create_products(): void
    {
        $cashier = User::factory()->create(['role_id' => Role::where('name', 'cashier')->value('id'), 'phone' => '3120000001']);
        DB::table('authorization_scopes')->insert(['user_id' => $cashier->id, 'kind' => 'sale_location', 'resource_id' => $this->location]);
        DB::table('user_permission_denials')->insert(['user_id' => $cashier->id, 'permission' => 'sales.catalog.capture']);
        $this->actingAs($cashier, 'api');
        $this->postJson('/api/cashier/catalog-capture', $this->capture())->assertForbidden();
        $this->assertDatabaseCount('products', 2);
    }

    public function test_changed_payload_and_revoked_location_cannot_replay_capture(): void
    {
        $body = $this->capture();
        $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated();
        $this->postJson('/api/cashier/catalog-capture', array_replace($body, ['unit_price' => '30.00']))->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_CONFLICT');
        DB::table('inventory_locations')->where('id', $this->location)->update(['active' => false]);
        $this->postJson('/api/cashier/catalog-capture', $body)->assertNotFound();
    }
}
