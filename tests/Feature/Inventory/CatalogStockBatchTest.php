<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogStockBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $location;

    private string $base = '/api/products/admin-table/stock';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3125550321']);
        $this->actingAs($this->admin, 'api');
        $this->location = Data::insert('inventory_locations', ['name' => 'Almacén de prueba', 'code' => 'BATCH', 'type' => 'warehouse']);
    }

    private function product(string $name = 'Artículo', array $extra = []): int
    {
        return app(ProductCatalogService::class)->save($extra + ['name' => $name, 'unit' => 'c/12', 'sku' => (string) Str::uuid(), 'product_role_id' => 1, 'tracks_inventory' => false, 'sale_price' => '50.00'], $this->admin->id)['id'];
    }

    private function preview(array $ids, string $mode = 'receipt'): array
    {
        return $this->postJson($this->base.'/preview', ['product_ids' => $ids, 'location_id' => $this->location, 'mode' => $mode])->assertOk()->json('data.rows');
    }

    private function payload(array $ids, array $rows, string $mode = 'receipt', string $quantity = '3'): array
    {
        return ['request_id' => (string) Str::uuid(), 'product_ids' => $ids, 'location_id' => $this->location, 'mode' => $mode, 'notes' => 'Captura operativa verificada', 'rows' => array_map(fn ($r) => ['product_id' => $r['product_id'], 'version' => $r['version'], 'quantity' => $quantity], $rows)];
    }

    public function test_enable_batch_preserves_unrelated_catalog_attributes_and_creates_no_stock(): void
    {
        $ids = [$this->product('A'), $this->product('B')];
        $before = DB::table('products')->whereIn('id', $ids)->get()->keyBy('id');
        $body = $this->payload($ids, $this->preview($ids, 'enable'), 'enable');
        $this->postJson($this->base.'/confirm', $body)->assertOk()->assertJsonPath('data.updated', 2);
        foreach ($ids as $id) {
            $after = DB::table('products')->find($id);
            $this->assertEquals(1, $after->tracks_inventory);
            $this->assertSame($before[$id]->name, $after->name);
            $this->assertEquals($before[$id]->sale_price, $after->sale_price);
            $this->assertEquals($before[$id]->product_role_id, $after->product_role_id);
        }
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('purchases', 0);
    }

    public function test_receipt_adds_known_stock_once_and_keeps_unknown_opening_balance_pending(): void
    {
        $a = $this->product('Con saldo');
        $b = $this->product('Saldo inicial desconocido');
        Data::insert('inventory_balances', ['product_id' => $a, 'location_id' => $this->location, 'quantity' => 10]);
        $body = $this->payload([$a, $b], $this->preview([$a, $b]));
        $first = $this->postJson($this->base.'/confirm', $body)->assertOk()->json('data');
        $this->postJson($this->base.'/confirm', $body)->assertOk()->assertJsonPath('data', $first);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $a, 'quantity' => 13, 'initial_balance_pending' => false]);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $b, 'quantity' => 3, 'initial_balance_pending' => true]);
        $this->assertDatabaseCount('inventory_movements', 2);
        $stock = app(\App\Services\Inventory\InventoryAvailabilityService::class)->stock(\App\Models\Product::findOrFail($b), $this->location, demandProjection: []);
        $this->getJson('/api/products/admin-table?q=Saldo%20inicial%20desconocido')->assertOk()->assertJsonPath('data.0.inventory.0.initial_balance_pending', true);
        $this->assertSame('partial', $stock['stock_registration']);
        $this->assertTrue($stock['needs_reconciliation']);
        $this->assertEquals(3, $stock['available_stock']);
        $this->assertDatabaseCount('purchases', 0);
    }

    public function test_physical_count_records_only_the_difference_and_resolves_the_opening_balance(): void
    {
        $id = $this->product();
        Data::insert('inventory_balances', ['product_id' => $id, 'location_id' => $this->location, 'quantity' => 10, 'initial_balance_pending' => true]);
        $body = $this->payload([$id], $this->preview([$id], 'count'), 'count', '7');
        $this->postJson($this->base.'/confirm', $body)->assertOk();
        $this->postJson($this->base.'/confirm', $body)->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $id, 'quantity' => 7, 'initial_balance_pending' => false]);
        $this->assertDatabaseHas('inventory_movements', ['product_id' => $id, 'movement_type' => 'adjustment_out', 'quantity' => 3, 'source_type' => 'inventory_count']);
        $this->assertDatabaseCount('inventory_movements', 1);
        $zero = $this->product('Contado en cero');
        $this->postJson($this->base.'/confirm', $this->payload([$zero], $this->preview([$zero], 'count'), 'count', '0'))->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $zero, 'quantity' => 0, 'initial_balance_pending' => false]);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_stale_count_rolls_back_every_product_and_preserves_tracking_flags(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $rows = $this->preview([$a, $b], 'count');
        Data::insert('inventory_balances', ['product_id' => $b, 'location_id' => $this->location, 'quantity' => 1]);
        $this->postJson($this->base.'/confirm', $this->payload([$a, $b], $rows, 'count', '5'))->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $a, 'tracks_inventory' => false]);
        $this->assertDatabaseHas('products', ['id' => $b, 'tracks_inventory' => false]);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $a]);
    }

    public function test_presentations_use_their_own_stock_reference_without_converting_units(): void
    {
        $root = $this->product('Producto');
        $child = $this->product('Caja', ['catalog_parent_id' => $root, 'unit' => 'caja']);
        DB::table('product_presentations')->insert(['product_id' => $root, 'inventory_product_id' => $child, 'name' => 'Caja c/12', 'sku' => 'BOX-12', 'barcode' => '', 'price' => 50, 'multiplier_to_base' => 1, 'is_active' => true]);
        $rows = $this->preview([$root]);
        $this->assertCount(1, $rows);
        $this->assertSame($child, $rows[0]['product_id']);
        $this->assertSame('caja', $rows[0]['unit']);
        $this->postJson($this->base.'/confirm', $this->payload([$root], $rows))->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $child, 'quantity' => 3]);
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $root]);
    }

    public function test_receipt_zero_negative_precision_and_unselected_references_are_rejected(): void
    {
        $a = $this->product();
        $b = $this->product('No seleccionado');
        $rows = $this->preview([$a]);
        foreach (['0', '-1', '1.0001'] as $q) {
            $this->postJson($this->base.'/confirm', $this->payload([$a], $rows, 'receipt', $q))->assertUnprocessable();
        }
        $body = $this->payload([$a], $this->preview([$b]));
        $this->postJson($this->base.'/confirm', $body)->assertUnprocessable();
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseHas('products', ['id' => $a, 'tracks_inventory' => false]);
    }

    public function test_stock_and_catalog_permissions_are_required(): void
    {
        $id = $this->product();
        DB::table('roles')->insert(['id' => 2, 'name' => 'customer']);
        $user = User::factory()->create(['role_id' => 2, 'phone' => '3125550322']);
        $this->actingAs($user, 'api')->postJson($this->base.'/preview', ['product_ids' => [$id], 'location_id' => $this->location, 'mode' => 'receipt'])->assertForbidden();
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_new_known_receipt_can_be_sold_in_the_pos_without_losing_pending_initial_reconciliation(): void
    {
        $id = $this->product('Listo para POS');
        $this->postJson($this->base.'/confirm', $this->payload([$id], $this->preview([$id]), 'receipt', '10'))->assertOk();
        $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Venta de prueba', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'cash_received_cents' => 10000, 'physical_stock_confirmed' => true, 'items' => [['product_id' => $id, 'quantity' => '2', 'price_tier' => 'unit']]])->assertCreated();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $id, 'quantity' => 8, 'initial_balance_pending' => true]);
    }

    public function test_same_key_with_different_quantities_is_rejected_and_identified_products_are_not_mass_enabled(): void
    {
        $id = $this->product();
        $body = $this->payload([$id], $this->preview([$id]));
        $this->postJson($this->base.'/confirm', $body)->assertOk();
        $body['rows'][0]['quantity'] = '4';
        $this->postJson($this->base.'/confirm', $body)->assertUnprocessable();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $id, 'quantity' => 3]);
        $identified = $this->product('Activo identificado', ['tracks_individual_assets' => true, 'is_returnable' => true, 'is_consumable' => false]);
        $rows = $this->preview([$identified], 'enable');
        $this->assertFalse($rows[0]['eligible']);
        $this->postJson($this->base.'/confirm', $this->payload([$identified], $rows, 'enable'))->assertUnprocessable();
        $this->assertDatabaseHas('products', ['id' => $identified, 'tracks_inventory' => false]);
    }

    public function test_selected_warehouse_context_cannot_capture_in_another_warehouse(): void
    {
        $id = $this->product();
        $other = Data::insert('inventory_locations', ['name' => 'Otro almacén', 'code' => 'OTHER-BATCH', 'type' => 'warehouse']);
        $this->withHeader('X-Access-Context', 'warehouse:'.$this->location)->postJson($this->base.'/preview', ['product_ids' => [$id], 'location_id' => $other, 'mode' => 'receipt'])->assertForbidden();
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
