<?php

namespace Tests\Feature\Purchases;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Cashier\PosPriceService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseRegistrationReceiptTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $location;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000781']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin);
        $roleId = DB::table('product_roles')->insertGetId(['name' => 'Material de prueba']);
        $this->product = app(ProductCatalogService::class)->save(['name' => 'Material recibido', 'product_role_id' => $roleId, 'unit' => 'paquete', 'tracks_inventory' => true, 'purchase_cost' => '3.00'], $this->admin->id)['id'];
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Destino de compra', 'code' => 'REG-COMPRA', 'type' => 'warehouse']);
    }

    private function payload(): array
    {
        return ['status' => 'received', 'purchase_date' => '2026-12-28', 'supplier_name' => 'Proveedor de prueba', 'tax' => '0.00', 'warehouse_location_id' => $this->location, 'items' => [
            ['product_id' => $this->product, 'quantity' => '2', 'unit_cost' => '5.00', 'source_description' => 'Primer concepto'],
            ['product_id' => $this->product, 'quantity' => '3', 'unit_cost' => '6.00', 'source_description' => 'Segundo concepto'],
        ]];
    }

    public function test_registering_a_purchase_receives_all_lines_at_destination_once(): void
    {
        $key = (string) Str::uuid();
        $response = $this->withHeader('Idempotency-Key', $key)->postJson('/inventory/operations/purchases', $this->payload())->assertCreated()->assertJsonPath('purchase.status', 'received')->assertJsonCount(1, 'receipts');
        $this->withHeader('Idempotency-Key', $key)->postJson('/inventory/operations/purchases', $this->payload())->assertCreated()->assertJsonPath('purchase.id', $response->json('purchase.id'));
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseCount('purchase_receipt_items', 2);
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product, 'location_id' => $this->location, 'quantity' => 5]);
        $this->assertDatabaseHas('operational_purchase_items', ['source_description' => 'Primer concepto', 'received_quantity' => 2, 'unit_cost' => 5]);
        $this->assertDatabaseHas('operational_purchase_items', ['source_description' => 'Segundo concepto', 'received_quantity' => 3, 'unit_cost' => 6]);
        $this->assertDatabaseHas('products', ['id' => $this->product, 'purchase_cost' => 6]);
        $this->postJson('/inventory/operations/purchases/'.$response->json('purchase.id').'/receive', ['warehouse_location_id' => $this->location, 'items' => [['purchase_item_id' => $response->json('items.0.id'), 'quantity' => 2]]])->assertUnprocessable();
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_registration_requires_destination_valid_tax_and_inventory_entry_permission(): void
    {
        $this->postJson('/inventory/operations/purchases', array_replace($this->payload(), ['warehouse_location_id' => null]))->assertUnprocessable()->assertJsonValidationErrors('warehouse_location_id');
        $this->postJson('/inventory/operations/purchases', array_replace($this->payload(), ['tax' => null]))->assertUnprocessable()->assertJsonValidationErrors('tax');
        DB::table('inventory_locations')->where('id', $this->location)->update(['active' => false]);
        $this->postJson('/inventory/operations/purchases', $this->payload())->assertUnprocessable();
        DB::table('inventory_locations')->where('id', $this->location)->update(['active' => true]);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'purchases.receive']);
        $this->postJson('/inventory/operations/purchases', $this->payload())->assertForbidden();
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_quick_capture_only_receives_when_registered_and_retries_reuse_the_receipt(): void
    {
        $id = (string) Str::uuid();
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($this->product));
        $line = ['key' => (string) Str::uuid(), 'presentation_id' => $presentation, 'name' => 'Material recibido', 'presentation' => 'Paquete', 'quantity' => '2', 'unit_cost' => '5.00', 'amount' => '10.00', 'source_description' => 'Original conservado', 'reviewed' => true];
        $body = ['operation_id' => (string) Str::uuid(), 'revision' => 0, 'payload' => ['purchase_date' => '2026-12-28', 'warehouse_location_id' => $this->location, 'tax' => '0.00', 'items' => [$line]]];
        $path = '/inventory/operations/purchase-capture/drafts/'.$id;
        $this->putJson($path, $body)->assertOk();
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $created = $this->postJson($path.'/confirm', ['revision' => 1])->assertOk()->assertJsonPath('data.purchase.status', 'received')->assertJsonPath('data.items.0.presentation_id', $presentation)->json('data.purchase.id');
        $this->postJson($path.'/confirm', ['revision' => 1])->assertOk()->assertJsonPath('data.purchase.id', $created);
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product, 'location_id' => $this->location, 'quantity' => 2]);
        $this->assertDatabaseHas('operational_purchase_items', ['source_description' => 'Original conservado', 'received_quantity' => 2]);
    }

    public function test_quick_capture_preserves_draft_without_destination_or_receipt_permission(): void
    {
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($this->product));
        $id = (string) Str::uuid();
        $path = '/inventory/operations/purchase-capture/drafts/'.$id;
        $payload = ['purchase_date' => '2026-12-28', 'warehouse_location_id' => null, 'tax' => '0.00', 'items' => [['key' => (string) Str::uuid(), 'presentation_id' => $presentation, 'quantity' => '2', 'unit_cost' => '5.00', 'reviewed' => true]]];
        $this->putJson($path, ['operation_id' => (string) Str::uuid(), 'revision' => 0, 'payload' => $payload])->assertOk();
        $this->postJson($path.'/confirm', ['revision' => 1])->assertUnprocessable();
        $payload['warehouse_location_id'] = $this->location;
        $this->putJson($path, ['operation_id' => (string) Str::uuid(), 'revision' => 1, 'payload' => $payload])->assertOk();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'purchases.receive']);
        $this->postJson($path.'/confirm', ['revision' => 2])->assertForbidden();
        $this->assertDatabaseHas('purchase_capture_drafts', ['id' => $id, 'purchase_id' => null, 'revision' => 2]);
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_import_registration_receives_extracted_quantities_and_retries_do_not_duplicate_inventory(): void
    {
        $this->actingAs($this->admin, 'api');
        $file = new UploadedFile(base_path('tests/Fixtures/purchases/budget.pdf'), 'presupuesto.pdf', 'application/pdf', null, true);
        $preview = $this->postJson('/api/purchases/documents/preview', ['document' => $file])->assertOk()->json();
        $payload = ['token' => $preview['token'], 'supplier_name' => 'Proveedor de prueba', 'status' => 'received', 'warehouse_location_id' => $this->location, 'tax_reviewed' => true, 'items' => array_map(fn () => ['product_id' => $this->product], $preview['items'])];
        $purchase = $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()->assertJsonPath('purchase.status', 'received')->json('purchase.id');
        $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()->assertJsonPath('purchase.id', $purchase);
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseCount('inventory_movements', count($preview['items']));
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product, 'location_id' => $this->location, 'quantity' => array_sum(array_column($preview['items'], 'quantity'))]);
    }
}
