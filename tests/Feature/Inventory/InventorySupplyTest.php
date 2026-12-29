<?php

namespace Tests\Feature\Inventory;

use App\Models\Event;
use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\EventRequirementService;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\InventorySupplyService;
use App\Services\Inventory\InventoryTransferService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Inventory\PurchaseReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventorySupplyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3121234567']);
        $this->actingAs($this->admin, 'api');
        $this->product = Product::findOrFail(app(ProductCatalogService::class)->save(['name' => 'Artículo de prueba', 'product_role_id' => 1, 'unit' => 'pz', 'sale_price' => '25.50', 'requires_document_review' => false], $this->admin->id)['id']);
        $this->warehouse = Data::insert('inventory_locations', ['name' => 'Almacén de prueba', 'code' => 'TEST', 'type' => 'warehouse']);
    }

    private function add(float $q): void
    {
        app(InventoryMovementService::class)->record($this->product->id, $q, null, $this->warehouse, 'adjustment_in', $this->admin->id, 'Recepción verificada de prueba');
    }

    private function event(float $q, int $days = 10): Event
    {
        $e = Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDays($days), 'phone' => '3121234567', 'client_name' => 'Cliente de prueba', 'event_address' => 'Ubicación de prueba']);
        $e->products()->attach($this->product->id, ['quantity' => $q, 'price' => 0]);
        app(InventorySupplyService::class)->synchronize($e, $this->admin->id, $this->warehouse);

        return $e;
    }

    private function supply(Event $e): array
    {
        return app(InventorySupplyService::class)->event($e->id);
    }

    private function stock(): array
    {
        return app(InventoryAvailabilityService::class)->stock($this->product->fresh(), $this->warehouse, demandProjection: []);
    }

    public function test_sufficient_partial_and_empty_events_reserve_only_real_units(): void
    {
        $this->add(100);
        $a = $this->event(30);
        $this->assertSame('reserved', $this->supply($a)['status']);
        $this->assertEquals(70, $this->stock()['available_stock']);
        $b = $this->event(100);
        $this->assertSame('partial', $this->supply($b)['status']);
        $this->assertEquals(30, $this->supply($b)['missing']);
        $c = $this->event(50);
        $this->assertSame('unavailable', $this->supply($c)['status']);
        $this->assertEquals(50, $this->supply($c)['missing']);
        $this->assertEquals(0, $this->stock()['available_stock']);
        $this->assertEquals(100, $this->stock()['physical_stock']);
        $this->assertDatabaseCount('inventory_movements', 1);
        app(InventorySupplyService::class)->synchronize($a, $this->admin->id, $this->warehouse);
        $this->assertDatabaseCount('requirement_allocations', 2);
    }

    public function test_restock_prioritizes_nearest_event_without_stealing_existing_reservations(): void
    {
        $late = $this->event(20, 20);
        $soon = $this->event(20, 5);
        $this->add(25);
        $this->assertEquals(20, $this->supply($soon)['reserved']);
        $this->assertEquals(5, $this->supply($late)['reserved']);
        $urgent = $this->event(10, 2);
        $this->assertEquals(0, $this->supply($urgent)['reserved']);
        $this->add(10);
        $this->assertEquals(10, $this->supply($urgent)['reserved']);
        $this->assertEquals(20, $this->supply($soon)['reserved']);
    }

    public function test_restock_scores_only_the_changed_reference_and_keeps_event_reservations(): void
    {
        $others = [];
        for ($i = 0; $i < 15; $i++) {
            $other = new Product;
            $other->forceFill(['name' => 'Otra referencia '.$i, 'description' => '', 'sku' => 'OTHER-'.$i, 'unit' => 'pz', 'product_role_id' => 1,
                'active' => true, 'tracks_inventory' => true, 'is_event_usable' => true])->save();
            $others[] = $other->id;
        }
        $event = $this->event(5);
        foreach ($others as $id) {
            Data::insert('event_requirements', ['event_id' => $event->id, 'requirement_type' => 'specific_product', 'product_id' => $id,
                'quantity_required' => 5, 'allow_substitution' => false, 'snapshot' => []]);
        }
        $scoring = new class extends \App\Services\Inventory\ProductAllocationScoringService
        {
            public array $scored = [];

            public function score(Product $product, object $requirement, array $stock, array $constraints, bool $valueCompatible, array $context = []): array
            {
                $this->scored[] = $product->id;

                return parent::score($product, $requirement, $stock, $constraints, $valueCompatible, $context);
            }
        };
        $this->instance(\App\Services\Inventory\ProductAllocationScoringService::class, $scoring);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->add(3);
            $catalogReads = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '"products" where "active"') && str_contains($q['query'], '"is_event_usable"'))->count();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertNotEmpty($scoring->scored);
        $this->assertLessThanOrEqual(2, $catalogReads, 'Unrelated specific requirements must not reload the catalog.');
        $this->assertSame([$this->product->id], array_values(array_unique($scoring->scored)), 'A receipt must not score the whole catalog for every pending requirement.');
        $this->assertEquals(3, $this->supply($event)['reserved']);
        $this->assertEquals(2 + 5 * count($others), $this->supply($event)['missing']);
        $this->assertDatabaseHas('requirement_allocations', ['product_id' => $this->product->id, 'quantity' => 3, 'status' => 'reserved']);
    }

    public function test_physical_count_can_reduce_reserved_goods_and_reports_affected_events(): void
    {
        $this->add(150);
        $soon = $this->event(100, 2);
        $late = $this->event(50, 20);
        $response = $this->postJson('/api/inventory/counts', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'expected_quantity' => 150, 'quantity' => 123, 'purpose' => 'correction', 'notes' => 'Conteo real verificado'], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('difference', -27);
        $this->assertCount(1, $response->json('affected_events'));
        $this->assertEquals(100, $this->supply($soon)['reserved']);
        $this->assertEquals(27, $this->supply($late)['missing']);
        $this->assertEquals(123, $this->stock()['reserved_stock']);
        $this->assertEquals(27, $this->stock()['shortage_stock']);
        $this->assertDatabaseHas('inventory_movements', ['movement_type' => 'adjustment_out', 'quantity' => 27, 'source_type' => 'inventory_count']);
        $this->assertGreaterThan(0, DB::table('notifications')->where('type', 'inventory_supply')->count());
    }

    public function test_restock_preserves_category_substitution_and_generic_requirements(): void
    {
        $category = Data::insert('categories', ['name' => 'Familia compatible', 'code' => 'MATCH', 'active' => true]);
        $otherCategory = Data::insert('categories', ['name' => 'Otra familia', 'code' => 'OTHER', 'active' => true]);
        DB::table('products')->where('id', $this->product->id)->update(['category_id' => $category]);
        $other = new Product;
        $other->forceFill(['name' => 'Alternativa compatible', 'description' => '', 'sku' => 'ALTERNATIVE', 'unit' => 'pz', 'product_role_id' => 1,
            'active' => true, 'tracks_inventory' => true, 'is_event_usable' => true, 'category_id' => $category])->save();
        $cases = [
            ['product_id' => $other->id, 'category_id' => $category, 'allow_substitution' => false],
            ['product_id' => $other->id, 'category_id' => $category, 'allow_substitution' => true],
            ['product_id' => null, 'category_id' => $category, 'allow_substitution' => false],
            ['product_id' => null, 'category_id' => $otherCategory, 'allow_substitution' => true],
            ['product_id' => null, 'category_id' => null, 'allow_substitution' => true],
            ['product_id' => $other->id, 'category_id' => null, 'allow_substitution' => true],
        ];
        $events = [];
        foreach ($cases as $i => $case) {
            $event = $this->event(2, $i + 1);
            DB::table('event_requirements')->where('event_id', $event->id)->update($case);
            $events[] = $event;
        }
        $this->add(7);
        foreach ([0 => 0, 1 => 2, 2 => 2, 3 => 0, 4 => 2, 5 => 0] as $index => $reserved) {
            $this->assertEquals($reserved, $this->supply($events[$index])['reserved'], 'Requirement case '.$index.' must retain the existing compatibility rules.');
        }
        $this->assertEquals(1, $this->stock()['available_stock']);
    }

    public function test_inactive_restock_does_not_reload_the_candidate_catalog(): void
    {
        $event = $this->event(5);
        DB::table('products')->where('id', $this->product->id)->update(['active' => false]);
        $this->partialMock(\App\Services\Inventory\ProductMatcherService::class, function ($mock) {
            $mock->shouldNotReceive('candidateContext');
        });
        $this->add(3);
        $this->assertEquals(0, $this->supply($event)['reserved']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 3]);
    }

    public function test_changes_release_only_the_delta_and_keep_kardex_unchanged(): void
    {
        $this->add(100);
        $e = $this->event(30);
        $allocation = DB::table('requirement_allocations')->where('status', 'reserved')->first();
        $e->products()->updateExistingPivot($this->product->id, ['quantity' => 20]);
        app(EventRequirementService::class)->reconcile($e, $this->admin->id);
        app(InventorySupplyService::class)->synchronize($e, $this->admin->id, $this->warehouse);
        $this->assertEquals(20, $this->supply($e)['reserved']);
        $this->assertEquals($allocation->id, DB::table('requirement_allocations')->where('status', 'reserved')->value('id'));
        $e->products()->updateExistingPivot($this->product->id, ['quantity' => 40]);
        app(EventRequirementService::class)->reconcile($e, $this->admin->id);
        app(InventorySupplyService::class)->synchronize($e, $this->admin->id, $this->warehouse);
        $this->assertEquals(40, $this->supply($e)['reserved']);
        $e->products()->detach();
        app(EventRequirementService::class)->reconcile($e, $this->admin->id);
        $this->assertEquals(100, $this->stock()['available_stock']);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseHas('event_requirements', ['event_id' => $e->id, 'status' => 'cancelled']);
    }

    public function test_sale_cannot_consume_reserved_units_and_failed_sale_has_no_side_effects(): void
    {
        $this->add(10);
        $e = $this->event(8);
        $body = ['date' => now()->toDateString(), 'client_name' => 'Cliente de prueba', 'warehouse_location_id' => $this->warehouse, 'status' => 'completed', 'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'unit_price' => '25.50']]];
        $this->postJson('/api/sales', $body)->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
        $this->assertEquals(10, $this->stock()['physical_stock']);
        $body['items'][0]['quantity'] = 2;
        $this->postJson('/api/sales', $body, ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $this->assertEquals(8, $this->stock()['physical_stock']);
        $this->assertEquals(8, $this->supply($e)['reserved']);
    }

    public function test_pending_purchase_is_not_available_until_real_receipt_then_refills_event(): void
    {
        $e = $this->event(12);
        $purchase = app(PurchaseReceiptService::class)->create(['purchase_date' => now()->toDateString(), 'supplier_name' => 'Proveedor de prueba', 'status' => 'ordered', 'warehouse_location_id' => $this->warehouse, 'expected_date' => now()->addDay()->toDateString(), 'items' => [['product_id' => $this->product->id, 'quantity' => 12, 'unit_cost' => 10]]], $this->admin->id);
        $this->assertEquals(0, $this->supply($e)['reserved']);
        $this->assertEquals(0, $this->stock()['available_stock']);
        app(PurchaseReceiptService::class)->receive($purchase['purchase']['id'], ['warehouse_location_id' => $this->warehouse, 'items' => [['purchase_item_id' => $purchase['items'][0]->id, 'quantity' => 12]]], $this->admin->id);
        $this->assertEquals(12, $this->supply($e)['reserved']);
        $this->assertEquals(0, $this->stock()['available_stock']);
    }

    public function test_transfer_is_in_transit_until_receipt_and_repetition_does_not_duplicate_movements(): void
    {
        $this->add(20);
        $destination = Data::insert('inventory_locations', ['name' => 'Destino de prueba', 'code' => 'OTHER', 'type' => 'warehouse']);
        $body = ['request_id' => (string) Str::uuid(), 'from_location_id' => $this->warehouse, 'to_location_id' => $destination, 'notes' => 'Traslado físico de prueba', 'items' => [['product_id' => $this->product->id, 'quantity' => '5']]];
        $service = app(InventoryTransferService::class);
        $t = $service->create($this->admin, $body);
        $id = $t['transfer']->id;
        $this->assertEquals($id, $service->create($this->admin, $body)['transfer']->id);
        $service->transition($id, $this->admin, 'send');
        $service->transition($id, $this->admin, 'send');
        $this->assertEquals(15, $this->stock()['physical_stock']);
        $s = app(InventoryAvailabilityService::class)->stock($this->product, $destination, demandProjection: []);
        $this->assertEquals(0, $s['available_stock']);
        $this->assertEquals(5, $s['in_transit_stock']);
        $service->transition($id, $this->admin, 'receive');
        $service->transition($id, $this->admin, 'receive');
        $s = app(InventoryAvailabilityService::class)->stock($this->product, $destination, demandProjection: []);
        $this->assertEquals(5, $s['available_stock']);
        $this->assertEquals(0, $s['in_transit_stock']);
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_needs_counts_deficits_once_and_honors_horizon_and_local_minimum(): void
    {
        $this->add(30);
        $soon = $this->event(50, 5);
        $this->event(10, 50);
        $this->putJson('/api/inventory/minimums', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'minimum_stock' => 10])->assertOk();
        $r = $this->getJson('/api/inventory/needs?days=7&location_id='.$this->warehouse)->assertOk()->json('data.products.0');
        $this->assertEquals(20, $r['missing']);
        $this->assertEquals(30, $r['suggested_restock']);
        $this->assertCount(1, $r['events']);
        $this->getJson('/api/inventory/health?location_id='.$this->warehouse)->assertOk()->assertJsonPath('data.consistent', true);
        $this->get('/api/inventory/needs/export?days=7&location_id='.$this->warehouse)->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_same_stock_notification_is_not_duplicated_on_repeated_reads_or_policy_save(): void
    {
        $this->add(1);
        $this->putJson('/api/inventory/minimums', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'minimum_stock' => 10])->assertOk();
        $count = DB::table('notifications')->where('type', 'inventory_supply')->count();
        $this->putJson('/api/inventory/minimums', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'minimum_stock' => 10])->assertOk();
        $this->assertEquals($count, DB::table('notifications')->where('type', 'inventory_supply')->count());
    }

    public function test_quick_entries_and_exits_are_audited_and_idempotent(): void
    {
        $body = ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'direction' => 'in', 'quantity' => '20', 'reason' => 'restock', 'notes' => 'Recepción física verificada', 'reference' => 'REC-1'];
        $key = (string) Str::uuid();
        $this->postJson('/api/inventory/quick-movements', $body, ['Idempotency-Key' => $key])->assertCreated();
        $this->postJson('/api/inventory/quick-movements', $body, ['Idempotency-Key' => $key])->assertCreated();
        $body['direction'] = 'out';
        $body['reason'] = 'authorized_exit';
        $body['quantity'] = '3';
        $this->postJson('/api/inventory/quick-movements', $body, ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $this->assertEquals(17, $this->stock()['physical_stock']);
        $this->assertDatabaseCount('inventory_movements', 2);
        $m = DB::table('inventory_movements')->orderByDesc('id')->first();
        $this->assertEquals(20, Data::json($m->metadata)['balances'][$this->warehouse]['before']);
        $this->assertEquals(17, Data::json($m->metadata)['balances'][$this->warehouse]['after']);
    }

    public function test_damage_reduces_real_stock_and_rebalances_reservations(): void
    {
        $this->add(10);
        $e = $this->event(10);
        $this->postJson('/api/inventory/quick-movements', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'direction' => 'out', 'quantity' => 2, 'reason' => 'damage', 'notes' => 'Dos unidades dañadas verificadas'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $this->assertEquals(8, $this->stock()['physical_stock']);
        $this->assertEquals(2, $this->supply($e)['missing']);
    }

    public function test_positive_count_refills_pending_event_without_manual_allocation(): void
    {
        $e = $this->event(10);
        $this->postJson('/api/inventory/counts', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 12, 'expected_quantity' => 0, 'purpose' => 'correction', 'notes' => 'Conteo físico positivo verificado'], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('difference', 12);
        $this->assertEquals(10, $this->supply($e)['reserved']);
        $this->assertEquals(2, $this->stock()['available_stock']);
    }

    public function test_draft_and_quotation_do_not_reserve_real_stock(): void
    {
        $this->add(20);
        foreach (['draft', 'quotation'] as $status) {
            $e = Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'phone' => '3121234567', 'client_name' => 'Cotización', 'event_address' => 'Ubicación']);
            $e->forceFill(['status' => $status])->save();
            $e->products()->attach($this->product->id, ['quantity' => 10, 'price' => 0]);
            $this->postJson('/api/events/'.$e->id.'/inventory-sync', [])->assertUnprocessable();
        }
        $this->assertDatabaseCount('requirement_allocations', 0);
        $this->assertEquals(20, $this->stock()['available_stock']);
    }

    public function test_cancel_releases_to_next_pending_event_without_stock_movement(): void
    {
        $this->add(10);
        $a = $this->event(10);
        $b = $this->event(10, 12);
        $this->postJson('/api/admin/events/'.$a->id.'/cancel', ['reason' => 'Cancelación solicitada por cliente'])->assertOk();
        $this->assertSame('none', $this->supply($a)['status']);
        $this->assertEquals(10, $this->supply($b)['reserved']);
        $this->assertEquals(10, $this->stock()['physical_stock']);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_source_change_releases_old_location_and_reserves_only_destination(): void
    {
        $this->add(20);
        $e = $this->event(15);
        $other = Data::insert('inventory_locations', ['name' => 'Segundo almacén', 'code' => 'SECOND', 'type' => 'warehouse']);
        app(InventoryMovementService::class)->record($this->product->id, 5, null, $other, 'adjustment_in', $this->admin->id, 'Existencia real del destino');
        $this->postJson('/api/events/'.$e->id.'/inventory-sync', ['location_id' => $other])->assertOk()->assertJsonPath('data.reserved', 5)->assertJsonPath('data.missing', 10);
        $this->assertEquals(20, $this->stock()['available_stock']);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_requirement_add_change_remove_are_idempotent_and_parent_scoped(): void
    {
        $this->add(100);
        $e = $this->event(10);
        $other = $this->event(5);
        $key = (string) Str::uuid();
        $body = ['product_id' => $this->product->id, 'quantity' => 3];
        foreach (range(1, 2) as $_) {
            $this->postJson('/api/events/'.$e->id.'/inventory-requirements', $body, ['Idempotency-Key' => $key])->assertOk()->assertJsonPath('data.reserved', 13);
        }
        $r = DB::table('event_requirements')->where('event_id', $e->id)->orderByDesc('id')->first();
        $this->patchJson('/api/events/'.$other->id.'/inventory-requirements/'.$r->id, ['quantity' => 0, 'reason' => 'Eliminar el requerimiento'], ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
        $key = (string) Str::uuid();
        foreach (range(1, 2) as $_) {
            $this->patchJson('/api/events/'.$e->id.'/inventory-requirements/'.$r->id, ['quantity' => 0, 'reason' => 'Eliminar el requerimiento'], ['Idempotency-Key' => $key])->assertOk()->assertJsonPath('data.required', 10);
        }
        app(EventRequirementService::class)->reconcile($e, $this->admin->id);
        app(InventorySupplyService::class)->synchronize($e, $this->admin->id);
        $this->assertEquals(10, $this->supply($e)['required']);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_date_change_preserves_existing_holds_and_changes_next_restock_priority(): void
    {
        $late = $this->event(10, 20);
        $soon = $this->event(10, 5);
        $this->add(5);
        $this->putJson('/api/admin/events/'.$late->id, ['event_date' => now()->addDays(2)->toDateTimeString()])->assertOk();
        $this->add(10);
        $this->assertEquals(5, $this->supply($soon)['reserved']);
        $this->assertEquals(10, $this->supply($late)['reserved']);
    }

    public function test_policy_changes_are_audited_and_never_steal_existing_holds(): void
    {
        $old = $this->event(10, 20);
        $old->forceFill(['created_at' => now()->subHour()])->save();
        $soon = $this->event(10, 2);
        $this->putJson('/api/inventory/supply-policy', ['priority' => 'created_date', 'alert_days' => 15])->assertOk();
        $this->add(10);
        $this->assertEquals(10, $this->supply($old)['reserved']);
        $this->assertEquals(0, $this->supply($soon)['reserved']);
        $this->assertDatabaseHas('inventory_audits', ['action' => 'inventory_supply_policy_changed']);
    }

    public function test_physical_shortage_invalidates_completed_picking_and_allows_repick(): void
    {
        $this->add(10);
        $e = $this->event(10);
        $pre = app(\App\Services\Inventory\EventPreparationService::class);
        $pick = app(\App\Services\Inventory\EventPickingService::class);
        $pre->transition($e->id, false, $this->admin->id);
        $p = $pick->create($e->id, $this->warehouse, $this->admin->id);
        foreach ($p['items'] as $i) {
            $pick->confirm($e->id, $p['picking']['id'], $i->id, (float) $i->quantity_required, $this->admin->id);
        }$pick->complete($e->id, $p['picking']['id'], $this->admin->id);
        app(InventoryMovementService::class)->count(['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 8, 'expected_quantity' => 10, 'notes' => 'Conteo físico real', 'purpose' => 'correction'], $this->admin->id);
        $this->assertDatabaseHas('event_pickings', ['id' => $p['picking']['id'], 'status' => 'cancelled']);
        $new = $pick->create($e->id, $this->warehouse, $this->admin->id);
        $this->assertEquals(8, $new['items'][0]->quantity_required);
    }

    public function test_actual_dispatch_consumes_reservation_once_and_real_return_refills_next_event(): void
    {
        $this->add(10);
        $e = $this->event(10);
        $next = $this->event(5, 15);
        $actor = $this->admin->id;
        $employee = Data::insert('employees', ['name' => 'Técnico asignado', 'email' => 'inventory-tech@example.com', 'phone' => '3121234567', 'salary' => 0, 'user_id' => $actor]);
        $e->employees()->attach($employee);
        $pre = app(\App\Services\Inventory\EventPreparationService::class);
        $pick = app(\App\Services\Inventory\EventPickingService::class);
        $pre->transition($e->id, false, $actor);
        $p = $pick->create($e->id, $this->warehouse, $actor);
        foreach ($p['items'] as $i) {
            $pick->confirm($e->id, $p['picking']['id'], $i->id, (float) $i->quantity_required, $actor);
        }$pick->complete($e->id, $p['picking']['id'], $actor);
        $pre->transition($e->id, true, $actor);
        $key = (string) Str::uuid();
        $body = ['picking_id' => $p['picking']['id'], 'technician_id' => $actor];
        $d = $this->postJson('/api/events/'.$e->id.'/dispatches', $body, ['Idempotency-Key' => $key])->assertOk()->json();
        $this->postJson('/api/events/'.$e->id.'/dispatches', $body, ['Idempotency-Key' => $key])->assertOk();
        $id = $d['dispatch']['id'];
        $key = (string) Str::uuid();
        foreach (range(1, 2) as $_) {
            $this->postJson('/api/event-dispatches/'.$id.'/confirm', [], ['Idempotency-Key' => $key])->assertOk();
        }
        $this->assertEquals(0, $this->stock()['physical_stock']);
        $this->assertEquals(0, $this->stock()['reserved_stock']);
        $this->assertSame('delivered', $this->supply($e)['status']);
        $this->assertDatabaseCount('inventory_movements', 2);
        $r = DB::table('event_requirements')->where('event_id', $e->id)->value('id');
        $this->patchJson('/api/events/'.$e->id.'/inventory-requirements/'.$r, ['quantity' => 0, 'reason' => 'Retirar del contrato sin devolución ficticia'], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.required', 10);
        $this->assertEquals(0, $this->stock()['physical_stock']);
        $rid = $this->postJson('/api/events/'.$e->id.'/returns', ['event_dispatch_id' => $id, 'warehouse_location_id' => $this->warehouse, 'items' => [['dispatch_item_id' => $d['items'][0]['id'], 'quantity_consumed' => 5, 'quantity_returned' => 5, 'quantity_damaged' => 0, 'quantity_lost' => 0]]], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->json('return.id');
        $this->assertEquals(0, $this->stock()['physical_stock']);
        $this->postJson('/api/event-returns/'.$rid.'/confirm', [], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        $this->assertEquals(5, $this->stock()['physical_stock']);
        $this->assertEquals(5, $this->supply($next)['reserved']);
    }

    public function test_reconciliation_detects_missing_balance_and_deduplicates_inconsistency_alerts(): void
    {
        $this->add(10);
        DB::table('inventory_balances')->where('product_id', $this->product->id)->delete();
        $this->getJson('/api/inventory/health')->assertOk()->assertJsonPath('data.consistent', false)->assertJsonPath('data.issues.0.ledger', 10);
        app(\App\Services\Inventory\InventoryAlertService::class)->scan($this->admin->id);
        $count = DB::table('notifications')->count();
        app(\App\Services\Inventory\InventoryAlertService::class)->scan($this->admin->id);
        $this->assertDatabaseHas('inventory_alert_states', ['kind' => 'inconsistency', 'active' => true]);
        $this->assertDatabaseCount('notifications', $count);
    }

    public function test_supply_migration_is_resumable_and_preserves_existing_history(): void
    {
        $this->add(20);
        $e = $this->event(10);
        $before = DB::table('inventory_movements')->get()->toJson();
        $migration = require database_path('migrations/2026_12_03_000006_extend_inventory_supply.php');
        $migration->up();
        $this->assertSame($before, DB::table('inventory_movements')->get()->toJson());
        $this->assertEquals(10, $this->supply($e)['reserved']);
        $this->assertDatabaseCount('inventory_supply_control', 1);
    }

    public function test_options_and_reports_are_backend_connected_without_financial_fields(): void
    {
        $this->add(20);
        $e = $this->event(25);
        $this->getJson('/api/inventory/options')->assertOk()->assertJsonPath('data.locations.0.id', $this->warehouse)->assertJsonMissingPath('data.products.0.purchase_cost');
        $this->getJson('/api/inventory/events?days=30&status=partial&location_id='.$this->warehouse)->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.event_id', $e->id)->assertJsonPath('data.data.0.missing', 5);
    }

    public function test_ledger_export_keeps_filters_historical_balances_and_formula_safety(): void
    {
        $this->product->update(['name' => '=FORMULA']);
        $this->add(10);
        $this->add(5);
        $response = $this->get('/api/inventory/movements/export?product_id='.$this->product->id.'&location_id='.$this->warehouse)->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=FORMULA", $csv);
        $this->assertStringContainsString('15', $csv);
        $this->assertStringContainsString('before', $csv);
    }

    public function test_warehouse_scope_and_distributor_role_cannot_mutate_other_locations(): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $u = User::factory()->create(['role_id' => DB::table('roles')->where('name', 'warehouse_manager')->value('id'), 'phone' => '3127771111']);
        DB::table('authorization_scopes')->insert(['user_id' => $u->id, 'kind' => 'warehouse', 'resource_id' => $this->warehouse]);
        $other = Data::insert('inventory_locations', ['name' => 'Almacén ajeno', 'code' => 'FORBIDDEN', 'type' => 'warehouse']);
        $outsideEvent = $this->event(3);
        $outsideEvent->forceFill(['inventory_location_id' => $other])->save();
        $this->actingAs($u, 'api')->getJson('/api/events/'.$outsideEvent->id.'/inventory-supply')->assertNotFound();
        $this->getJson('/api/events/'.$outsideEvent->id.'/preparation')->assertNotFound();
        $this->getJson('/api/inventory/options')->assertOk()->assertJsonCount(1, 'data.locations');
        $this->getJson('/api/inventory/needs?location_id='.$other)->assertNotFound();
        $this->postJson('/api/inventory/quick-movements', ['product_id' => $this->product->id, 'location_id' => $other, 'direction' => 'in', 'quantity' => 1, 'reason' => 'restock', 'notes' => 'Entrada fuera de asignación'], ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
        $partner = User::factory()->create(['role_id' => DB::table('roles')->where('name', 'commercial_partner')->value('id'), 'phone' => '3127771112']);
        $this->actingAs($partner, 'api')->getJson('/api/inventory/options')->assertForbidden();
        $this->getJson('/api/inventory/transfers')->assertForbidden();
    }

    public function test_cashier_with_warehouse_role_uses_assigned_sale_point_and_cannot_spend_event_holds(): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->add(10);
        $e = $this->event(8);
        $u = User::factory()->create(['role_id' => DB::table('roles')->where('name', 'cashier')->value('id'), 'phone' => '3127771122']);
        $u->roles()->attach(DB::table('roles')->where('name', 'warehouse_manager')->value('id'));
        DB::table('authorization_scopes')->insert(['user_id' => $u->id, 'kind' => 'sale_location', 'resource_id' => $this->warehouse]);
        $this->actingAs($u, 'api')->getJson('/api/cashier/context?location_id='.$this->warehouse)->assertOk()->assertJsonPath('data.products.data.0.available_stock', 2);
        $body = ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente de contado', 'method' => 'cash', 'physical_stock_confirmed' => true, 'warehouse_location_id' => $this->warehouse, 'items' => [['product_id' => $this->product->id, 'quantity' => '2']]];
        $this->postJson('/api/cashier/sales', $body)->assertCreated();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 8]);
        $this->getJson('/api/cashier/context?location_id='.$this->warehouse)->assertOk()->assertJsonPath('data.products.data.0.available_stock', 0)->assertJsonPath('data.products.data.0.can_sell', true);
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['quantity'] = '1';
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.stock_reconciliation.0.quantity', 1);
        $this->assertDatabaseCount('sales', 2);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 8]);
    }

    public function test_stand_reservations_do_not_reduce_the_matrix_available_stock(): void
    {
        $this->add(20);
        $stand = Data::insert('inventory_locations', ['name' => 'Puesto', 'code' => 'STAND-SUPPLY', 'type' => 'stand', 'inventory_area' => 'stand']);
        app(InventoryMovementService::class)->record($this->product->id, 10, null, $stand, 'adjustment_in', $this->admin->id, 'Mercancía recibida en puesto');
        $e = $this->event(5);
        app(InventorySupplyService::class)->synchronize($e, $this->admin->id, $stand);
        $stock = app(InventoryAvailabilityService::class)->stock($this->product, null, demandProjection: []);
        $this->assertEquals(20, $stock['physical_stock']);
        $this->assertEquals(0, $stock['reserved_stock']);
        $this->assertEquals(20, $stock['available_stock']);
    }

    public function test_count_can_refill_a_shared_pool_from_another_warehouse_without_transient_event_alerts(): void
    {
        $this->add(10);
        $e = $this->event(10);
        $e->forceFill(['inventory_location_id' => null])->save();
        $other = Data::insert('inventory_locations', ['name' => 'Almacén alterno', 'code' => 'ALTERNATE', 'type' => 'warehouse']);
        app(InventoryMovementService::class)->record($this->product->id, 10, null, $other, 'adjustment_in', $this->admin->id, 'Ingreso en almacén alterno');
        $before = DB::table('notifications')->where('data->event_id', $e->id)->count();
        $this->postJson('/api/inventory/counts', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 0, 'expected_quantity' => 10, 'purpose' => 'correction', 'notes' => 'Conteo físico sin unidades'], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('affected_events.0.missing', 0);
        $this->assertEquals(10, $this->supply($e)['reserved']);
        $this->assertDatabaseHas('requirement_allocations', ['warehouse_location_id' => $other, 'status' => 'reserved', 'quantity' => 10]);
        $this->assertSame($before, DB::table('notifications')->where('data->event_id', $e->id)->count());
    }

    public function test_web_inventory_needs_transfers_and_event_supply_render_with_original_shell(): void
    {
        $this->add(10);
        $e = $this->event(12);
        $this->actingAs($this->admin, 'web');
        foreach (['/panel/inventories', '/inventory/needs', '/inventory/transfers'] as $uri) {
            $this->get($uri)->assertOk()->assertSee('id="app-sidebar"', false)->assertSee('bg-primary-900', false)->assertSee('inventory-panel', false);
        }
        $this->get('/events/'.$e->id.'/preparation')->assertOk()->assertSee('Preparación del evento');
    }

    public function test_identified_event_assets_follow_physical_dispatch_and_real_return(): void
    {
        $this->product->forceFill(['tracks_individual_assets' => true, 'is_returnable' => true, 'is_consumable' => false])->save();
        $asset = Data::insert('inventory_assets', ['product_id' => $this->product->id, 'code' => 'ASSET-01', 'serial_number' => 'SERIAL-01', 'location_id' => $this->warehouse]);
        app(InventoryMovementService::class)->record($this->product->id, 1, null, $this->warehouse, 'adjustment_in', $this->admin->id, 'Activo identificado recibido', 'intelligent_capture');
        $e = $this->event(1);
        $actor = $this->admin->id;
        $employee = Data::insert('employees', ['name' => 'Técnico de activo', 'email' => 'asset-tech@example.com', 'phone' => '3121234567', 'salary' => 0, 'user_id' => $actor]);
        $e->employees()->attach($employee);
        $pre = app(\App\Services\Inventory\EventPreparationService::class);
        $pick = app(\App\Services\Inventory\EventPickingService::class);
        $pre->transition($e->id, false, $actor);
        $p = $pick->create($e->id, $this->warehouse, $actor);
        $pick->confirm($e->id, $p['picking']['id'], $p['items'][0]->id, 1, $actor);
        $pick->complete($e->id, $p['picking']['id'], $actor);
        $pre->transition($e->id, true, $actor);
        $d = $this->postJson('/api/events/'.$e->id.'/dispatches', ['picking_id' => $p['picking']['id'], 'technician_id' => $actor], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->json();
        $id = $d['dispatch']['id'];
        $this->postJson('/api/event-dispatches/'.$id.'/confirm', [], ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertEquals(1, $this->stock()['physical_stock']);
        $this->putJson('/api/event-dispatches/'.$id.'/identity', ['expected_version' => $d['dispatch']['version'], 'items' => [['dispatch_item_id' => $d['items'][0]['id'], 'serial_numbers' => ['SERIAL-01']]]])->assertOk();
        $this->postJson('/api/event-dispatches/'.$id.'/confirm', [], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('inventory_assets', ['id' => $asset, 'responsible_id' => $actor, 'location_id' => $d['dispatch']['destination_location_id']]);
        $ret = $this->postJson('/api/events/'.$e->id.'/returns', ['event_dispatch_id' => $id, 'warehouse_location_id' => $this->warehouse, 'items' => [['dispatch_item_id' => $d['items'][0]['id'], 'serial_number' => 'SERIAL-01', 'quantity_returned' => 1, 'quantity_consumed' => 0, 'quantity_damaged' => 0, 'quantity_lost' => 0]]], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->json('return.id');
        $this->postJson('/api/event-returns/'.$ret.'/confirm', [], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('inventory_assets', ['id' => $asset, 'location_id' => $this->warehouse, 'responsible_id' => null]);
        $this->assertEquals(1, $this->stock()['physical_stock']);
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_web_session_and_mobile_api_receive_the_same_authoritative_inventory_values(): void
    {
        $this->add(20);
        $event = $this->event(25);
        $this->actingAs($this->admin, 'web');
        foreach (['inventory', 'inventory/needs', 'events/'.$event->id.'/inventory-supply'] as $path) {
            $mobile = $this->getJson('/api/'.$path)->assertOk()->json('data');
            $web = $this->getJson('/inventory/operations/'.$path)->assertOk()->json('data');
            $this->assertEquals($mobile, $web);
        }
    }

    public function test_additional_requirements_after_dispatch_prepare_only_the_new_units(): void
    {
        $this->add(20);
        $event = $this->event(10);
        $actor = $this->admin->id;
        $employee = Data::insert('employees', ['name' => 'Técnico de entregas', 'email' => 'extra-delivery@example.com', 'phone' => '3121234567', 'salary' => 0, 'user_id' => $actor]);
        $event->employees()->attach($employee);
        $pre = app(\App\Services\Inventory\EventPreparationService::class);
        $pick = app(\App\Services\Inventory\EventPickingService::class);
        $ship = app(\App\Services\Inventory\EventDispatchService::class);
        $pre->transition($event->id, false, $actor);
        $p = $pick->create($event->id, $this->warehouse, $actor);
        $pick->confirm($event->id, $p['picking']['id'], $p['items'][0]->id, 10, $actor);
        $pick->complete($event->id, $p['picking']['id'], $actor);
        $pre->transition($event->id, true, $actor);
        $d = $ship->create($event->id, ['picking_id' => $p['picking']['id'], 'technician_id' => $actor], $actor);
        $ship->confirm($d['dispatch']['id'], $actor);
        $this->putJson('/api/admin/events/'.$event->id, ['event_date' => now()->addDays(12)->toDateTimeString()])->assertOk();
        $this->assertEquals(10, $this->stock()['physical_stock']);
        $requirement = DB::table('event_requirements')->where('event_id', $event->id)->value('id');
        $this->patchJson('/api/events/'.$event->id.'/inventory-requirements/'.$requirement, ['quantity' => 15, 'reason' => 'Cinco unidades adicionales autorizadas'], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.reserved', 5)->assertJsonPath('data.delivered', 10);
        $this->assertDatabaseHas('events', ['id' => $event->id, 'logistics_status' => 'preparing']);
        $this->assertEquals(10, $this->stock()['physical_stock']);
        $second = $pick->create($event->id, $this->warehouse, $actor);
        $this->assertCount(1, $second['items']);
        $this->assertEquals(5, $second['items'][0]->quantity_required);
        $pick->confirm($event->id, $second['picking']['id'], $second['items'][0]->id, 5, $actor);
        $pick->complete($event->id, $second['picking']['id'], $actor);
        $pre->transition($event->id, true, $actor);
        $d = $ship->create($event->id, ['picking_id' => $second['picking']['id'], 'technician_id' => $actor], $actor);
        $ship->confirm($d['dispatch']['id'], $actor);
        $this->assertEquals(5, $this->stock()['physical_stock']);
        $this->assertEquals(15, $this->supply($event)['delivered']);
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_unknown_stock_is_not_exhausted_and_zero_count_is_real_evidence_without_movement(): void
    {
        $this->assertSame('unknown', $this->stock()['stock_registration']);
        $this->getJson('/api/inventory?location_id='.$this->warehouse.'&stock_state=unknown')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/inventory?location_id='.$this->warehouse.'&stock_state=exhausted')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/inventory/overview?location_id='.$this->warehouse)->assertOk()->assertJsonPath('data.unknown_stock_products', 1)->assertJsonPath('data.exhausted_products', 0);
        app(\App\Services\Inventory\InventoryAlertService::class)->stock($this->product->id, $this->warehouse, $this->admin->id);
        $alert = Data::json(DB::table('inventory_alert_states')->where('kind', 'stock')->value('details'));
        $this->assertSame('unknown', $alert['status']);
        $body = ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 0, 'expected_quantity' => 0, 'purpose' => 'initial', 'notes' => 'Conteo físico vacío verificado'];
        $this->postJson('/api/inventory/counts', $body, ['Idempotency-Key' => 'verified-zero'])->assertOk()->assertJsonPath('movement_id', null);
        $this->postJson('/api/inventory/counts', $body, ['Idempotency-Key' => 'verified-zero'])->assertOk();
        $this->assertDatabaseCount('inventory_balances', 1);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame('registered', $this->stock()['stock_registration']);
        $this->getJson('/api/inventory?location_id='.$this->warehouse.'&stock_state=exhausted')->assertOk()->assertJsonCount(1, 'data');
        $alert = Data::json(DB::table('inventory_alert_states')->where('kind', 'stock')->value('details'));
        $this->assertSame('exhausted', $alert['status']);
    }

    public function test_aggregate_partial_registration_does_not_leak_other_warehouses(): void
    {
        $this->add(8);
        $other = Data::insert('inventory_locations', ['name' => 'Otro almacén', 'code' => 'PARTIAL', 'type' => 'warehouse']);
        $this->getJson('/api/inventory?stock_state=partial')->assertOk()->assertJsonPath('data.0.physical_stock', 8)->assertJsonPath('data.0.registered_locations', 1)->assertJsonPath('data.0.expected_locations', 2);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $user = User::factory()->create(['role_id' => DB::table('roles')->where('name', 'warehouse_manager')->value('id'), 'phone' => '3127766554']);
        DB::table('authorization_scopes')->insert(['user_id' => $user->id, 'kind' => 'warehouse', 'resource_id' => $this->warehouse]);
        $this->actingAs($user, 'api')->getJson('/api/inventory')->assertOk()->assertJsonPath('data.0.stock_registration', 'registered')->assertJsonPath('data.0.expected_locations', 1);
        $this->getJson('/api/inventory?location_id='.$other)->assertNotFound();
    }

    public function test_pending_sale_is_visible_and_physical_count_reconciles_without_second_deduction(): void
    {
        app(\App\Services\Inventory\SaleService::class)->save(['date' => now()->toDateString(), 'client_name' => 'Venta de prueba', 'warehouse_location_id' => $this->warehouse, 'status' => 'completed', 'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_price' => 10]]], $this->admin->id, null, true);
        $this->getJson('/api/inventory?location_id='.$this->warehouse.'&stock_state=reconciliation')->assertOk()->assertJsonPath('data.0.pending_sale_stock', 5)->assertJsonPath('data.0.needs_reconciliation', true);
        $alert = Data::json(DB::table('inventory_alert_states')->where('kind', 'stock')->value('details'));
        $this->assertSame('pending_reconciliation', $alert['status']);
        $body = ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 3, 'expected_quantity' => 0, 'purpose' => 'correction', 'notes' => 'Existencia actual después de entregar venta'];
        $this->postJson('/api/inventory/counts', $body, ['Idempotency-Key' => 'after-pending-sale'])->assertOk()->assertJsonPath('reconciled_sale_lines', 1);
        $this->postJson('/api/inventory/counts', $body, ['Idempotency-Key' => 'after-pending-sale'])->assertOk();
        $this->assertEquals(3, $this->stock()['physical_stock']);
        $this->getJson('/api/inventory?location_id='.$this->warehouse.'&stock_state=reconciliation')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_ledger_filters_by_sale_and_transfer_preserve_running_balance_and_export(): void
    {
        $this->add(10);
        $sale = app(\App\Services\Inventory\SaleService::class)->save(['date' => now()->toDateString(), 'client_name' => 'Venta de prueba', 'warehouse_location_id' => $this->warehouse, 'status' => 'completed', 'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 10]]], $this->admin->id);
        $saleId = $sale['sale']['id'];
        $this->getJson('/api/inventory/movements?sale_id='.$saleId.'&location_id='.$this->warehouse)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.balance', 8)->assertJsonPath('data.0.source_document', 'Venta #'.$saleId);
        $csv = $this->get('/api/inventory/movements/export?sale_id='.$saleId.'&location_id='.$this->warehouse)->assertOk()->streamedContent();
        $this->assertStringContainsString('Documento de origen', $csv);
        $this->assertStringContainsString('Venta #'.$saleId, $csv);
        $destination = Data::insert('inventory_locations', ['name' => 'Destino', 'code' => 'TRACE', 'type' => 'warehouse']);
        $service = app(InventoryTransferService::class);
        $transfer = $service->create($this->admin, ['request_id' => (string) Str::uuid(), 'from_location_id' => $this->warehouse, 'to_location_id' => $destination, 'notes' => 'Traslado real de prueba', 'items' => [['product_id' => $this->product->id, 'quantity' => 1]]]);
        $id = $transfer['transfer']->id;
        $service->transition($id, $this->admin, 'send');
        $service->transition($id, $this->admin, 'receive');
        $this->getJson('/api/inventory/movements?origin=transfer&transfer_id='.$id)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/inventory/movements?origin=not-a-document')->assertUnprocessable();
    }
}
