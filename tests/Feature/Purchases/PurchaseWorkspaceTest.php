<?php

namespace Tests\Feature\Purchases;

use App\Models\Purchase;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Inventory\PurchaseReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PurchaseWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin);
    }

    private function payload(): array
    {
        $role = DB::table('product_roles')->insertGetId(['name' => 'Producto']);
        $product = app(ProductCatalogService::class)->save(['name' => 'Producto autorizado', 'product_role_id' => $role, 'unit' => 'pz'], $this->admin->id);

        return ['administrative_only' => true, 'purchase_date' => '2026-12-07', 'tax' => 0, 'items' => [['product_id' => $product['id'], 'quantity' => 2, 'unit_cost' => 0]]];
    }

    public function test_dedicated_pages_replace_the_purchase_modal_and_keep_authorization(): void
    {
        $purchase = app(PurchaseReceiptService::class)->create($this->payload(), $this->admin->id);
        foreach (['/panel/purchases', '/panel/purchases/create', '/panel/purchases/create?import=pdf', '/panel/purchases/'.$purchase['purchase']['id'].'/edit', '/panel/purchases/'.$purchase['purchase']['id']] as $path) {
            $this->get($path)->assertOk()->assertSee('purchaseWorkspace()', false)->assertDontSee('id="operation-dialog"', false);
        }
        $reader = User::factory()->create(['role_id' => Role::create(['name' => 'purchase_reader', 'permissions_configured' => true])->id, 'phone' => '3120000002']);
        DB::table('inventory_permissions')->insert(['user_id' => $reader->id, 'permission' => 'purchases.view']);
        $this->actingAs($reader)->get('/panel/purchases')->assertOk()->assertDontSee('Nueva compra');
        $this->get('/panel/purchases/create')->assertForbidden();
        $this->postJson('/inventory/operations/purchases', $this->payload())->assertForbidden();
        $this->postJson('/inventory/operations/purchases/'.$purchase['purchase']['id'].'/receive', [])->assertForbidden();
    }

    public function test_metrics_use_the_same_filters_and_pagination_as_the_list(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $p = new Purchase;
            $p->forceFill(['user_id' => $this->admin->id, 'date' => $i < 18 ? '2026-12-07' : '2025-12-07', 'supplier_name' => 'Proveedor', 'status' => $i < 16 ? 'ordered' : 'confirmed', 'uses_operational_inventory' => $i < 16, 'subtotal' => 0, 'tax' => 0, 'total' => 0])->save();
        }
        $this->getJson('/inventory/operations/purchases')->assertOk()->assertJsonPath('total', 20)->assertJsonCount(15, 'data')->assertJsonPath('metrics.total', 20)->assertJsonPath('metrics.current', 16)->assertJsonPath('metrics.historical', 4)->assertJsonPath('metrics.pending', 16);
        $this->getJson('/inventory/operations/purchases?origin=historical&date_from=2026-01-01&q=Proveedor')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('metrics.total', 2)->assertJsonPath('metrics.current', 0)->assertJsonPath('metrics.historical', 2);
        $this->getJson('/inventory/operations/purchases?status=confirmed')->assertOk()->assertJsonPath('metrics.total', 4);
        $this->getJson('/inventory/operations/purchases?q=ausente')->assertOk()->assertJsonPath('metrics.total', 0)->assertJsonPath('metrics.current', 0);
        $this->getJson('/inventory/operations/purchases?date_from=2026-12-07&date_to=2025-12-07')->assertUnprocessable();
    }

    public function test_admin_capture_has_explicit_zero_without_receiving_and_receipt_is_independent(): void
    {
        $payload = $this->payload();
        $this->postJson('/inventory/operations/purchases', collect($payload)->except('tax')->all())->assertUnprocessable()->assertJsonValidationErrors('tax');
        $location = InventoryData::insert('inventory_locations', ['name' => 'Principal', 'code' => 'MAIN', 'type' => 'warehouse']);
        $this->postJson('/inventory/operations/purchases', [...$payload, 'status' => 'received', 'warehouse_location_id' => $location])->assertUnprocessable();
        $response = $this->postJson('/inventory/operations/purchases', $payload)->assertCreated()->assertJsonPath('purchase.status', 'ordered');
        $id = $response->json('purchase.id');
        $this->assertEquals(0, $response->json('purchase.total'));
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->putJson('/inventory/operations/purchases/'.$id, ['notes' => 'Documento revisado', 'tax' => 16])->assertOk()->assertJsonPath('purchase.total', 16);
        $this->postJson('/inventory/operations/purchases/'.$id.'/receive', ['warehouse_location_id' => $location, 'items' => [['purchase_item_id' => $response->json('items.0.id'), 'quantity' => 1]]])->assertOk()->assertJsonPath('purchase.status', 'partial');
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->putJson('/inventory/operations/purchases/'.$id, ['items' => $payload['items']])->assertUnprocessable();
        $this->deleteJson('/inventory/operations/purchases/'.$id)->assertOk()->assertJsonPath('purchase.status', 'cancelled');
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_shared_stock_lines_keep_independent_costs_and_source_descriptions_when_edited(): void
    {
        $payload = $this->payload();
        $product = $payload['items'][0]['product_id'];
        $payload['items'] = [
            ['product_id' => $product, 'quantity' => 2, 'unit_cost' => 140, 'source_description' => 'CAÑON GARRA'],
            ['product_id' => $product, 'quantity' => 3, 'unit_cost' => 150, 'source_description' => 'CAÑON HULK'],
        ];
        $result = $this->postJson('/inventory/operations/purchases', $payload)->assertCreated()->assertJsonPath('purchase.total', 730)->assertJsonCount(2, 'items');
        $id = $result->json('purchase.id');
        $this->putJson('/inventory/operations/purchases/'.$id, ['items' => $payload['items'], 'notes' => 'Existencias compartidas'])
            ->assertOk()->assertJsonPath('purchase.total', 730)->assertJsonPath('items.0.source_description', 'CAÑON GARRA')->assertJsonPath('items.1.source_description', 'CAÑON HULK');
        $this->assertDatabaseCount('operational_purchase_items', 2);
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_historical_concepts_are_read_without_rewriting_zero_totals(): void
    {
        $payload = $this->payload();
        $purchase = Purchase::create(['user_id' => $this->admin->id, 'date' => '2025-12-07', 'status' => 'confirmed']);
        $purchase->products()->attach($payload['items'][0]['product_id'], ['quantity' => 3, 'price' => 0]);
        $presentation = DB::table('product_presentations')->insertGetId(['product_id' => $payload['items'][0]['product_id'], 'name' => 'Caja histórica', 'multiplier_to_base' => 10, 'is_active' => true, 'sku' => 'HIST', 'barcode' => 'HIST']);
        DB::table('purchase_items')->insert(['purchase_id' => $purchase->id, 'product_presentation_id' => $presentation, 'quantiy' => 2]);
        $this->getJson('/inventory/operations/purchases/'.$purchase->id)->assertOk()->assertJsonPath('legacy_items.0.quantity', 3)->assertJsonPath('legacy_items.0.unit_cost', 0)->assertJsonPath('legacy_items.0.source', 'products')->assertJsonPath('legacy_items.1.unit_cost', null)->assertJsonPath('legacy_items.1.quantity', 2)->assertJsonPath('legacy_items.1.source', 'purchase_items');
        $this->assertDatabaseHas('purchases', ['id' => $purchase->id, 'total' => 0, 'uses_operational_inventory' => false, 'status' => 'confirmed']);
        $this->putJson('/inventory/operations/purchases/'.$purchase->id, ['tax' => 10])->assertUnprocessable();
        $this->assertDatabaseCount('operational_purchase_items', 0);
        $this->assertDatabaseCount('purchase_receipts', 0);
    }
}
