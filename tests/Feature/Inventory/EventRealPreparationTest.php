<?php

namespace Tests\Feature\Inventory;

use App\Models\Event;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Mobile\MobileContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventRealPreparationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private int $warehouse;

    private Product $product;

    private Event $event;

    private int $requirement;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125551001']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Prueba']);
        $this->warehouse = Data::insert('inventory_locations', ['name' => 'Almacén de prueba', 'code' => 'REAL', 'type' => 'warehouse']);
        $this->product = $this->product('Original');
        $this->event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(3), 'phone' => '3125551002', 'client_name' => 'Evento sintético', 'event_address' => 'Prueba', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $this->warehouse]);
        $this->requirement = Data::insert('event_requirements', ['event_id' => $this->event->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => '2.000', 'snapshot' => ['product_id' => $this->product->id, 'product_name' => 'Original histórico', 'quantity_required' => '2.000']]);
        $this->actingAs($this->actor, 'api');
    }

    private function product(string $name, bool $tracked = true, string $unit = 'pz'): Product
    {
        $p = new Product;
        $p->forceFill(['name' => $name, 'sku' => (string) Str::uuid(), 'description' => 'Prueba', 'unit' => $unit, 'product_role_id' => 1, 'active' => true, 'is_event_usable' => true, 'tracks_inventory' => $tracked, 'requires_document_review' => false])->save();
        if ($tracked) {
            app(InventoryMovementService::class)->record($p->id, 10, null, $this->warehouse, 'adjustment_in', $this->actor->id, 'Saldo sintético');
        }

        return $p;
    }

    private function state(): array
    {
        return $this->getJson('/api/events/'.$this->event->id.'/preparation?actual_only=1')->assertOk()->json();
    }

    private function command(string $action, array $data = [], ?array $frozen = null)
    {
        $payload = $frozen ?? array_merge(['request_id' => (string) Str::uuid(), 'expected_version' => $this->state()['version']], $data);

        return $this->postJson('/api/events/'.$this->event->id.'/preparation/operations/'.$action, $payload);
    }

    private function assign(Product $p, string $quantity = '2.000', array $extra = [])
    {
        return $this->command('allocate_real', array_merge(['requirement_id' => $this->requirement, 'product_id' => $p->id, 'warehouse_location_id' => $this->warehouse, 'quantity' => $quantity, 'covers_quantity' => $quantity, 'reason' => 'Selección manual autorizada'], $extra));
    }

    public function test_multiple_actual_products_and_partial_preparation_keep_original_and_do_not_move_stock(): void
    {
        $replacement = $this->product('Sustitución manual', true, 'kg');
        $before = DB::table('inventory_balances')->orderBy('id')->get()->toJson();
        $this->assign($this->product, '1.000')->assertOk();
        $data = $this->assign($replacement, '3.000', ['covers_quantity' => '1.000'])->assertOk()->json('data');
        $row = $data['requirements'][0];
        $this->assertSame('Original histórico', $row['name']);
        $this->assertSame('2.000', $row['assigned']);
        $this->assertCount(2, $row['assignments']);
        $this->assertSame('substitution', $row['assignments'][1]['kind']);
        $this->command('prepare_real', ['allocation_id' => $row['assignments'][1]['id'], 'quantity' => '1.500'])->assertOk()->assertJsonPath('data.requirements.0.prepared', '0.500');
        $this->assertSame($before, DB::table('inventory_balances')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->assertDatabaseCount('event_picking_items', 1);
        $this->assertDatabaseHas('requirement_allocations', ['id' => $row['assignments'][1]['id'], 'status' => 'replaced']);
        $this->assertSame('existing_record_at_adoption', Data::json(DB::table('event_requirements')->value('original_snapshot'))['provenance']);
    }

    public function test_untracked_additional_is_explicit_and_never_creates_or_claims_stock(): void
    {
        $untracked = $this->product('Sin control', false, 'kg');
        $payload = ['product_id' => $untracked->id, 'warehouse_location_id' => $this->warehouse, 'quantity' => '1.125', 'reason' => 'Adicional solicitado'];
        $this->command('allocate_real', $payload)->assertUnprocessable();
        $data = $this->command('allocate_real', $payload + ['unverified_inventory_acknowledged' => true])->assertOk()->json('data');
        $extra = collect($data['requirements'])->firstWhere('additional', true);
        $this->assertFalse($extra['assignments'][0]['tracks_inventory']);
        $this->assertSame('0.000', $extra['assignments'][0]['reserved']);
        $this->command('prepare_real', ['allocation_id' => $extra['assignments'][0]['id'], 'quantity' => '1.125'])->assertOk();
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $untracked->id]);
        $this->assertDatabaseMissing('inventory_movements', ['product_id' => $untracked->id]);
        $this->assertFalse((bool) $untracked->fresh()->tracks_inventory);
    }

    public function test_retries_are_idempotent_and_old_versions_or_other_event_lines_cannot_overwrite(): void
    {
        $state = $this->state();
        $payload = ['request_id' => (string) Str::uuid(), 'expected_version' => $state['version'], 'requirement_id' => $this->requirement, 'product_id' => $this->product->id, 'warehouse_location_id' => $this->warehouse, 'quantity' => '1.000', 'covers_quantity' => '1.000'];
        $this->command('allocate_real', frozen: $payload)->assertOk();
        $this->command('allocate_real', frozen: $payload)->assertOk();
        $this->assertDatabaseCount('requirement_allocations', 1);
        $payload['request_id'] = (string) Str::uuid();
        $this->command('allocate_real', frozen: $payload)->assertConflict();
        $this->event = $this->event->replicate();
        $this->event->save();
        $this->command('prepare_real', ['allocation_id' => DB::table('requirement_allocations')->value('id'), 'quantity' => '1.000'])->assertNotFound();
    }

    public function test_competing_events_cannot_reserve_more_than_the_central_balance(): void
    {
        DB::table('inventory_balances')->where('product_id', $this->product->id)->update(['quantity' => '1.000']);
        $this->assign($this->product, '1.000')->assertOk();
        $other = $this->event->replicate();
        $other->save();
        $this->event = $other;
        $this->requirement = Data::insert('event_requirements', ['event_id' => $other->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => '2.000', 'snapshot' => []]);
        $this->assign($this->product, '1.000')->assertUnprocessable();
        $this->assertDatabaseCount('requirement_allocations', 1);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'quantity' => '1.000']);
    }

    public function test_permissions_and_reconciliation_require_explicit_evidence(): void
    {
        $this->command('reconcile_real', ['reason' => 'Sin declaración de consumo'])->assertUnprocessable();
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'events.preparation.equipment']);
        $this->assign($this->product)->assertForbidden();
        $this->assertDatabaseCount('requirement_allocations', 0);
    }

    public function test_integer_proportions_preserve_large_quantities_without_float_overflow(): void
    {
        $this->assertSame(49999999999999, MobileContract::portion(99999999999999, 50000000000000, 100000000000000));
        $this->assertSame(333, MobileContract::portion(1000, 1, 3));
        $this->assertSame(1000, MobileContract::portion(1000, 3, 3));
    }

    public function test_edit_is_atomic_audited_and_cannot_change_prepared_history(): void
    {
        $id = $this->assign($this->product, '1.000')->assertOk()->json('data.requirements.0.assignments.0.id');
        $this->command('update_real', ['allocation_id' => $id, 'product_id' => $this->product->id, 'warehouse_location_id' => $this->warehouse, 'quantity' => '11.000', 'covers_quantity' => '1.000', 'reason' => 'Corrección'])->assertUnprocessable();
        $this->assertDatabaseHas('requirement_allocations', ['id' => $id, 'status' => 'reserved', 'quantity' => 1]);
        $this->command('update_real', ['allocation_id' => $id, 'product_id' => $this->product->id, 'warehouse_location_id' => $this->warehouse, 'quantity' => '2.000', 'covers_quantity' => '1.000', 'reason' => 'Corrección autorizada'])->assertOk();
        $this->assertDatabaseHas('requirement_allocations', ['id' => $id, 'status' => 'replaced']);
        $next = DB::table('requirement_allocations')->where('parent_allocation_id', $id)->value('id');
        $this->command('prepare_real', ['allocation_id' => $next, 'quantity' => '2.000'])->assertOk();
        $this->command('update_real', ['allocation_id' => $next, 'product_id' => $this->product->id, 'warehouse_location_id' => $this->warehouse, 'quantity' => '1.000', 'reason' => 'Cambio tardío'])->assertUnprocessable();
        $this->assertDatabaseHas('inventory_audits', ['action' => 'actual_allocation_replaced', 'entity_id' => $id]);
        DB::table('products')->where('id', $this->product->id)->update(['catalog_name' => 'Nombre posterior']);
        $this->assertSame('Original', $this->state()['requirements'][0]['assignments'][1]['name']);
    }

    private function technician(): User
    {
        $role = Role::firstOrCreate(['name' => 'technician']);
        $tech = User::factory()->create(['role_id' => $role->id, 'phone' => '3125551010']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $level = Data::insert('experience_levels', ['name' => 'Prueba', 'description' => 'Prueba']);
        $employee = Data::insert('employees', ['name' => $tech->name, 'email' => $tech->email, 'phone' => $tech->phone, 'salary' => 100, 'experience_level_id' => $level, 'user_id' => $tech->id]);
        DB::table('employee_event')->insert(['event_id' => $this->event->id, 'employee_id' => $employee, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('events')->where('id', $this->event->id)->update(['responsible_technician_id' => $tech->id]);

        return $tech;
    }

    private function departureAction(array $state, string $action, array $values = [], ?User $actor = null): array
    {
        $this->actingAs($actor ?? $this->actor, 'api');

        return $this->postJson('/api/event-departures/'.$state['departure']['id'].'/'.$action, ['request_id' => (string) Str::uuid(), 'expected_version' => $state['departure']['version']] + $values)->assertOk()->json('data');
    }

    public function test_partial_native_handoff_receipt_and_validated_return_preserve_stock_and_coverage(): void
    {
        $tech = $this->technician();
        $this->assign($this->product)->assertOk();
        $id = DB::table('requirement_allocations')->value('id');
        $this->command('prepare_real', ['allocation_id' => $id, 'quantity' => '1.000'])->assertOk();
        $departure = $this->command('departure_real')->assertOk()->json('data.departure_id');
        $s = $this->getJson('/api/event-departures/'.$departure)->assertOk()->json('data');
        $s = $this->departureAction($s, 'deliver', ['items' => [['line_id' => $s['lines'][0]['id'], 'quantity' => '1.000']]]);
        $s = $this->departureAction($s, 'receive', ['handoff_id' => $s['handoffs'][0]['id'], 'items' => [['item_id' => $s['handoffs'][0]['items'][0]['id'], 'quantity' => '1.000', 'condition' => 'good']]], $tech);
        $s = $this->departureAction($s, 'issue_pass', ['handoff_id' => $s['handoffs'][0]['id']]);
        $payload = ['request_id' => (string) Str::uuid(), 'expected_version' => $s['departure']['version'], 'handoff_id' => $s['handoffs'][0]['id']];
        $this->postJson('/api/event-departures/'.$departure.'/release', $payload)->assertOk();
        $this->postJson('/api/event-departures/'.$departure.'/release', $payload)->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 9]);
        $actual = $this->state();
        $this->assertSame('partial_delivery', $actual['state']);
        $this->assertSame('2.000', $actual['requirements'][0]['assigned']);
        $this->assertFalse($actual['can_reconcile']);
        $custody = $this->getJson('/api/event-custody/'.$tech->id)->assertOk()->json('data');
        $line = $custody['lines'][0];
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $custody['version'], 'custodian_id' => $tech->id, 'items' => [['dispatch_item_id' => $line['dispatch_item_id'], 'quantity' => '2.000']]];
        $this->postJson('/api/event-collections', $body)->assertUnprocessable();
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['quantity'] = '1.000';
        $collection = $this->postJson('/api/event-collections', $body)->assertOk()->json('data');
        $intake = ['request_id' => (string) Str::uuid(), 'expected_version' => $collection['collection']['version'], 'warehouse_location_id' => $this->warehouse, 'items' => [['collection_item_id' => $collection['items'][0]['id'], 'quantity_good' => '1.000', 'quantity_damaged' => '0.000']]];
        $this->postJson('/api/event-collections/'.$collection['collection']['id'].'/intake', $intake)->assertOk();
        $this->postJson('/api/event-collections/'.$collection['collection']['id'].'/intake', $intake)->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 10]);
        $this->assertSame('2.000', $this->state()['requirements'][0]['assigned']);
        $this->assertFalse($this->state()['can_reconcile']);
    }

    public function test_untracked_delivery_and_explicit_consumption_never_create_stock(): void
    {
        $cancelled = Data::insert('event_requirements', ['event_id' => $this->event->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => 1, 'status' => 'cancelled', 'snapshot' => ['product_name' => 'Partida cancelada autorizada']]);
        $tech = $this->technician();
        $p = $this->product('No controlado', false);
        $this->assign($p, '2.000', ['unverified_inventory_acknowledged' => true])->assertOk();
        $id = DB::table('requirement_allocations')->value('id');
        $this->command('prepare_real', ['allocation_id' => $id, 'quantity' => '2.000'])->assertOk();
        $departure = $this->command('departure_real')->assertOk()->json('data.departure_id');
        $s = $this->getJson('/api/event-departures/'.$departure)->assertOk()->json('data');
        $s = $this->departureAction($s, 'deliver', ['items' => [['line_id' => $s['lines'][0]['id'], 'quantity' => '2.000']]]);
        $s = $this->departureAction($s, 'receive', ['handoff_id' => $s['handoffs'][0]['id'], 'items' => [['item_id' => $s['handoffs'][0]['items'][0]['id'], 'quantity' => '2.000', 'condition' => 'good']]], $tech);
        $s = $this->departureAction($s, 'issue_pass', ['handoff_id' => $s['handoffs'][0]['id']]);
        $s = $this->departureAction($s, 'release', ['handoff_id' => $s['handoffs'][0]['id']]);
        $actual = $this->state();
        $a = collect($actual['requirements'][0]['assignments'])->firstWhere('status', 'dispatched');
        $this->assertSame('2.000', $a['received']);
        $this->assertSame('0.000', $a['consumed']);
        $this->assertFalse($actual['can_reconcile']);
        $custody = $this->getJson('/api/event-custody/'.$tech->id)->assertOk()->json('data');
        $payload = ['request_id' => (string) Str::uuid(), 'expected_version' => $custody['version'], 'custodian_id' => $tech->id, 'stage' => 'field', 'kind' => 'consumption', 'notes' => 'Consumo declarado de forma explícita', 'items' => [['dispatch_item_id' => $custody['lines'][0]['dispatch_item_id'], 'quantity' => '2.000']]];
        $this->postJson('/api/event-custody/adjust', $payload)->assertOk();
        $this->postJson('/api/event-custody/adjust', $payload)->assertOk();
        $this->assertTrue($this->state()['can_reconcile']);
        $this->command('reconcile_real', ['reason' => 'Conciliación validada'])->assertOk()->assertJsonPath('data.state', 'reconciled');
        $report = app(\App\Services\Inventory\EventRealPreparationReport::class)->rows([$this->event->id]);
        $this->assertSame('2.000', collect($report)->firstWhere('status', 'dispatched')['consumed']);
        $this->assertFalse(collect($report)->firstWhere('status', 'dispatched')['tracks_inventory']);
        DB::table('event_dispatches')->where('event_id', $this->event->id)->update(['status' => 'closed']);
        app(\App\Services\Inventory\EventReturnService::class)->closeReconciledEvent($this->event->id, $this->actor->id);
        $this->assertDatabaseHas('event_requirements', ['id' => $cancelled, 'status' => 'cancelled']);
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $p->id]);
        $this->assertDatabaseMissing('inventory_movements', ['product_id' => $p->id]);
    }

    public function test_package_snapshot_and_other_event_remain_independent_of_real_substitutions(): void
    {
        $package = \App\Models\Package::forceCreate(['name' => 'Paquete sintético', 'price' => 7500]);
        $source = Data::insert('package_requirements', ['package_id' => $package->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity' => 2, 'active' => true]);
        $this->event->packages()->attach($package->id, ['quantity' => 1, 'price' => 7000]);
        $other = $this->event->replicate();
        $other->client_name = 'Otro evento';
        $other->save();
        $other->packages()->attach($package->id, ['quantity' => 1, 'price' => 6500]);
        app(\App\Services\Inventory\EventRequirementService::class)->snapshot($other, $this->actor->id);
        $beforeOther = DB::table('event_requirements')->where('event_id', $other->id)->get()->toJson();
        $beforePackage = DB::table('package_requirements')->where('id', $source)->first();
        $this->assign($this->product('Real independiente'), '2.000')->assertOk();
        $this->assertEquals($beforePackage, DB::table('package_requirements')->where('id', $source)->first());
        $this->assertSame($beforeOther, DB::table('event_requirements')->where('event_id', $other->id)->get()->toJson());
        $this->assertDatabaseHas('event_package', ['event_id' => $this->event->id, 'package_id' => $package->id, 'price' => 7000]);
        DB::table('package_requirements')->where('id', $source)->update(['quantity' => 9]);
        $original = Data::json(DB::table('event_requirements')->where('event_id', $other->id)->value('original_snapshot'));
        $this->assertSame('contract_snapshot', $original['provenance']);
        $this->assertEquals(2, $original['requirement']['quantity_required']);
    }

    public function test_native_identified_equipment_still_prepares_alongside_actual_products(): void
    {
        $this->assign($this->product)->assertOk();
        $this->command('prepare_real', ['allocation_id' => DB::table('requirement_allocations')->value('id'), 'quantity' => '2.000'])->assertOk();
        $equipment = $this->product('Equipo identificado');
        app(InventoryMovementService::class)->record($equipment->id, 9, $this->warehouse, null, 'adjustment_out', $this->actor->id, 'Saldo sintético de equipo');
        DB::table('products')->where('id', $equipment->id)->update(['is_returnable' => true, 'tracks_individual_assets' => true]);

        Data::insert('inventory_assets', ['product_id' => $equipment->id, 'code' => 'REAL-ASSET-1', 'location_id' => $this->warehouse, 'condition' => 'good']);
        $r = Data::insert('event_requirements', ['event_id' => $this->event->id, 'requirement_type' => 'specific_product', 'product_id' => $equipment->id, 'quantity_required' => 1, 'snapshot' => ['product_name' => 'Equipo identificado', 'quantity_required' => 1]]);
        $physical = $this->getJson('/api/events/'.$this->event->id.'/preparation?physical_only=1')->assertOk()->json();
        $row = collect($physical['requirements'])->firstWhere('id', $r);
        $this->postJson('/api/events/'.$this->event->id.'/preparation/items/'.$r, ['status' => 'ready', 'quantity' => '1.000', 'asset_codes' => ['REAL-ASSET-1'], 'expected_fingerprint' => $row['expected_fingerprint']])->assertOk();
        $this->command('ready_real')->assertOk()->assertJsonPath('data.summary.ready', 2);
        $this->assertDatabaseHas('requirement_allocations', ['event_requirement_id' => $r, 'product_id' => $equipment->id, 'status' => 'picked', 'quantity' => 1]);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $equipment->id, 'location_id' => $this->warehouse, 'quantity' => 1]);
        $this->assertDatabaseCount('event_dispatches', 0);
    }

    public function test_integer_units_cannot_be_fractionally_reserved_or_prepared(): void
    {
        $this->assign($this->product, '1.125')->assertUnprocessable();
        $this->assign($this->product)->assertOk();
        $this->command('prepare_real', ['allocation_id' => DB::table('requirement_allocations')->value('id'), 'quantity' => '1.125'])->assertUnprocessable();
        $this->assertDatabaseCount('event_pickings', 0);
    }
}
