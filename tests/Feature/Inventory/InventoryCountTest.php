<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryCountTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $product;

    private int $location;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3121234567']);
        $this->product = app(ProductCatalogService::class)->save(['name' => 'Bomba', 'caliber' => '3', 'product_role_id' => 1, 'unit' => 'pz'], $this->admin->id)['id'];
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Almacén', 'code' => 'MAIN', 'type' => 'warehouse']);
        $this->actingAs($this->admin, 'api');
    }

    private function payload(float $quantity, float $expected = 0, string $purpose = 'initial'): array
    {
        return ['product_id' => $this->product, 'location_id' => $this->location, 'quantity' => $quantity, 'expected_quantity' => $expected, 'purpose' => $purpose, 'notes' => 'Conteo físico verificado'];
    }

    public function test_initial_count_and_correction_only_record_the_difference_without_a_purchase(): void
    {
        $this->getJson('/api/inventory/balances/'.$this->product.'?location_id='.$this->location)->assertOk()->assertJsonPath('quantity', 0);
        $this->postJson('/api/inventory/counts', $this->payload(12), ['Idempotency-Key' => 'opening-count'])->assertOk()->assertJsonPath('difference', 12);
        $this->postJson('/api/inventory/counts', $this->payload(12), ['Idempotency-Key' => 'opening-count'])->assertOk();
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->postJson('/api/inventory/counts', $this->payload(7, 12, 'correction'))->assertOk()->assertJsonPath('difference', -5);
        $this->assertDatabaseHas('inventory_movements', ['movement_type' => 'adjustment_out', 'quantity' => 5, 'source_type' => 'inventory_count']);
        $this->postJson('/api/inventory/counts', $this->payload(0, 7, 'correction'))->assertOk();
        $this->getJson('/api/inventory/balances/'.$this->product.'?location_id='.$this->location)->assertOk()->assertJsonPath('quantity', 0);
        $this->postJson('/api/inventory/counts', $this->payload(0, 0, 'correction'))->assertOk()->assertJsonPath('movement_id', null);
        $this->assertDatabaseCount('inventory_movements', 3);
        $this->assertDatabaseCount('purchases', 0);
        $this->assertSame(4, DB::table('inventory_audits')->where('action', 'inventory_count')->count());
    }

    public function test_stale_counts_initial_count_reuse_and_invalid_precision_cannot_overwrite_stock(): void
    {
        $this->postJson('/api/inventory/counts', $this->payload(12))->assertOk();
        $this->postJson('/api/inventory/counts', $this->payload(20, 0, 'correction'))->assertConflict()->assertJsonPath('code', 'INVENTORY_COUNT_CONFLICT');
        $this->postJson('/api/inventory/counts', $this->payload(20, 12, 'initial'))->assertUnprocessable();
        $this->postJson('/api/inventory/counts', $this->payload(-1, 12, 'correction'))->assertUnprocessable();
        $this->postJson('/api/inventory/counts', $this->payload(1.1234, 12, 'correction'))->assertUnprocessable();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product, 'location_id' => $this->location, 'quantity' => 12]);
        $this->assertDatabaseCount('inventory_movements', 1);
        DB::table('roles')->insert(['id' => 2, 'name' => 'technician', 'description' => 'Técnico']);
        $user = User::factory()->create(['role_id' => 2, 'phone' => '3120000000']);
        $this->actingAs($user, 'api')->postJson('/api/inventory/counts', $this->payload(20, 12, 'correction'))->assertForbidden();
    }

    public function test_context_identifies_actual_stock_reference_presentation_location_and_unit(): void
    {
        DB::table('product_presentations')->insert(['product_id' => $this->product, 'inventory_product_id' => $this->product, 'name' => 'Caja física', 'sku' => 'CAJA-REF', 'barcode' => '', 'multiplier_to_base' => 1, 'is_active' => true]);
        $context = $this->getJson('/api/inventory/balances/'.$this->product.'?location_id='.$this->location)->assertOk()->assertJsonPath('product.id', $this->product)->assertJsonPath('product.unit', 'pz')->assertJsonPath('location.id', $this->location)->assertJsonPath('location.name', 'Almacén')->assertJsonPath('presentations.0.name', 'Caja física')->assertJsonPath('registered', false);
        $this->assertSame(64, strlen($context->json('version')));
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_count_without_observations_is_audited_and_does_not_invent_notes(): void
    {
        $p = $this->payload(3);
        unset($p['notes']);
        $p['expected_version'] = $this->getJson('/api/inventory/balances/'.$this->product.'?location_id='.$this->location)->json('version');
        $this->postJson('/api/inventory/counts', $p, ['Idempotency-Key' => 'optional-notes'])->assertOk()->assertJsonPath('difference', 3);
        $this->postJson('/api/inventory/counts', $p, ['Idempotency-Key' => 'optional-notes'])->assertOk();
        $this->assertDatabaseHas('inventory_movements', ['product_id' => $this->product, 'notes' => '', 'source_type' => 'inventory_count', 'created_by' => $this->admin->id]);
        $this->assertDatabaseCount('inventory_movements', 1);
        $audit = DB::table('inventory_audits')->where('action', 'inventory_count')->first();
        $values = json_decode($audit->new_values, true);
        $this->assertSame('', $values['notes']);
        $this->assertSame(0, $values['previous_quantity']);
        $this->assertSame(3, $values['quantity']);
    }

    public function test_repeated_zero_count_invalidates_old_context_without_a_fictitious_movement(): void
    {
        $version = $this->getJson('/api/inventory/balances/'.$this->product.'?location_id='.$this->location)->json('version');
        $this->postJson('/api/inventory/counts', $this->payload(0) + ['expected_version' => $version])->assertOk()->assertJsonPath('movement_id', null);
        $this->postJson('/api/inventory/counts', $this->payload(1) + ['expected_version' => $version])->assertConflict()->assertJsonPath('code', 'INVENTORY_COUNT_CONFLICT');
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product, 'quantity' => 0]);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_loose_stock_change_conflicts_and_keeps_other_stock_and_notes_unchanged(): void
    {
        DB::table('products')->where('id', $this->product)->update(['inventory_pack_size' => 10]);
        $version = $this->getJson('/api/inventory/balances/'.$this->product.'?location_id='.$this->location)->json('version');
        $this->postJson('/api/inventory/counts', $this->payload(0) + ['loose_quantity' => 2])->assertOk();
        $this->postJson('/api/inventory/counts', $this->payload(0) + ['loose_quantity' => 8, 'expected_version' => $version])->assertConflict();
        $this->assertDatabaseHas('pos_open_stock', ['product_id' => $this->product, 'location_id' => $this->location, 'quantity' => 2]);
        $this->assertDatabaseCount('inventory_movements', 0);
        $p = $this->payload(1);
        $p['notes'] = str_repeat('a', 2001);
        $this->postJson('/api/inventory/counts', $p)->assertUnprocessable()->assertJsonValidationErrors('notes');
    }
}
