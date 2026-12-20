<?php

namespace Tests\Feature\Inventory;

use App\Models\Event;
use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\EventPickingService;
use App\Services\Inventory\EventPreparationService;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Inventory\RequirementAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventDepartureOperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $warehouse;

    private User $tech;

    private User $other;

    private Product $product;

    private int $location;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'technician']]);
        DB::table('product_roles')->insert(['id' => 7, 'name' => 'Equipo de prueba']);
        $this->warehouse = User::factory()->create(['role_id' => 1, 'phone' => '3120000100']);
        $this->tech = User::factory()->create(['role_id' => 2, 'phone' => '3120000101']);
        $this->other = User::factory()->create(['role_id' => 2, 'phone' => '3120000102']);
        $this->actingAs($this->warehouse, 'api');
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Almacén de pruebas', 'code' => 'WH-OPS', 'type' => 'warehouse']);
        $p = app(ProductCatalogService::class)->save(['name' => 'Radio de prueba', 'unit' => 'pza', 'product_role_id' => 7, 'is_returnable' => true, 'is_event_usable' => true, 'tracks_inventory' => true, 'requires_document_review' => false], $this->warehouse->id);
        $this->product = Product::findOrFail($p['id']);
        app(InventoryMovementService::class)->record($this->product->id, 20, null, $this->location, 'adjustment_in', $this->warehouse->id, 'Existencia ficticia inicial');
    }

    private function event(int $quantity = 5, ?User $tech = null): Event
    {
        $tech ??= $this->tech;
        $event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addHour(), 'phone' => '3120000103', 'client_name' => 'Cliente ficticio', 'event_address' => 'Lugar de pruebas', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $this->location, 'responsible_technician_id' => $tech->id]);
        $level = DB::table('experience_levels')->value('id') ?? InventoryData::insert('experience_levels', ['name' => 'Técnico', 'description' => 'Prueba']);
        $employee = DB::table('employees')->where('user_id', $tech->id)->value('id') ?? InventoryData::insert('employees', ['name' => $tech->name, 'email' => $tech->email, 'phone' => $tech->phone, 'salary' => 100, 'experience_level_id' => $level, 'user_id' => $tech->id]);
        DB::table('employee_event')->insert(['event_id' => $event->id, 'employee_id' => $employee, 'created_at' => now(), 'updated_at' => now()]);
        $requirement = InventoryData::insert('event_requirements', ['event_id' => $event->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => $quantity, 'snapshot' => ['product_name' => $this->product->name]]);
        app(RequirementAllocationService::class)->allocate($event->id, $requirement, ['warehouse_location_id' => $this->location, 'allocations' => [['product_id' => $this->product->id, 'quantity' => $quantity]]], $this->warehouse);
        $picking = app(EventPickingService::class)->create($event->id, $this->location, $this->warehouse->id);
        foreach ($picking['items'] as $item) {
            app(EventPickingService::class)->confirm($event->id, $picking['picking']['id'], $item->id, (float) $item->quantity_required, $this->warehouse->id);
        }
        app(EventPickingService::class)->complete($event->id, $picking['picking']['id'], $this->warehouse->id);
        app(EventPreparationService::class)->transition($event->id, true, $this->warehouse->id);

        return $event->fresh();
    }

    private function create(array $events, ?User $tech = null): array
    {
        return $this->postJson('/api/event-departures', ['request_id' => (string) Str::uuid(), 'technician_id' => ($tech ?? $this->tech)->id, 'event_ids' => array_map(fn ($e) => $e->id, $events), 'expected_versions' => collect($events)->mapWithKeys(fn ($e) => [$e->id => $e->preparation_version])->all(), 'compatibility_reviewed' => true])->assertOk()->json('data');
    }

    private function action(array $state, string $action, array $payload = [], ?User $actor = null): array
    {
        $this->actingAs($actor ?? $this->warehouse, 'api');

        return $this->postJson('/api/event-departures/'.$state['departure']['id'].'/'.$action, ['request_id' => (string) Str::uuid(), 'expected_version' => $state['departure']['version']] + $payload)->assertOk()->json('data');
    }

    private function verified(array $state, string $amount = '5.000'): array
    {
        $state = $this->action($state, 'deliver', ['items' => [['line_id' => $state['lines'][0]['id'], 'quantity' => $amount]]]);

        return $this->action($state, 'receive', ['handoff_id' => $state['handoffs'][0]['id'], 'items' => [['item_id' => $state['handoffs'][0]['items'][0]['id'], 'quantity' => $amount, 'condition' => 'good']]], $this->tech);
    }

    public function test_scoped_warehouse_collection_and_partial_intake_preserve_custody_and_stock(): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('users')->where('id', $this->warehouse->id)->update(['authorization_version' => 2]);
        DB::table('authorization_role_assignments')->insert(['user_id' => $this->warehouse->id, 'role_id' => DB::table('roles')->where('canonical_key', 'warehouse_manager')->value('id'), 'scope_type' => 'warehouse', 'scope_id' => $this->location, 'granted_by' => $this->warehouse->id, 'reason' => 'Prueba ficticia de custodia acotada', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('e', 64)]);
        $this->test_collection_and_next_day_partial_intake_keep_the_actual_custodians();
    }

    public function test_recording_full_payment_never_closes_a_pending_physical_return(): void
    {
        $departure = $this->released();
        $custody = $this->custody($this->tech);
        $collection = $this->postJson('/api/event-collections', ['request_id' => (string) Str::uuid(), 'expected_version' => $custody['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $custody['lines'][0]['dispatch_item_id'], 'quantity' => '1.000']]])->assertOk()->json('data');
        $eventId = $departure['events'][0]->id ?? $departure['events'][0]['id'];
        $event = Event::findOrFail($eventId);
        $logistics = $event->logistics_status;
        app(\App\Services\Admin\AdminEventService::class)->update($event->id, ['advance' => 6000], $this->warehouse->id);
        $this->assertSame($logistics, $event->fresh()->logistics_status);
        $this->assertDatabaseHas('event_collections', ['id' => $collection['collection']['id'], 'status' => 'pending_intake']);
        $this->assertDatabaseCount('event_intakes', 0);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 15]);
    }

    public function test_three_events_share_one_order_and_other_responsibles_cannot_be_mixed(): void
    {
        $events = [$this->event(2), $this->event(2), $this->event(2)];
        $state = $this->create($events);
        $this->assertCount(3, $state['events']);
        $this->assertCount(3, $state['lines']);
        $this->assertDatabaseCount('event_departures', 1);
        $different = $this->event(1, $this->other);
        $this->postJson('/api/event-departures', ['request_id' => (string) Str::uuid(), 'technician_id' => $this->tech->id, 'event_ids' => [$different->id], 'expected_versions' => [$different->id => $different->preparation_version]])->assertUnprocessable();
        $this->actingAs($this->other, 'api')->getJson('/api/event-departures/'.$state['departure']['id'])->assertForbidden();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 20]);
    }

    public function test_mismatch_is_preserved_and_no_physical_stock_moves_before_independent_agreement(): void
    {
        $state = $this->create([$this->event()]);
        $state = $this->action($state, 'deliver', ['items' => [['line_id' => $state['lines'][0]['id'], 'quantity' => '3.000']]]);
        $handoff = $state['handoffs'][0];
        $item = $handoff['items'][0];
        $this->postJson('/api/event-departures/'.$state['departure']['id'].'/receive', ['request_id' => (string) Str::uuid(), 'expected_version' => $state['departure']['version'], 'handoff_id' => $handoff['id'], 'items' => [['item_id' => $item['id'], 'quantity' => '3.000']]])->assertForbidden();
        $state = $this->action($state, 'receive', ['handoff_id' => $handoff['id'], 'items' => [['item_id' => $item['id'], 'quantity' => '2.000', 'notes' => 'Falta un radio']]], $this->tech);
        $this->assertSame('quantity_mismatch', $state['handoffs'][0]['status']);
        $this->assertSame('3.000', $state['handoffs'][0]['items'][0]['quantity_delivered']);
        $this->assertSame('2.000', $state['handoffs'][0]['items'][0]['quantity_received']);
        $this->actingAs($this->warehouse, 'api')->postJson('/api/event-departures/'.$state['departure']['id'].'/issue_pass', ['request_id' => (string) Str::uuid(), 'expected_version' => $state['departure']['version'], 'handoff_id' => $handoff['id']])->assertUnprocessable();
        $this->assertDatabaseMissing('inventory_movements', ['movement_type' => 'event_dispatch']);
        $this->assertDatabaseCount('event_custody_movements', 0);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 20]);
    }

    public function test_release_converts_one_reservation_and_retries_do_not_repeat_physical_movements(): void
    {
        $state = $this->verified($this->create([$this->event()]));
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 20]);
        $state = $this->action($state, 'issue_pass', ['handoff_id' => $state['handoffs'][0]['id']]);
        $this->actingAs($this->warehouse, 'api')->getJson('/api/event-departures/'.$state['departure']['id'].'/pass')->assertOk()->assertJsonPath('data.valid_for_departure', true);
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $state['departure']['version'], 'handoff_id' => $state['handoffs'][0]['id']];
        $url = '/api/event-departures/'.$state['departure']['id'].'/release';
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.departure.status', 'in_field');
        $this->postJson($url, $body)->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 15]);
        $this->assertEquals(5, DB::table('event_custody_movements')->where('kind', 'release')->sum('quantity'));
        $this->assertEquals(0, DB::table('requirement_allocations')->whereIn('status', ['reserved', 'picked'])->sum('quantity'));
        $stock = app(InventoryAvailabilityService::class)->stock($this->product, $this->location, demandProjection: []);
        $this->assertEquals(15, $stock['available_stock']);
        $this->assertDatabaseCount('event_dispatches', 1);
        $this->assertDatabaseCount('technician_receipts', 1);
        $changed = $body;
        $changed['notes'] = 'Otro payload';
        $this->postJson($url, $changed)->assertConflict();
    }

    public function test_partial_delivery_preserves_the_remaining_verified_reservation(): void
    {
        $state = $this->verified($this->create([$this->event()]), '3.000');
        $state = $this->action($state, 'issue_pass', ['handoff_id' => $state['handoffs'][0]['id']]);
        $state = $this->action($state, 'release', ['handoff_id' => $state['handoffs'][0]['id']]);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 17]);
        $this->assertEquals(2, DB::table('requirement_allocations')->whereIn('status', ['reserved', 'picked'])->sum('quantity'));
        $this->assertSame('2.000', $state['lines'][0]['quantity_pending_delivery']);
        $this->assertEquals(15, app(InventoryAvailabilityService::class)->stock($this->product, $this->location, demandProjection: [])['available_stock']);
        $this->assertDatabaseCount('event_custody_movements', 1);
    }

    private function released(): array
    {
        $state = $this->verified($this->create([$this->event()]));
        $state = $this->action($state, 'issue_pass', ['handoff_id' => $state['handoffs'][0]['id']]);

        return $this->action($state, 'release', ['handoff_id' => $state['handoffs'][0]['id']]);
    }

    private function custody(User $person): array
    {
        return $this->getJson('/api/event-custody/'.$person->id)->assertOk()->json('data');
    }

    public function test_collection_and_next_day_partial_intake_keep_the_actual_custodians(): void
    {
        $this->released();
        $this->travel(1)->days();
        $custody = $this->custody($this->tech);
        $payload = ['request_id' => (string) Str::uuid(), 'expected_version' => $custody['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $custody['lines'][0]['dispatch_item_id'], 'quantity' => '3.000']]];
        $collection = $this->postJson('/api/event-collections', $payload)->assertOk()->json('data');
        $this->postJson('/api/event-collections', $payload)->assertOk();
        $this->assertSame('2.000', $this->custody($this->tech)['lines'][0]['quantity']);
        $this->assertSame('3.000', $this->custody($this->warehouse)['lines'][0]['quantity']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 15]);
        $this->travel(1)->days();
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $collection['collection']['version'], 'warehouse_location_id' => $this->location, 'items' => [['collection_item_id' => $collection['items'][0]['id'], 'quantity_good' => '2.000', 'quantity_damaged' => '0.000']]];
        $url = '/api/event-collections/'.$collection['collection']['id'].'/intake';
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.items.0.quantity_pending_intake', '1.000');
        $this->postJson($url, $body)->assertOk();
        $this->assertSame('2.000', $this->custody($this->tech)['lines'][0]['quantity']);
        $this->assertSame('1.000', $this->custody($this->warehouse)['lines'][0]['quantity']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 17]);
        $this->assertDatabaseCount('event_collections', 1);
        $this->assertDatabaseCount('event_intakes', 1);
    }

    public function test_intake_separates_good_and_quarantined_stock_and_combined_operation_is_atomic(): void
    {
        $this->released();
        $c = $this->custody($this->tech);
        $damaged = InventoryData::insert('inventory_locations', ['name' => 'Cuarentena de prueba', 'code' => 'Q-OPS', 'type' => 'quarantine']);
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '4.000', 'condition' => 'good']], 'intake' => ['warehouse_location_id' => $this->location]];
        $this->postJson('/api/event-collections', $body)->assertOk()->assertJsonPath('data.collection.status', 'received');
        $c = $this->custody($this->tech);
        $body['request_id'] = (string) Str::uuid();
        $body['expected_version'] = $c['version'];
        $body['items'][0]['quantity'] = '1.000';
        $body['items'][0]['condition'] = 'damaged';
        // Invalid quarantine must roll back collection and intake together.
        $this->postJson('/api/event-collections', $body)->assertNotFound();
        $this->assertDatabaseCount('event_collections', 1);
        $this->assertSame('1.000', $this->custody($this->tech)['lines'][0]['quantity']);
        $body['request_id'] = (string) Str::uuid();
        $body['intake']['damaged_location_id'] = $damaged;
        $this->postJson('/api/event-collections', $body)->assertOk();
        $this->assertSame([], $this->custody($this->tech)['lines']);
        $this->assertSame([], $this->custody($this->warehouse)['lines']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 19]);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $damaged, 'quantity' => 1]);
    }

    public function test_transfer_holds_custody_and_prevents_competing_collection_until_acceptance(): void
    {
        $this->released();
        $c = $this->custody($this->tech);
        $this->actingAs($this->tech, 'api');
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'recipient_id' => $this->other->id, 'notes' => 'Apoyo en el siguiente evento', 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '1.000']]];
        $t = $this->postJson('/api/event-custody-transfers', $body)->assertOk()->json('data');
        $c = $this->custody($this->tech);
        $this->assertSame('5.000', $c['lines'][0]['quantity']);
        $this->assertSame('4.000', $c['lines'][0]['quantity_available']);
        $this->actingAs($this->warehouse, 'api')->postJson('/api/event-collections', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '5.000']]])->assertUnprocessable();
        $accept = ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'items' => [['item_id' => $t['items'][0]['id'], 'quantity' => '1.000']]];
        $url = '/api/event-custody-transfers/'.$t['transfer']['id'].'/accept';
        $this->actingAs($this->other, 'api')->postJson($url, $accept)->assertOk();
        $this->postJson($url, $accept)->assertOk();
        $this->assertSame('1.000', $this->custody($this->other)['lines'][0]['quantity']);
        $this->actingAs($this->warehouse, 'api');
        $this->assertSame('4.000', $this->custody($this->tech)['lines'][0]['quantity']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 15]);
        $this->assertDatabaseCount('event_custody_movements', 2);
    }

    public function test_individualizing_and_replacing_tags_preserves_physical_stock_and_identity(): void
    {
        app(InventoryMovementService::class)->record($this->product->id, 5, $this->location, null, 'adjustment_out', $this->warehouse->id, 'Ajuste ficticio previo');
        $body = ['request_id' => (string) Str::uuid(), 'product_id' => $this->product->id, 'location_id' => $this->location, 'expected_quantity' => '15.000', 'notes' => 'Individualizar cinco radios de prueba', 'units' => array_map(fn ($i) => ['code' => 'RADIO-PRUEBA-'.$i], range(1, 5))];
        $result = $this->postJson('/api/event-assets/individualize', $body)->assertOk()->assertJsonPath('data.generic_quantity', '10.000')->assertJsonPath('data.identified_quantity', 5)->json('data');
        $this->postJson('/api/event-assets/individualize', $body)->assertOk();
        $asset = $result['asset_ids'][0];
        $tag = $this->postJson('/api/event-identities/tags', ['request_id' => (string) Str::uuid(), 'asset_id' => $asset, 'expected_version' => 1, 'kind' => 'qr'])->assertOk()->json('data');
        $nfc = $this->postJson('/api/event-identities/tags', ['request_id' => (string) Str::uuid(), 'asset_id' => $asset, 'expected_version' => 2, 'kind' => 'nfc', 'value' => 'NFC-TEST-001'])->assertOk()->json('data');
        foreach (['RADIO-PRUEBA-1', $tag['value'], $nfc['value']] as $value) {
            $this->getJson('/api/event-identities/resolve?value='.urlencode($value))->assertOk()->assertJsonPath('data.identity_id', $asset);
        }
        $replacement = $this->postJson('/api/event-identities/tags', ['request_id' => (string) Str::uuid(), 'asset_id' => $asset, 'expected_version' => 3, 'kind' => 'qr', 'replace_tag_id' => $tag['tag_id'], 'notes' => 'Etiqueta dañada'])->assertOk()->json('data');
        $this->getJson('/api/event-identities/resolve?value='.$tag['value'])->assertGone();
        $this->getJson('/api/event-identities/resolve?value='.$replacement['value'])->assertOk()->assertJsonPath('data.identity_id', $asset);
        $this->getJson('/api/event-identities/resolve?value='.$replacement['value'])->assertOk();
        $this->assertDatabaseCount('inventory_assets', 5);
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 15]);
        $this->actingAs($this->tech, 'api')->postJson('/api/event-assets/individualize', $body)->assertForbidden();
    }

    public function test_kit_snapshot_distinguishes_prior_shortage_from_new_pending_return(): void
    {
        $event = $this->event(1);
        $state = $this->create([$event]);
        $template = $this->postJson('/api/event-kit-templates', ['request_id' => (string) Str::uuid(), 'name' => 'Kit ficticio', 'components' => [['product_id' => $this->product->id, 'quantity' => '4.000']]])->assertOk()->json('data');
        $kit = $this->postJson('/api/event-kits', ['request_id' => (string) Str::uuid(), 'template_id' => $template['id'], 'warehouse_location_id' => $this->location, 'components' => [['product_id' => $this->product->id, 'quantity' => '3.000']]])->assertOk()->json('data.kit');
        $state = $this->action($state, 'assign_kit', ['kit_id' => $kit['id'], 'kit_version' => 1]);
        $this->assertSame('1.000', $state['kits'][0]['items'][0]['quantity_prior_missing']);
        $this->assertDatabaseCount('event_kit_loans', 1);
        $this->postJson('/api/event-kit-templates/'.$template['id'], ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'name' => 'Kit modificado', 'components' => [['product_id' => $this->product->id, 'quantity' => '8.000']]])->assertOk();
        app(EventPreparationService::class)->transition($event->id, false, $this->warehouse->id);
        $p = app(EventPickingService::class)->create($event->id, $this->location, $this->warehouse->id);
        foreach ($p['items'] as $item) {
            app(EventPickingService::class)->confirm($event->id, $p['picking']['id'], $item->id, (float) $item->quantity_required, $this->warehouse->id);
        }
        app(EventPickingService::class)->complete($event->id, $p['picking']['id'], $this->warehouse->id);
        app(EventPreparationService::class)->transition($event->id, true, $this->warehouse->id);
        $state = $this->action($state, 'refresh');
        $shared = collect($state['lines'])->firstWhere('shared', true);
        $this->assertNotNull($shared);
        $state = $this->action($state, 'deliver', ['items' => [['line_id' => $shared['id'], 'quantity' => '3.000']]]);
        $state = $this->action($state, 'receive', ['handoff_id' => $state['handoffs'][0]['id'], 'items' => [['item_id' => $state['handoffs'][0]['items'][0]['id'], 'quantity' => '3.000']]], $this->tech);
        $state = $this->action($state, 'issue_pass', ['handoff_id' => $state['handoffs'][0]['id']]);
        $state = $this->action($state, 'release', ['handoff_id' => $state['handoffs'][0]['id']]);
        $c = $this->custody($this->tech);
        $this->postJson('/api/event-collections', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '2.000']], 'intake' => ['warehouse_location_id' => $this->location]])->assertOk();
        $this->getJson('/api/event-departures/'.$state['departure']['id'])->assertOk()->assertJsonPath('data.kits.0.items.0.quantity_expected', '4.000')->assertJsonPath('data.kits.0.items.0.quantity_issued', '3.000')->assertJsonPath('data.kits.0.items.0.quantity_pending_return', '1.000')->assertJsonPath('data.kits.0.items.0.quantity_prior_missing', '1.000');
    }

    public function test_intake_reminders_are_deduplicated_and_related_to_the_collector(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->released();
        $c = $this->custody($this->tech);
        $collection = $this->postJson('/api/event-collections', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '3.000']]])->assertOk()->json('data');
        $scanner = app(\App\Services\Inventory\EventOperationReminderService::class);
        $scanner->scan($this->warehouse);
        $this->assertSame(0, DB::table('inventory_alert_states')->where('kind', 'event_operation')->where('active', true)->count());
        $this->travel(12)->hours();
        $scanner->scan($this->warehouse);
        $notices = DB::table('notifications')->where('type', 'event_operation')->count();
        $this->assertGreaterThan(0, $notices);
        $scanner->scan($this->warehouse);
        $this->assertEquals($notices, DB::table('notifications')->where('type', 'event_operation')->count());
        $this->travel(12)->hours();
        $scanner->scan($this->warehouse);
        $scanner->scan($this->warehouse);
        $this->assertSame(1, DB::table('mobile_incidents')->where('category', 'intake_overdue')->count());
        $incident = DB::table('mobile_incidents')->where('category', 'intake_overdue')->first();
        $this->assertSame($this->warehouse->id, $incident->subject_user_id);
        $this->assertSame('undetermined', $incident->responsibility);
        $this->assertSame(0, (int) $incident->confirmed_cost_cents);
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $collection['collection']['version'], 'warehouse_location_id' => $this->location, 'items' => [['collection_item_id' => $collection['items'][0]['id'], 'quantity_good' => '3.000', 'quantity_damaged' => '0.000']]];
        $this->postJson('/api/event-collections/'.$collection['collection']['id'].'/intake', $body)->assertOk();
        $scanner->scan($this->warehouse);
        $this->assertSame(0, DB::table('inventory_alert_states')->where('kind', 'event_operation')->where('active', true)->count());
        $this->getJson('/api/event-operation-control/files/'.$this->tech->id)->assertOk()->assertJsonPath('data.metrics.confirmed.count', 0);
    }

    public function test_historical_cut_is_immutable_after_a_next_day_intake(): void
    {
        $this->released();
        $day = now(config('event_operations.timezone'))->toDateString();
        $cut = $this->postJson('/api/event-operation-control/cut', ['request_id' => (string) Str::uuid(), 'day' => $day])->assertOk()->assertJsonPath('data.immutable', true)->json('data');
        $this->assertSame('5.000', $cut['snapshot']['closing_balances'][0]['quantity']);
        $this->travel(1)->days();
        $c = $this->custody($this->tech);
        $this->postJson('/api/event-collections', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '2.000']], 'intake' => ['warehouse_location_id' => $this->location]])->assertOk();
        $again = $this->getJson('/api/event-operation-control/cut?day='.$day)->assertOk()->json('data');
        $this->assertSame($cut, $again);
        $this->assertSame('3.000', $this->custody($this->tech)['lines'][0]['quantity']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 17]);
    }

    public function test_high_value_transfer_requires_an_additional_authorization_and_expired_proposals_release_holds(): void
    {
        $this->released();
        DB::table('products')->where('id', $this->product->id)->update(['purchase_cost' => '2000.00']);
        $c = $this->custody($this->tech);
        $this->actingAs($this->tech, 'api');
        $t = $this->postJson('/api/event-custody-transfers', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'recipient_id' => $this->other->id, 'notes' => 'Equipo de alto valor', 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '1.000']]])->assertOk()->assertJsonPath('data.transfer.requires_approval', true)->json('data');
        $url = '/api/event-custody-transfers/'.$t['transfer']['id'];
        $accept = ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'items' => [['item_id' => $t['items'][0]['id'], 'quantity' => '1.000']]];
        $this->actingAs($this->other, 'api')->postJson($url.'/accept', $accept)->assertUnprocessable();
        $this->postJson($url.'/approve', ['request_id' => (string) Str::uuid(), 'expected_version' => 1])->assertForbidden();
        $this->actingAs($this->warehouse, 'api')->postJson($url.'/approve', ['request_id' => (string) Str::uuid(), 'expected_version' => 1])->assertOk();
        $accept['expected_version'] = 2;
        $this->actingAs($this->other, 'api')->postJson($url.'/accept', $accept)->assertOk();
        $this->actingAs($this->warehouse, 'api');
        $c = $this->custody($this->tech);
        $this->actingAs($this->tech, 'api');
        $this->postJson('/api/event-custody-transfers', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'recipient_id' => $this->other->id, 'notes' => 'Prueba de vencimiento', 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '1.000']]])->assertOk();
        $this->assertSame('3.000', $this->custody($this->tech)['lines'][0]['quantity_available']);
        $this->travel(13)->hours();
        app(\App\Services\Inventory\EventOperationReminderService::class)->scan($this->warehouse);
        $this->assertSame('4.000', $this->custody($this->tech)['lines'][0]['quantity_available']);
        $this->assertDatabaseCount('event_custody_movements', 2);
    }

    public function test_real_pdfs_keep_the_authorized_balance_spanish_and_immutable_revisions(): void
    {
        $this->withoutExceptionHandling();
        $event = $this->event(1);
        $event->update(['price' => '5300.00', 'advance' => '1500.00', 'event_date' => '2026-12-18 18:30:00', 'notes' => 'Observaciones de montaje: Águila, revisión y protección.']);
        $state = $this->create([$event->fresh()]);
        $generate = function ($kind, $id) {
            $preview = $this->getJson('/api/event-operation-documents/preview?'.http_build_query(['kind' => $kind, 'resource_id' => $id]))->assertOk()->json('data');

            return $this->postJson('/api/event-operation-documents', ['request_id' => (string) Str::uuid(), 'kind' => $kind, 'resource_id' => $id, 'expected_version' => $preview['version']])->assertOk()->json('data');
        };
        foreach (['preparation' => $event->id, 'technician' => $event->id, 'consolidated' => $state['departure']['id']] as $kind => $id) {
            $document = $generate($kind, $id);
            $response = $this->get($document['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Document-Outdated', 'false');
            $this->assertStringContainsString('/documentos/operacion/revisiones/', $response->headers->get('X-Document-QR-URL'));
            $bytes = $response->getContent();
            $this->assertStringStartsWith('%PDF-', $bytes);
            $text = (new \Smalot\PdfParser\Parser)->parseContent($bytes)->getText();
            if ($kind === 'technician') {
                foreach (['5,300.00', '1,500.00', '3,800.00', 'diciembre'] as $expected) {
                    $this->assertStringContainsString($expected, $text);
                }
            }
            if ($kind === 'preparation') {
                $this->assertStringNotContainsString('3,800.00', $text);
            }
            $this->assertStringNotContainsString('December', $text);
            $this->assertStringNotContainsString('@if', $text);
            $this->assertStringNotContainsString('@endif', $text);
            file_put_contents('/private/tmp/psr-operation-'.$kind.'.pdf', $bytes);
        }
        $old = $generate('technician', $event->id);
        $event->update(['advance' => '1600.00']);
        $this->get($old['url'])->assertOk()->assertHeader('X-Document-Outdated', 'true');
        $new = $generate('technician', $event->id);
        $this->assertSame($old['revision'] + 1, $new['revision']);
        $historic = $this->get($old['url'])->assertOk()->getContent();
        $this->assertStringContainsString('3,800.00', (new \Smalot\PdfParser\Parser)->parseContent($historic)->getText());
        DB::table('roles')->insert(['id' => 3, 'name' => 'warehouse']);
        $this->warehouse->forceFill(['role_id' => 3])->save();
        $this->withExceptionHandling()->get($new['url'])->assertForbidden();
    }

    public function test_printed_revision_qr_requires_a_current_session_and_resource_permission(): void
    {
        $event = $this->event(1);
        $preview = $this->getJson('/api/event-operation-documents/preview?kind=technician&resource_id='.$event->id)->assertOk()->json('data');
        $document = $this->postJson('/api/event-operation-documents', ['request_id' => (string) Str::uuid(), 'kind' => 'technician', 'resource_id' => $event->id, 'expected_version' => $preview['version']])->assertOk()->json('data');
        $qr = $this->get($document['url'])->assertOk()->headers->get('X-Document-QR-URL');
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        \Illuminate\Support\Facades\Auth::shouldUse('web');
        $this->getJson($qr)->assertUnauthorized();
        $this->actingAs($this->warehouse, 'web')->get($qr)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->other, 'web')->get($qr)->assertForbidden();
    }

    public function test_reports_preserve_stock_and_loss_requires_authorized_reconciliation(): void
    {
        $state = $this->released();
        $before = DB::table('inventory_movements')->count();
        $custody = $this->custody($this->tech);
        $item = $custody['lines'][0]['dispatch_item_id'];
        $report = ['request_id' => (string) Str::uuid(), 'expected_version' => $custody['version'], 'items' => [['dispatch_item_id' => $item, 'quantity_consumed' => '0', 'quantity_returned' => '4', 'quantity_damaged' => '0', 'quantity_lost' => '1', 'notes' => 'Una unidad no localizada']]];
        $this->actingAs($this->tech, 'api')->postJson('/api/event-custody/return-report', $report)->assertOk();
        $this->postJson('/api/event-custody/return-report', $report)->assertOk();
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $custody = $this->custody($this->tech);
        $this->assertSame('5.000', $custody['lines'][0]['quantity']);
        $adjust = ['request_id' => (string) Str::uuid(), 'expected_version' => $custody['version'], 'custodian_id' => $this->tech->id, 'kind' => 'loss', 'stage' => 'field', 'notes' => 'Extravío verificado por almacén', 'items' => [['dispatch_item_id' => $item, 'quantity' => '1']]];
        $this->postJson('/api/event-custody/adjust', $adjust)->assertForbidden();
        $this->actingAs($this->warehouse, 'api')->postJson('/api/event-custody/adjust', $adjust)->assertOk();
        $this->postJson('/api/event-custody/adjust', $adjust)->assertOk();
        $this->assertSame($before + 1, DB::table('inventory_movements')->count());
        $this->assertSame('4.000', $this->custody($this->tech)['lines'][0]['quantity']);
        $this->assertDatabaseHas('mobile_incidents', ['origin_type' => 'custody_adjustment', 'responsibility' => 'undetermined', 'confirmed_cost_cents' => 0]);
    }

    public function test_maintenance_separates_identified_stock_without_changing_total_physical_units(): void
    {
        $asset = $this->postJson('/api/event-assets/individualize', ['request_id' => (string) Str::uuid(), 'product_id' => $this->product->id, 'location_id' => $this->location, 'expected_quantity' => '20', 'notes' => 'Identificación ficticia', 'units' => [['code' => 'RADIO-MANT']]])->assertOk()->json('data.asset_ids.0');
        $quarantine = InventoryData::insert('inventory_locations', ['name' => 'Revisión ficticia', 'code' => 'Q-MANT', 'type' => 'quarantine']);
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'location_id' => $quarantine, 'condition' => 'maintenance', 'notes' => 'Falla de batería revisada'];
        $this->postJson('/api/event-assets/'.$asset.'/maintenance', $body)->assertOk()->assertJsonPath('data.asset.condition', 'maintenance');
        $this->postJson('/api/event-assets/'.$asset.'/maintenance', $body)->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 19]);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $quarantine, 'quantity' => 1]);
        $this->postJson('/api/event-assets/'.$asset.'/maintenance', ['request_id' => (string) Str::uuid(), 'expected_version' => 2, 'location_id' => $this->location, 'condition' => 'good', 'notes' => 'Batería reemplazada y revisada'])->assertOk();
        $this->assertSame(20.0, (float) DB::table('inventory_balances')->where('product_id', $this->product->id)->sum('quantity'));
        $this->actingAs($this->tech, 'api')->postJson('/api/event-assets/'.$asset.'/maintenance', $body)->assertForbidden();
    }

    public function test_individualized_units_remain_compatible_with_existing_inventory_transfers(): void
    {
        $asset = $this->postJson('/api/event-assets/individualize', ['request_id' => (string) Str::uuid(), 'product_id' => $this->product->id, 'location_id' => $this->location, 'expected_quantity' => '20', 'notes' => 'Identificación de traslado', 'units' => [['code' => 'RADIO-TRASLADO']]])->assertOk()->json('data.asset_ids.0');
        $target = InventoryData::insert('inventory_locations', ['name' => 'Destino ficticio', 'code' => 'WH-TR', 'type' => 'warehouse']);
        $service = app(\App\Services\Inventory\InventoryTransferService::class);
        $transfer = $service->create($this->warehouse, ['request_id' => (string) Str::uuid(), 'from_location_id' => $this->location, 'to_location_id' => $target, 'notes' => 'Traslado de unidad identificada', 'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'asset_ids' => [$asset]]]]);
        $service->transition($transfer['transfer']->id, $this->warehouse, 'send');
        $service->transition($transfer['transfer']->id, $this->warehouse, 'receive');
        $this->assertDatabaseHas('inventory_assets', ['id' => $asset, 'location_id' => $target]);
        $this->assertSame(20.0, (float) DB::table('inventory_balances')->where('product_id', $this->product->id)->sum('quantity'));
    }

    public function test_private_photos_evidence_and_incident_decisions_require_current_authorization(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $state = $this->released();
        $incident = $this->postJson('/api/event-operation-control/incidents', ['request_id' => (string) Str::uuid(), 'departure_id' => $state['departure']['id'], 'category' => 'damaged_item', 'description' => 'Daño reportado de prueba'])->assertOk()->json('data.incident');
        $payload = ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('evidencia.pdf', "%PDF-1.4\nEvidencia ficticia\n%%EOF")];
        $attachment = $this->post('/api/event-operation-control/incidents/'.$incident['id'].'/attachments', $payload, ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->post('/api/event-operation-control/incidents/'.$incident['id'].'/attachments', $payload, ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseCount('mobile_attachments', 1);
        $download = '/api/event-operation-control/incidents/'.$incident['id'].'/attachments/'.$attachment['id'];
        $this->get($download)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($this->other, 'api')->get($download, ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($this->warehouse, 'api');
        $version = 2;
        foreach (['pending_review', 'investigation', 'decision', 'closed'] as $stage) {
            $data = ['request_id' => (string) Str::uuid(), 'expected_version' => $version++, 'stage' => $stage, 'notes' => 'Revisión ficticia documentada'];
            if ($stage === 'investigation') {
                $data['subject_user_id'] = $this->tech->id;
            }
            if ($stage === 'decision') {
                $data += ['responsibility' => 'none', 'confirmed_cost_cents' => 99999, 'corrective_action' => 'Reparación programada sin responsabilidad determinada contra el técnico'];
            }
            $this->postJson('/api/event-operation-control/incidents/'.$incident['id'].'/review', $data)->assertOk();
        }
        $this->assertDatabaseHas('mobile_incidents', ['id' => $incident['id'], 'status' => 'resolved', 'responsibility' => 'none', 'confirmed_cost_cents' => 0]);
        $asset = $this->postJson('/api/event-assets/individualize', ['request_id' => (string) Str::uuid(), 'product_id' => $this->product->id, 'location_id' => $this->location, 'expected_quantity' => '15', 'notes' => 'Foto de activo ficticio', 'units' => [['code' => 'RADIO-FOTO']]])->assertOk()->json('data.asset_ids.0');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j4VQAAAAASUVORK5CYII=');
        $photo = ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('activo.png', $png)];
        $this->post('/api/event-assets/'.$asset.'/photo', $photo, ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/event-assets/'.$asset.'/photo', $photo, ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseCount('admin_media', 1);
        $this->get('/api/event-assets/'.$asset.'/photo')->assertOk();
        $this->actingAs($this->other, 'api')->get('/api/event-assets/'.$asset.'/photo', ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_all_three_documents_render_many_pages_without_empty_or_uncompiled_tables(): void
    {
        $event = $this->event(1);
        for ($i = 0; $i < 65; $i++) {
            InventoryData::insert('event_requirements', ['event_id' => $event->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => 1, 'snapshot' => ['product_name' => 'Artículo extenso Águila de prueba '.$i]]);
        }
        $state = $this->create([$event]);
        for ($i = 0; $i < 65; $i++) {
            InventoryData::insert('event_departure_handoffs', ['departure_id' => $state['departure']['id'], 'folio' => 'ENT-PDF-'.$i, 'delivered_by' => $this->warehouse->id, 'delivered_at' => now(), 'status' => 'cancelled', 'notes' => 'Acuse ficticio de prueba de paginación']);
        }
        foreach (['preparation' => $event->id, 'technician' => $event->id, 'consolidated' => $state['departure']['id']] as $kind => $id) {
            $service = app(\App\Services\Events\EventOperationDocumentService::class);
            $preview = $service->preview($this->warehouse, $kind, $id);
            $document = $service->generate($this->warehouse, ['request_id' => (string) Str::uuid(), 'kind' => $kind, 'resource_id' => $id, 'expected_version' => $preview['version']]);
            $bytes = $this->get($document['url'])->assertOk()->getContent();
            $pdf = (new \Smalot\PdfParser\Parser)->parseContent($bytes);
            $this->assertGreaterThan(1, count($pdf->getPages()));
            $this->assertStringNotContainsString('@endif', $pdf->getText());
            $this->assertStringNotContainsString('December', $pdf->getText());
            if ($kind === 'consolidated') {
                $this->assertStringContainsString('Sin partidas en este acuse histórico', $pdf->getText());
                $this->assertStringNotContainsString('Artículo / unidad', $pdf->getText());
            }
            file_put_contents('/private/tmp/psr-operation-'.$kind.'-multipage.pdf', $bytes);
        }
    }

    public function test_finalizing_an_extra_preserves_the_original_confirmed_picking(): void
    {
        $event = $this->event(1);
        $service = app(\App\Services\Inventory\EventPreparationOperations::class);
        $state = $service->mutate($this->warehouse, $event->id, 'extra', ['request_id' => (string) Str::uuid(), 'expected_version' => $service->version($event), 'product_id' => $this->product->id, 'quantity' => 2, 'reason' => 'Complemento']);
        foreach ($state['requirements'] as $row) {
            app(\App\Services\Inventory\EventPhysicalPreparation::class)->save($event->id, $row['id'], ['status' => 'ready', 'quantity' => $row['quantity'], 'expected_fingerprint' => $row['expected_fingerprint']], $this->warehouse);
        }
        $event->refresh();
        $this->postJson('/api/events/'.$event->id.'/preparation/operations/finalize', ['request_id' => (string) Str::uuid(), 'expected_version' => $service->version($event)])->assertOk()->assertJsonPath('data.summary.ready', 2);
        $this->assertDatabaseCount('event_picking_items', 2);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseHas('events', ['id' => $event->id, 'logistics_status' => 'ready']);
    }

    public function test_identified_handoff_holds_one_unit_and_receiver_must_verify_its_code(): void
    {
        $asset = $this->postJson('/api/event-assets/individualize', ['request_id' => (string) Str::uuid(), 'product_id' => $this->product->id, 'location_id' => $this->location, 'expected_quantity' => '20', 'notes' => 'Unidad identificada de prueba', 'units' => [['code' => 'RADIO-UNICO']]])->assertOk()->json('data.asset_ids.0');
        $state = $this->create([$this->event(1)]);
        $state = $this->action($state, 'deliver', ['items' => [['line_id' => $state['lines'][0]['id'], 'quantity' => '1.000', 'asset_codes' => ['RADIO-UNICO']]]]);
        $handoff = $state['handoffs'][0];
        $this->assertDatabaseHas('inventory_assets', ['id' => $asset, 'handoff_item_hold_id' => $handoff['items'][0]['id'], 'responsible_id' => null]);
        $second = $this->create([$this->event(1)]);
        $this->postJson('/api/event-departures/'.$second['departure']['id'].'/deliver', ['request_id' => (string) Str::uuid(), 'expected_version' => $second['departure']['version'], 'items' => [['line_id' => $second['lines'][0]['id'], 'quantity' => '1.000', 'asset_codes' => ['RADIO-UNICO']]]])->assertUnprocessable();
        $payload = ['request_id' => (string) Str::uuid(), 'expected_version' => $state['departure']['version'], 'handoff_id' => $handoff['id'], 'items' => [['item_id' => $handoff['items'][0]['id'], 'quantity' => '1.000', 'condition' => 'good']]];
        $this->actingAs($this->tech, 'api')->postJson('/api/event-departures/'.$state['departure']['id'].'/receive', $payload)->assertUnprocessable();
        $payload['items'][0]['asset_codes'] = ['RADIO-UNICO'];
        $this->postJson('/api/event-departures/'.$state['departure']['id'].'/receive', $payload)->assertOk()->assertJsonPath('data.handoffs.0.items.0.received_asset_ids.0', $asset);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_collection_extension_cancels_due_alerts_and_closed_order_preserves_commercial_status(): void
    {
        $state = $this->released();
        $event = $state['events'][0]['id'];
        DB::table('events')->where('id', $event)->update(['status' => 'completed']);
        $c = $this->custody($this->tech);
        $collection = $this->postJson('/api/event-collections', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '5.000']]])->assertOk()->json('data');
        $this->travel(13)->hours();
        $scanner = app(\App\Services\Inventory\EventOperationReminderService::class);
        $scanner->scan($this->warehouse);
        $this->assertGreaterThan(0, DB::table('inventory_alert_states')->where('kind', 'event_operation')->where('active', true)->count());
        $collection = $this->postJson('/api/event-collections/'.$collection['collection']['id'].'/extend', ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'intake_due_at' => now()->addDay()->toIso8601String(), 'notes' => 'Retención autorizada en traslado ficticio'])->assertOk()->json('data');
        $scanner->scan($this->warehouse);
        $this->assertSame(0, DB::table('inventory_alert_states')->where('kind', 'event_operation')->where('active', true)->count());
        $this->postJson('/api/event-departures/'.$state['departure']['id'].'/close', ['request_id' => (string) Str::uuid(), 'expected_version' => $state['departure']['version'], 'notes' => 'Intento antes de ingresar'])->assertUnprocessable();
        $this->postJson('/api/event-collections/'.$collection['collection']['id'].'/intake', ['request_id' => (string) Str::uuid(), 'expected_version' => 2, 'warehouse_location_id' => $this->location, 'items' => [['collection_item_id' => $collection['items'][0]['id'], 'quantity_good' => '5.000', 'quantity_damaged' => '0.000']]])->assertOk();
        $this->postJson('/api/event-departures/'.$state['departure']['id'].'/close', ['request_id' => (string) Str::uuid(), 'expected_version' => $state['departure']['version'], 'notes' => 'Salida conciliada con ingreso real'])->assertOk()->assertJsonPath('data.departure.status', 'closed');
        $this->assertDatabaseHas('events', ['id' => $event, 'status' => 'completed', 'logistics_status' => 'closed']);
    }

    public function test_scoped_warehouse_cannot_open_another_warehouse_order_collection_asset_or_documents(): void
    {
        $state = $this->released();
        $c = $this->custody($this->tech);
        $collection = $this->postJson('/api/event-collections', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $c['lines'][0]['dispatch_item_id'], 'quantity' => '1.000']]])->assertOk()->json('data');
        $elsewhere = InventoryData::insert('inventory_locations', ['name' => 'Almacén ajeno de prueba', 'code' => 'WH-OTHER', 'type' => 'warehouse']);
        $role = InventoryData::insert('roles', ['name' => 'warehouse_manager']);
        $manager = User::factory()->create(['role_id' => $role, 'phone' => '3120000199']);
        DB::table('authorization_scopes')->insert(['user_id' => $manager->id, 'kind' => 'warehouse', 'resource_id' => $elsewhere]);
        $this->actingAs($manager, 'api')->getJson('/api/event-departures/'.$state['departure']['id'])->assertNotFound();
        $this->getJson('/api/event-collections/'.$collection['collection']['id'])->assertNotFound();
        $this->getJson('/api/event-operation-documents/preview?kind=consolidated&resource_id='.$state['departure']['id'])->assertNotFound();
        $this->getJson('/api/event-custody/'.$this->tech->id)->assertOk()->assertJsonPath('data.lines', []);
        $this->getJson('/api/event-preparations')->assertOk()->assertJsonPath('data', []);
    }

    public function test_three_events_share_two_radios_and_finishing_one_event_does_not_reclaim_the_kit(): void
    {
        $radio = $this->product;
        $p = app(ProductCatalogService::class)->save(['name' => 'Cinta de prueba compartida', 'unit' => 'pza', 'product_role_id' => 7, 'is_returnable' => false, 'is_event_usable' => true, 'tracks_inventory' => true, 'requires_document_review' => false], $this->warehouse->id);
        $this->product = Product::findOrFail($p['id']);
        app(InventoryMovementService::class)->record($p['id'], 20, null, $this->location, 'adjustment_in', $this->warehouse->id, 'Consumibles ficticios');
        $events = [$this->event(1), $this->event(1), $this->event(1)];
        $state = $this->create($events);
        $this->product = $radio;
        $template = $this->postJson('/api/event-kit-templates', ['request_id' => (string) Str::uuid(), 'name' => 'Dos radios para tres eventos', 'components' => [['product_id' => $radio->id, 'quantity' => '2.000']]])->assertOk()->json('data');
        $kit = $this->postJson('/api/event-kits', ['request_id' => (string) Str::uuid(), 'template_id' => $template['id'], 'warehouse_location_id' => $this->location, 'components' => [['product_id' => $radio->id, 'quantity' => '2.000']]])->assertOk()->json('data.kit');
        $state = $this->action($state, 'assign_kit', ['kit_id' => $kit['id'], 'kit_version' => 1]);
        $service = app(\App\Services\Inventory\EventPreparationOperations::class);
        $physical = app(\App\Services\Inventory\EventPhysicalPreparation::class)->show($events[0]->id);
        foreach ($physical['requirements'] as $row) {
            app(\App\Services\Inventory\EventPhysicalPreparation::class)->save($events[0]->id, $row['id'], ['status' => 'ready', 'quantity' => $row['quantity'], 'expected_fingerprint' => $row['expected_fingerprint']], $this->warehouse);
        }
        $this->postJson('/api/events/'.$events[0]->id.'/preparation/operations/finalize', ['request_id' => (string) Str::uuid(), 'expected_version' => $service->version($events[0]->fresh())])->assertOk();
        $state = $this->action($state, 'refresh');
        $this->assertCount(4, $state['lines']);
        $shared = collect($state['lines'])->where('shared', true);
        $this->assertSame('2.000', $shared->sole()['quantity_prepared']);
        $state = $this->action($state, 'deliver', ['items' => array_map(fn ($l) => ['line_id' => $l['id'], 'quantity' => $l['quantity_prepared']], $state['lines'])]);
        $h = $state['handoffs'][0];
        $state = $this->action($state, 'receive', ['handoff_id' => $h['id'], 'items' => array_map(fn ($l) => ['item_id' => $l['id'], 'quantity' => $l['quantity_delivered'], 'condition' => 'good'], $h['items'])], $this->tech);
        $state = $this->action($state, 'issue_pass', ['handoff_id' => $h['id']]);
        $state = $this->action($state, 'release', ['handoff_id' => $h['id']]);
        $c = $this->custody($this->tech);
        $consumable = collect($c['lines'])->where('event_id', $events[0]->id)->where('is_returnable', false)->sole();
        $this->postJson('/api/event-custody/adjust', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'kind' => 'consumption', 'stage' => 'field', 'notes' => 'Uso del primer evento verificado', 'items' => [['dispatch_item_id' => $consumable['dispatch_item_id'], 'quantity' => '1.000']]])->assertOk();
        $this->assertFalse(app(\App\Services\Mobile\MobileMaterialsService::class)->hasPendingCustody($events[0]->id));
        $this->assertTrue(app(\App\Services\Mobile\MobileMaterialsService::class)->hasPendingCustody($events[1]->id));
        $this->assertDatabaseCount('event_kit_loans', 1);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $radio->id, 'location_id' => $this->location, 'quantity' => 18]);
        $this->assertDatabaseHas('event_departures', ['id' => $state['departure']['id'], 'status' => 'in_field']);
        $tag = $this->postJson('/api/event-identities/tags', ['request_id' => (string) Str::uuid(), 'kit_id' => $kit['id'], 'expected_version' => 2, 'kind' => 'qr'])->assertOk()->json('data');
        $c = $this->custody($this->tech);
        $kitLines = collect($c['lines'])->where('kit_loan_id', $state['kits'][0]['loan']['id']);
        $proposal = $this->actingAs($this->tech, 'api')->postJson('/api/event-custody-transfers', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'recipient_id' => $this->other->id, 'kit_loan_id' => $state['kits'][0]['loan']['id'], 'notes' => 'Préstamo completo verificado con sus dos radios', 'items' => $kitLines->map(fn ($l) => ['dispatch_item_id' => $l['dispatch_item_id'], 'quantity' => $l['quantity']])->values()->all()])->assertOk()->assertJsonPath('data.transfer.kit_snapshot.existing.0.quantity', '2.000')->json('data');
        $url = '/api/event-custody-transfers/'.$proposal['transfer']['id'].'/accept';
        $this->actingAs($this->other, 'api')->postJson($url, ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'items' => [['item_id' => $proposal['items'][0]['id'], 'quantity' => '1.000']], 'notes' => 'Recepción incompleta observada'])->assertUnprocessable();
        $this->postJson($url, ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'items' => [['item_id' => $proposal['items'][0]['id'], 'quantity' => '2.000']]])->assertOk();
        $this->getJson('/api/event-identities/resolve?value='.$tag['public_token'])->assertOk()->assertJsonPath('data.identity_id', $kit['id']);
        $this->getJson('/api/event-kits/'.$kit['id'])->assertOk()->assertJsonPath('data.loans.0.loan.snapshot.existing.0.quantity', '2.000');
        $this->getJson('/api/event-departures/'.$state['departure']['id'])->assertForbidden();

    }

    public function test_private_evidence_links_to_return_report_collection_and_intake_without_repeating_stock(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->released();
        $c = $this->custody($this->tech);
        $item = $c['lines'][0]['dispatch_item_id'];
        $this->actingAs($this->tech, 'api');
        $report = $this->postJson('/api/event-custody/return-report', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'items' => [['dispatch_item_id' => $item, 'quantity_consumed' => '0', 'quantity_returned' => '5', 'quantity_damaged' => '0', 'quantity_lost' => '0']]])->assertOk()->json('data.declarations.0.id');
        $file = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('evidencia.pdf', "%PDF-1.4\nEvidencia ficticia\n%%EOF");
        $reportPath = '/api/event-custody/return-reports/'.$report;
        $this->getJson($reportPath)->assertOk()->assertJsonPath('data.return_report.evidence_version', 1);
        $this->post($reportPath.'/attachments', ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'file' => $file()], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($this->warehouse, 'api');
        $c = $this->custody($this->tech);
        $collection = $this->postJson('/api/event-collections', ['request_id' => (string) Str::uuid(), 'expected_version' => $c['version'], 'custodian_id' => $this->tech->id, 'items' => [['dispatch_item_id' => $item, 'quantity' => '2.000']]])->assertOk()->json('data');
        $path = '/api/event-collections/'.$collection['collection']['id'];
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'file' => $file()];
        $attachment = $this->post($path.'/attachments', $body, ['Accept' => 'application/json'])->assertOk()->json('data.id');
        $this->post($path.'/attachments', $body, ['Accept' => 'application/json'])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.attachments')->assertJsonPath('data.collection.version', 2);
        $before = DB::table('inventory_movements')->count();
        $received = $this->postJson($path.'/intake', ['request_id' => (string) Str::uuid(), 'expected_version' => 2, 'warehouse_location_id' => $this->location, 'items' => [['collection_item_id' => $collection['items'][0]['id'], 'quantity_good' => '2.000', 'quantity_damaged' => '0.000']]])->assertOk()->json('data');
        $intakePath = $path.'/intakes/'.$received['intakes'][0]['id'];
        $intakeFile = $this->post($intakePath.'/attachments', ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'file' => $file()], ['Accept' => 'application/json'])->assertOk()->json('data.id');
        $this->assertSame($before + 1, DB::table('inventory_movements')->count());
        $this->actingAs($this->tech, 'api')->get($intakePath.'/attachments/'.$intakeFile)->assertOk();
        $this->get($intakePath.'/attachments/'.$attachment, ['Accept' => 'application/json'])->assertNotFound();
        $this->actingAs($this->other, 'api')->get($intakePath.'/attachments/'.$intakeFile, ['Accept' => 'application/json'])->assertForbidden();
        $this->getJson($reportPath)->assertForbidden();
    }

    public function test_history_audit_is_read_only_repeatable_and_never_invents_legacy_custody(): void
    {
        $before = DB::table('inventory_movements')->count();
        $service = app(\App\Services\Inventory\EventOperationHistoryAudit::class);
        $first = $service->report($this->warehouse);
        $second = $service->report($this->warehouse);
        $this->assertSame($first, $second);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->assertDatabaseCount('event_custody_movements', 0);
        $this->assertSame('20.000', $first['physical_balances'][0]['quantity']);
    }
}
