<?php

namespace Tests\Feature\Inventory;

use App\Models\Event;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\EventPickingService;
use App\Services\Inventory\EventPreparationOverview;
use App\Services\Inventory\EventPreparationService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryException;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\RequirementAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventPreparationUxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $warehouse;

    private Product $product;

    private Event $event;

    private int $requirement;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000015']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Prueba']);
        $this->warehouse = InventoryData::insert('inventory_locations', ['name' => 'Almacén de prueba', 'code' => 'TEST', 'type' => 'warehouse']);
        $this->product = $this->product('Producto solicitado');
        $this->event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(4), 'phone' => '3120000016', 'client_name' => 'Cliente de prueba', 'event_address' => 'Prueba', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $this->warehouse]);
        $this->requirement = InventoryData::insert('event_requirements', ['event_id' => $this->event->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => 2, 'allow_substitution' => false, 'snapshot' => ['product_name' => 'Producto solicitado']]);
        $this->actingAs($this->admin, 'api');
    }

    private function product(string $name): Product
    {
        $p = new Product;
        $p->forceFill(['name' => $name, 'sku' => 'TEST-'.Str::random(6), 'description' => 'Producto de prueba', 'product_role_id' => 1, 'unit' => 'pz', 'tracks_inventory' => true, 'is_event_usable' => true, 'active' => true])->save();

        return $p;
    }

    private function stock(float $quantity = 10): void
    {
        if ($quantity === 0.0) {
            InventoryData::insert('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 0]);

            return;
        }
        app(InventoryMovementService::class)->record($this->product->id, $quantity, null, $this->warehouse, 'adjustment_in', $this->admin->id, 'Prueba');
    }

    private function path(): string
    {
        return '/api/events/'.$this->event->id;
    }

    private function allocate(): void
    {
        app(RequirementAllocationService::class)->allocate($this->event->id, $this->requirement, ['warehouse_location_id' => $this->warehouse, 'allocations' => [['product_id' => $this->product->id, 'quantity' => 2]]], $this->admin);
    }

    private function overview(): array
    {
        return app(EventPreparationService::class)->show($this->event->id)['overview'];
    }

    public function test_specific_product_candidates_never_offer_unrelated_products(): void
    {
        $this->product('Producto ajeno');
        $this->stock();
        $this->getJson($this->path().'/requirements/'.$this->requirement.'/candidates?location_id='.$this->warehouse)->assertOk()->assertJsonCount(1, 'candidates')->assertJsonPath('candidates.0.product_id', $this->product->id)->assertJsonPath('candidates.0.eligible', true)->assertJsonMissingPath('candidates.0.score')->assertJsonMissingPath('candidates.0.reasons');
    }

    public function test_missing_inventory_is_not_confirmed_zero_and_get_does_not_create_stock(): void
    {
        $before = DB::table('inventory_movements')->count();
        $this->getJson($this->path().'/preparation')->assertOk()->assertJsonPath('overview.requirements.0.inventory.code', 'unknown')->assertJsonPath('overview.requirements.0.inventory.physical', null)->assertJsonPath('overview.summary.percent', 0)->assertJsonPath('overview.can_complete', false);
        $this->getJson($this->path().'/requirements/'.$this->requirement.'/candidates?location_id='.$this->warehouse)->assertOk()->assertJsonPath('candidates.0.inventory.code', 'unknown')->assertJsonPath('candidates.0.eligible', false);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('inventory_movements', $before);
        $this->assertDatabaseCount('inventory_alerts', 0);
    }

    public function test_confirmed_zero_is_displayed_separately(): void
    {
        $this->stock(0.0);
        $o = $this->overview();
        $this->assertSame('zero', $o['requirements'][0]['inventory']['code']);
        $this->assertSame(0.0, $o['requirements'][0]['inventory']['physical']);
        $this->assertSame('Existencia cero confirmada', $o['requirements'][0]['inventory']['label']);
    }

    public function test_pending_preparation_returns_requirement_specific_actionable_errors_and_rolls_back(): void
    {
        $this->postJson($this->path().'/preparation/complete')->assertUnprocessable()->assertJsonPath('code', 'PREPARATION_PREREQUISITES_PENDING')->assertJsonPath('message', 'Existe 1 requerimiento pendiente de revisión. Consulta el detalle para reservar o confirmar el surtido que falta.')->assertJsonStructure(['errors' => ['requirements']]);
        $this->assertDatabaseCount('event_preparations', 0);
        $this->assertDatabaseHas('events', ['id' => $this->event->id, 'logistics_status' => 'preparing']);
    }

    public function test_reservation_is_not_verified_physical_fulfillment(): void
    {
        $this->stock();
        $this->allocate();
        $o = $this->overview();
        $this->assertSame(0.0, $o['requirements'][0]['verified']);
        $this->assertEquals(0, $o['summary']['percent']);
        $this->assertEquals(2, $o['requirements'][0]['covered']);
        $this->assertFalse($o['can_complete']);
        $this->postJson($this->path().'/preparation/complete')->assertUnprocessable();
    }

    public function test_allocation_counter_without_actual_reservations_never_marks_ready(): void
    {
        DB::table('event_requirements')->where('id', $this->requirement)->update(['quantity_allocated' => 2, 'status' => 'allocated']);
        $this->assertEquals(2, $this->overview()['requirements'][0]['missing']);
        $this->postJson($this->path().'/preparation/complete')->assertUnprocessable();
    }

    public function test_verified_surtido_reaches_ready_and_retries_preserve_started_at_and_audit(): void
    {
        $this->stock();
        $this->postJson($this->path().'/preparation/start')->assertOk();
        $started = DB::table('event_preparations')->first()->started_at;
        $this->postJson($this->path().'/preparation/start')->assertOk();
        $this->allocate();
        $picking = app(EventPickingService::class)->create($this->event->id, $this->warehouse, $this->admin->id);
        foreach ($picking['items'] as $i) {
            app(EventPickingService::class)->confirm($this->event->id, $picking['picking']['id'], $i->id, (float) $i->quantity_required, $this->admin->id);
        }
        $this->assertEquals(0, $this->overview()['summary']['percent']);
        app(EventPickingService::class)->complete($this->event->id, $picking['picking']['id'], $this->admin->id);
        $this->postJson($this->path().'/preparation/complete')->assertOk()->assertJsonPath('overview.summary.percent', 100)->assertJsonPath('preparation.status', 'ready');
        $this->postJson($this->path().'/preparation/complete')->assertOk();
        $this->assertSame($started, DB::table('event_preparations')->first()->started_at);
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'preparation_completed')->count());
        DB::table('event_preparations')->where('event_id', $this->event->id)->update(['status' => 'in_progress']);
        $this->assertFalse($this->overview()['consistent']);
        $this->expectException(InventoryException::class);
        app(EventPreparationService::class)->assertReady($this->event->id);
    }

    public function test_stale_ready_state_is_explicit_and_cannot_be_used_for_dispatch(): void
    {
        DB::table('events')->where('id', $this->event->id)->update(['logistics_status' => 'ready']);
        InventoryData::insert('event_preparations', ['event_id' => $this->event->id, 'status' => 'ready', 'responsible_id' => $this->admin->id]);
        $o = $this->overview();
        $this->assertFalse($o['consistent']);
        $this->assertSame(1, $o['summary']['pending']);
        $this->expectException(InventoryException::class);
        app(EventPreparationService::class)->assertReady($this->event->id);
    }

    public function test_duplicate_allocation_retries_are_persistently_idempotent(): void
    {
        $this->stock();
        $url = $this->path().'/requirements/'.$this->requirement.'/allocations';
        $payload = ['warehouse_location_id' => $this->warehouse, 'allocations' => [['product_id' => $this->product->id, 'quantity' => 2]]];
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($url, $payload, ['Idempotency-Key' => 'reserve-once'])->assertOk();
        }
        $this->assertDatabaseCount('requirement_allocations', 1);
        $this->postJson($url, $payload, ['Idempotency-Key' => 'different-request'])->assertUnprocessable();
        $this->assertDatabaseCount('requirement_allocations', 1);
    }

    public function test_authorization_revocation_and_foreign_requirement_are_enforced(): void
    {
        $otherEvent = $this->event->replicate();
        $otherEvent->save();
        $other = InventoryData::insert('event_requirements', ['event_id' => $otherEvent->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => 1, 'snapshot' => []]);
        $this->getJson($this->path().'/requirements/'.$other.'/candidates')->assertNotFound();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'events.prepare']);
        $this->getJson($this->path().'/preparation')->assertForbidden();
        $this->postJson($this->path().'/preparation/start')->assertForbidden();
        $this->getJson($this->path().'/requirements/'.$this->requirement.'/candidates')->assertForbidden();
    }

    public function test_inventory_semantics_include_insufficient_reserved_protected_and_pending_verification(): void
    {
        $state = ['stock_registration' => 'registered', 'physical_stock_known' => true, 'needs_reconciliation' => false, 'physical_stock' => 10, 'reserved_stock' => 0, 'available_stock' => 10, 'protected_stock' => 0, 'protection' => ['excluded' => false]];
        $service = app(EventPreparationOverview::class);
        foreach ([[[], 'available'], [['available_stock' => 1], 'insufficient'], [['reserved_stock' => 9, 'available_stock' => 1], 'reserved'], [['protected_stock' => 9, 'available_stock' => 1], 'protected'], [['protection' => ['excluded' => true]], 'restricted'], [['needs_reconciliation' => true], 'reconciliation'], [['stock_registration' => 'partial', 'physical_stock_known' => false], 'partial']] as [$changes,$expected]) {
            $this->assertSame($expected, $service->stockState(array_replace($state, $changes), 2)['code']);
        }
    }

    public function test_diagnostics_are_hidden_for_warehouse_users_and_no_json_is_displayed_as_reason(): void
    {
        $role = Role::firstOrCreate(['name' => 'warehouse']);
        $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000017']);
        $this->actingAs($actor, 'api');
        $this->getJson($this->path().'/requirements/'.$this->requirement.'/candidates?location_id='.$this->warehouse)->assertOk()->assertJsonPath('candidates.0.diagnostic', null)->assertJsonPath('candidates.0.eligible', false);
    }

    public function test_closed_or_quotation_events_reject_preparation_without_side_effects(): void
    {
        foreach (['closed', 'cancelled', 'quotation'] as $status) {
            DB::table('events')->where('id', $this->event->id)->update(['status' => $status]);
            $this->postJson($this->path().'/preparation/start')->assertStatus($status === 'quotation' ? 422 : 409);
            $this->assertDatabaseCount('event_preparations', 0);
        }
    }

    public function test_explicit_reopening_of_stale_ready_preserves_history_and_is_audited_once(): void
    {
        DB::table('events')->where('id', $this->event->id)->update(['logistics_status' => 'ready']);
        InventoryData::insert('event_preparations', ['event_id' => $this->event->id, 'status' => 'ready', 'responsible_id' => $this->admin->id]);
        $this->postJson($this->path().'/preparation/start')->assertOk()->assertJsonPath('preparation.status', 'in_progress')->assertJsonPath('event.logistics_status', 'preparing');
        $this->postJson($this->path().'/preparation/start')->assertOk();
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'preparation_reopened')->count());
        $this->assertDatabaseCount('event_requirements', 1);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_ready_logistics_without_preparation_record_is_explicitly_inconsistent(): void
    {
        DB::table('events')->where('id', $this->event->id)->update(['logistics_status' => 'ready']);
        $this->assertFalse($this->overview()['consistent']);
    }

    public function test_warehouse_scope_blocks_candidate_reads_for_foreign_warehouses(): void
    {
        $role = Role::firstOrCreate(['name' => 'warehouse_manager']);
        $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000018']);
        DB::table('authorization_scopes')->insert(['user_id' => $actor->id, 'kind' => 'warehouse', 'resource_id' => $this->warehouse]);
        $other = InventoryData::insert('inventory_locations', ['name' => 'Otro almacén', 'code' => 'OTHER', 'type' => 'warehouse']);
        $this->actingAs($actor, 'api');
        $this->getJson($this->path().'/requirements/'.$this->requirement.'/candidates?location_id='.$other)->assertNotFound();
        $this->getJson($this->path().'/preparation')->assertOk();
    }

    private function quickPayload(array $ids = []): array
    {
        $data = $this->getJson($this->path().'/preparation')->assertOk()->json();

        return ['requirement_ids' => $ids ?: [$this->requirement], 'expected_fingerprint' => $data['confirmation']['fingerprint'], 'physically_prepared' => true];
    }

    public function test_count_then_one_explicit_confirmation_finishes_the_event(): void
    {
        $this->assertFalse($this->getJson($this->path().'/preparation')->json('confirmation.requirements.'.$this->requirement.'.eligible'));
        $this->postJson('/api/inventory/counts', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 10, 'expected_quantity' => 0, 'purpose' => 'correction', 'notes' => 'Conteo físico para preparación'])->assertOk();
        $this->assertDatabaseCount('event_picking_items', 0);
        $payload = $this->quickPayload();
        $this->postJson($this->path().'/preparation/confirm-items', $payload, ['Idempotency-Key' => 'prepare-physical-once'])->assertOk()->assertJsonPath('preparation.status', 'ready')->assertJsonPath('overview.summary.percent', 100);
        $this->postJson($this->path().'/preparation/confirm-items', $payload, ['Idempotency-Key' => 'prepare-physical-once'])->assertOk();
        $this->assertDatabaseCount('requirement_allocations', 1);
        $this->assertDatabaseCount('event_pickings', 1);
        $this->assertDatabaseCount('event_picking_items', 1);
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'preparation_items_acknowledged')->count());
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 10]);
        $this->assertDatabaseCount('event_dispatches', 0);
    }

    public function test_quick_confirmation_requires_physical_acknowledgement_and_current_data(): void
    {
        $this->stock();
        $payload = $this->quickPayload();
        $this->postJson($this->path().'/preparation/confirm-items', array_replace($payload, ['physically_prepared' => false]))->assertUnprocessable();
        $this->postJson($this->path().'/preparation/confirm-items', array_replace($payload, ['expected_fingerprint' => str_repeat('0', 64)]))->assertUnprocessable()->assertJsonPath('code', 'PREPARATION_REVIEW_CHANGED');
        $this->assertDatabaseCount('requirement_allocations', 0);
        $this->assertDatabaseCount('event_picking_items', 0);
    }

    public function test_quick_confirmation_never_creates_stock_or_accepts_unknown_inventory(): void
    {
        $this->postJson($this->path().'/preparation/confirm-items', $this->quickPayload())->assertUnprocessable();
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('event_preparations', 0);
    }

    public function test_quick_confirmation_checks_only_explicitly_selected_requirements(): void
    {
        $this->stock();
        $second = InventoryData::insert('event_requirements', ['event_id' => $this->event->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => 1, 'allow_substitution' => false, 'snapshot' => []]);
        $this->postJson($this->path().'/preparation/confirm-items', $this->quickPayload())->assertOk()->assertJsonPath('preparation.status', 'in_progress');
        $this->assertEquals(50, $this->overview()['summary']['percent']);
        $this->assertDatabaseMissing('requirement_allocations', ['event_requirement_id' => $second]);
        $this->assertDatabaseHas('event_requirements', ['id' => $second, 'quantity_allocated' => 0]);
    }

    public function test_quick_batch_failure_rolls_back_all_reservations_and_checks(): void
    {
        $this->stock(3);
        $second = InventoryData::insert('event_requirements', ['event_id' => $this->event->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => 2, 'allow_substitution' => false, 'snapshot' => []]);
        $this->postJson($this->path().'/preparation/confirm-items', $this->quickPayload([$this->requirement, $second]))->assertUnprocessable();
        $this->assertDatabaseCount('requirement_allocations', 0);
        $this->assertDatabaseCount('event_pickings', 0);
        $this->assertDatabaseCount('event_preparations', 0);
    }

    public function test_quick_confirmation_does_not_automatically_select_substitutions(): void
    {
        $this->stock();
        DB::table('event_requirements')->where('id', $this->requirement)->update(['requirement_type' => 'specification', 'product_id' => null]);
        $this->postJson($this->path().'/preparation/confirm-items', $this->quickPayload())->assertUnprocessable();
        $this->assertDatabaseCount('requirement_allocations', 0);
    }

    public function test_quick_confirmation_requires_prepare_permission_and_owned_requirement(): void
    {
        $this->stock();
        $payload = $this->quickPayload([999999]);
        $this->postJson($this->path().'/preparation/confirm-items', $payload)->assertNotFound();
        $payload = $this->quickPayload();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'events.prepare']);
        $this->postJson($this->path().'/preparation/confirm-items', $payload)->assertForbidden();
    }

    public function test_inventory_return_link_is_internal_authorized_and_keeps_requirement_context(): void
    {
        $this->actingAs($this->admin)->followingRedirects()->get('/inventory?preparation_event='.$this->event->id.'&preparation_requirement='.$this->requirement.'&return_to=https://example.com')->assertOk()->assertSee('data-preparation-return', false)->assertSee('/events/'.$this->event->id.'/preparation#ep-requirement-'.$this->requirement, false)->assertDontSee('href="https://example.com"', false);
        $this->followingRedirects()->get('/inventory?preparation_event='.$this->event->id.'&preparation_requirement=999999')->assertNotFound();
    }

    public function test_quick_confirmation_never_consumes_protected_units_without_authorized_review(): void
    {
        $this->stock(10);
        InventoryData::insert('inventory_protection_rules', ['name' => 'Reserva protegida', 'product_id' => $this->product->id, 'action' => 'protect_stock', 'protected_quantity' => 10, 'attribute_filters' => []]);
        $payload = $this->quickPayload();
        $this->postJson($this->path().'/preparation/confirm-items', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('allocation_rule_overrides', 0);
        $this->assertDatabaseCount('requirement_allocations', 0);
    }

    public function test_inventory_count_from_preparation_keeps_adjustment_permission_required(): void
    {
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'inventory.adjust']);
        $this->postJson('/api/inventory/counts', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 10, 'expected_quantity' => 0, 'purpose' => 'correction', 'notes' => 'Conteo'])->assertForbidden();
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    private function physicalRow(): array
    {
        return $this->getJson($this->path().'/preparation?physical_only=1')->assertOk()->json('requirements.0');
    }

    private function physicalSave(string $status, array $extra = [], ?string $key = null)
    {
        $row = $this->physicalRow();

        return $this->postJson($this->path().'/preparation/items/'.$this->requirement, ['status' => $status, 'expected_fingerprint' => $row['expected_fingerprint']] + $extra, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    public function test_physical_ready_accepts_unknown_and_zero_stock_without_inventory_side_effects(): void
    {
        $this->physicalSave('ready')->assertOk()->assertJsonPath('summary.ready', 1)->assertJsonPath('event.logistics_status', 'ready');
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('requirement_allocations', 0);
        $this->assertDatabaseCount('event_pickings', 0);
        $this->assertDatabaseCount('event_dispatches', 0);
        $this->physicalSave('pending')->assertOk()->assertJsonPath('event.logistics_status', 'preparing');
        $this->stock(0);
        $this->physicalSave('ready')->assertOk()->assertJsonPath('summary.percent', 100);
        $this->assertDatabaseHas('inventory_balances', ['quantity' => 0]);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_physical_missing_then_replacement_preserves_the_original_request_and_audit(): void
    {
        $replacement = $this->product('Producto llevado por el técnico');
        $this->physicalSave('unavailable')->assertOk()->assertJsonPath('requirements.0.status', 'unavailable')->assertJsonPath('summary.ready', 0);
        $this->physicalSave('ready', ['product_id' => $replacement->id, 'quantity' => 3])->assertOk()->assertJsonPath('requirements.0.replacement', true)->assertJsonPath('requirements.0.prepared_name', $replacement->name);
        $this->assertDatabaseHas('event_requirements', ['id' => $this->requirement, 'product_id' => $this->product->id, 'quantity_required' => 2, 'allow_substitution' => false]);
        $record = DB::table('event_physical_preparation_items')->first();
        $this->assertEquals(3, $record->prepared_quantity);
        $this->assertEquals($this->admin->id, $record->prepared_by);
        $this->assertSame(2, DB::table('inventory_audits')->where('action', 'physical_preparation_recorded')->count());
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('requirement_allocations', 0);
    }

    public function test_physical_changes_are_idempotent_and_reject_stale_or_foreign_requirements(): void
    {
        $row = $this->physicalRow();
        $payload = ['status' => 'ready', 'expected_fingerprint' => $row['expected_fingerprint']];
        $endpoint = $this->path().'/preparation/items/'.$this->requirement;
        $this->postJson($endpoint, $payload, ['Idempotency-Key' => 'physical-one'])->assertOk();
        $this->postJson($endpoint, $payload, ['Idempotency-Key' => 'physical-one'])->assertOk();
        $this->assertDatabaseCount('event_physical_preparation_items', 1);
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'physical_preparation_recorded')->count());
        $this->postJson($endpoint, $payload, ['Idempotency-Key' => 'physical-stale'])->assertUnprocessable()->assertJsonPath('code', 'PHYSICAL_PREPARATION_CHANGED');
        $this->postJson($this->path().'/preparation/items/999999', $payload)->assertNotFound();
    }

    public function test_contract_changes_require_a_new_physical_confirmation_and_missing_removes_ready(): void
    {
        $this->physicalSave('ready')->assertOk();
        DB::table('event_requirements')->where('id', $this->requirement)->update(['quantity_required' => 5]);
        $row = $this->physicalRow();
        $this->assertSame('pending', $row['status']);
        $this->assertTrue($row['needs_review']);
        $this->physicalSave('ready')->assertOk()->assertJsonPath('summary.ready', 1);
        $this->physicalSave('unavailable')->assertOk()->assertJsonPath('summary.pending', 1)->assertJsonPath('event.logistics_status', 'preparing');
    }

    public function test_physical_preparation_validates_product_and_event_state(): void
    {
        $this->physicalSave('ready', ['product_id' => 999999])->assertUnprocessable();
        $this->physicalSave('ready', ['quantity' => 0])->assertUnprocessable();
        DB::table('events')->where('id', $this->event->id)->update(['logistics_status' => 'dispatched']);
        $this->physicalSave('ready')->assertUnprocessable();
        $this->assertDatabaseCount('event_physical_preparation_items', 0);
        DB::table('events')->where('id', $this->event->id)->update(['status' => 'cancelled']);
        $this->physicalSave('ready')->assertStatus(409);
    }

    public function test_physical_preparation_reads_do_not_query_stock(): void
    {
        DB::enableQueryLog();
        $this->physicalRow();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();
        foreach (['inventory_balances', 'inventory_movements', 'requirement_allocations', 'event_picking_items'] as $table) {
            $this->assertStringNotContainsString($table, $queries);
        }
    }

    public function test_physical_preparation_requires_permission_and_warehouse_scope(): void
    {
        $payload = ['status' => 'ready', 'expected_fingerprint' => $this->physicalRow()['expected_fingerprint']];
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'events.prepare']);
        $this->postJson($this->path().'/preparation/items/'.$this->requirement, $payload)->assertForbidden();
        $role = Role::firstOrCreate(['name' => 'warehouse_manager']);
        $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000088']);
        $other = InventoryData::insert('inventory_locations', ['name' => 'Otro', 'code' => 'PHYS-OTHER', 'type' => 'warehouse']);
        DB::table('authorization_scopes')->insert(['user_id' => $actor->id, 'kind' => 'warehouse', 'resource_id' => $other]);
        $this->actingAs($actor, 'api');
        $this->getJson($this->path().'/preparation?physical_only=1')->assertNotFound();
        $this->postJson($this->path().'/preparation/items/'.$this->requirement, $payload)->assertNotFound();
        $this->assertDatabaseCount('event_physical_preparation_items', 0);
    }

    public function test_preparer_can_search_replacements_without_inventory_or_product_management_permissions(): void
    {
        $role = Role::create(['name' => 'Preparador físico', 'permissions_configured' => true]);
        $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000089']);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'events.prepare']);
        $this->actingAs($actor, 'api');
        $this->getJson('/api/products/search/options?q=Producto')->assertOk()->assertJsonPath('data.0.id', $this->product->id);
        $this->physicalSave('ready')->assertOk()->assertJsonPath('summary.ready', 1);
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
