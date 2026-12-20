<?php

namespace Tests\Feature\Authorization;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Authorization\EventAccess;
use App\Services\Inventory\InventoryData;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventScopedAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $person;

    private User $reviewer;

    private Event $event;

    private Event $foreign;

    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AuthorizationSeeder::class);
        $role = Role::firstOrCreate(['name' => 'user']);
        $this->person = User::factory()->create(['role_id' => $role->id, 'phone' => '3125554401']);
        $this->reviewer = User::factory()->create(['role_id' => $role->id, 'phone' => '3125554402']);
        DB::table('users')->whereIn('id', [$this->person->id, $this->reviewer->id])->update(['authorization_version' => 2]);
        $this->warehouse = InventoryData::insert('inventory_locations', ['name' => 'Almacén ficticio F4', 'code' => 'F4-A', 'type' => 'warehouse']);
        $other = InventoryData::insert('inventory_locations', ['name' => 'Otro almacén ficticio F4', 'code' => 'F4-B', 'type' => 'warehouse']);
        $this->event = $this->event($this->warehouse);
        $this->foreign = $this->event($other);
        $this->actingAs($this->person, 'api');
    }

    private function event(int $warehouse): Event
    {
        return Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'Cliente ficticio', 'phone' => '3125554499', 'event_address' => 'Lugar ficticio', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $warehouse, 'price' => 5500, 'advance' => 1000]);
    }

    private function grant(string $permission, ?User $user = null, ?int $event = null, string $type = 'event', array $extra = []): int
    {
        return DB::table('authorization_permission_assignments')->insertGetId(array_merge(['user_id' => ($user ?? $this->person)->id, 'permission' => $permission, 'scope_type' => $type, 'scope_id' => $event ?? $this->event->id, 'granted_by' => $this->reviewer->id, 'reason' => 'Concesión de prueba ficticia', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()], $extra));
    }

    private function readable(): void
    {
        $this->grant('events.view');
        $this->grant('events.view', $this->reviewer);
    }

    public function test_scoped_read_never_becomes_global_and_filters_totals_and_sensitive_fields(): void
    {
        $this->grant('events.preparation.view', null, $this->warehouse, 'warehouse');
        $this->assertFalse(app(AuthorizationService::class)->allows($this->person, 'events.preparation.view'));
        $this->getJson('/api/event-preparations?period=tomorrow')->assertOk()->assertJsonPath('summary.events', 1)->assertJsonPath('data.0.id', $this->event->id)->assertJsonMissingPath('data.0.price');
        $this->getJson('/api/events/'.$this->foreign->id.'/preparation?physical_only=1')->assertForbidden();
        $this->getJson('/api/events/'.$this->event->id.'/technician-sheet')->assertOk()->assertJsonPath('data.allowed_actions.prepare', false)->assertJsonPath('data.collection_summary', null);
        $this->grant('events.financial.manage', null, $this->warehouse, 'warehouse');
        $this->getJson('/api/events/'.$this->event->id.'/preparation?physical_only=1')->assertOk()->assertJsonMissingPath('event.price')->assertJsonMissingPath('event.contract_description');
        $this->getJson('/api/events/'.$this->event->id.'/preparation')->assertOk()->assertJsonMissingPath('event.price')->assertJsonMissingPath('event.contract_description');
    }

    public function test_field_permissions_do_not_allow_prices_advance_or_other_events_and_revocation_precedes_replay(): void
    {
        $this->readable();
        $grant = $this->grant('events.reschedule');
        $key = (string) Str::uuid();
        $payload = ['event_date' => now()->addDays(3)->format('Y-m-d H:i:s')];
        $this->withHeader('Idempotency-Key', $key)->putJson('/api/admin/events/'.$this->event->id, $payload)->assertOk()->assertJsonMissingPath('price');
        foreach (['price' => 1, 'advance' => 0, 'contract_description' => 'Sin permiso'] as $field => $value) {
            $this->withHeader('Idempotency-Key', (string) Str::uuid())->putJson('/api/admin/events/'.$this->event->id, [$field => $value])->assertForbidden();
        }
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->putJson('/api/admin/events/'.$this->foreign->id, $payload)->assertForbidden();
        DB::table('authorization_permission_assignments')->where('id', $grant)->update(['revoked_at' => now()]);
        $this->withHeader('Idempotency-Key', $key)->putJson('/api/admin/events/'.$this->event->id, $payload)->assertForbidden();
    }

    public function test_prepared_change_needs_a_second_person_and_rejects_stale_approval(): void
    {
        $this->readable();
        $this->grant('events.contract.update');
        $this->grant('events.after_preparation.approve'); // Multi-role never approves itself.
        $this->grant('events.after_preparation.approve', $this->reviewer);
        $this->event->forceFill(['logistics_status' => 'ready'])->save();
        $this->actingAs($this->person, 'web')->get('/panel/events/'.$this->event->id.'/changes')->assertOk()->assertSee('Solicitar cambio')->assertDontSee('payload[price]', false);
        $this->get('/panel/events/'.$this->event->id.'/edit')->assertForbidden();
        $this->actingAs($this->person, 'api');
        $base = '/api/events/'.$this->event->id.'/change-requests';
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->putJson('/api/admin/events/'.$this->event->id, ['notes' => 'Cambio solicitado'])->assertStatus(409);
        $this->postJson($base, ['request_id' => (string) Str::uuid(), 'action' => 'update', 'reason' => 'Motivo ficticio', 'payload' => ['notes' => 'Cambio solicitado']])->assertCreated();
        $id = DB::table('event_change_requests')->value('id');
        $this->postJson($base.'/'.$id.'/review', ['request_id' => (string) Str::uuid(), 'decision' => 'approve', 'reason' => 'Revisión propia'])->assertForbidden();
        $this->event->forceFill(['notes' => 'Otra revisión'])->save();
        $this->actingAs($this->reviewer, 'api')->postJson($base.'/'.$id.'/review', ['request_id' => (string) Str::uuid(), 'decision' => 'approve', 'reason' => 'Validado por otra persona'])->assertStatus(409);
        $this->assertDatabaseHas('event_change_requests', ['id' => $id, 'status' => 'pending']);
        $this->actingAs($this->person, 'api')->postJson($base, ['request_id' => (string) Str::uuid(), 'action' => 'update', 'reason' => 'Nueva revisión', 'payload' => ['notes' => 'Versión autorizada']])->assertCreated();
        $id = DB::table('event_change_requests')->max('id');
        $this->actingAs($this->reviewer, 'api')->postJson($base.'/'.$id.'/review', ['request_id' => (string) Str::uuid(), 'decision' => 'approve', 'reason' => 'Revisión independiente'])->assertOk();
        $this->assertDatabaseHas('events', ['id' => $this->event->id, 'notes' => 'Versión autorizada']);
        $this->assertDatabaseHas('event_change_requests', ['id' => $id, 'status' => 'applied', 'requested_by' => $this->person->id, 'reviewed_by' => $this->reviewer->id]);
    }

    public function test_cancellation_request_does_not_cancel_until_independently_approved(): void
    {
        $this->readable();
        $this->grant('events.cancel.request');
        $this->grant('events.cancel.approve', $this->reviewer);
        $path = '/api/events/'.$this->event->id.'/change-requests';
        $this->postJson($path, ['request_id' => (string) Str::uuid(), 'action' => 'cancel', 'reason' => 'Solicitud del cliente ficticio', 'payload' => []])->assertCreated();
        $this->assertSame('confirmed', $this->event->fresh()->status);
        $id = DB::table('event_change_requests')->value('id');
        $this->actingAs($this->reviewer, 'api')->postJson($path.'/'.$id.'/review', ['request_id' => (string) Str::uuid(), 'decision' => 'approve', 'reason' => 'Confirmado por otra persona'])->assertOk();
        $this->assertSame('cancelled', $this->event->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_inventory_quantity_kits_labels_imports_and_losses_are_independent_faculties(): void
    {
        $access = app(\App\Services\Inventory\InventoryAccess::class);
        $this->grant('inventory.adjust', null, $this->warehouse, 'warehouse');
        foreach (\App\Services\Inventory\InventoryAccess::OPERATIONS as $permission) {
            $this->assertFalse($access->operation($this->person, $permission, 'inventory.adjust', $this->warehouse));
        }
        $this->grant('inventory.identities.manage', null, $this->warehouse, 'warehouse');
        $this->assertTrue($access->operation($this->person, 'inventory.identities.manage', 'inventory.adjust', $this->warehouse));
        $this->assertFalse($access->operation($this->person, 'inventory.quantities.change', 'inventory.adjust', $this->warehouse));
        $this->assertFalse($access->operation($this->person, 'inventory.identities.manage', 'inventory.adjust', (int) $this->foreign->inventory_location_id));
        DB::table('users')->where('id', $this->person->id)->update(['status' => 'inactive']);
        $this->assertFalse(app(EventAccess::class)->any($this->person, 'inventory.identities.manage'));
        $this->assertFalse(app(EventAccess::class)->filter($this->person, DB::table('events'), 'inventory.identities.manage')->exists());
    }

    public function test_each_financial_faculty_is_independent_and_payment_does_not_close_logistics(): void
    {
        $this->readable();
        foreach (['price' => ['events.prices.update', 6000], 'advance' => ['events.advance.record', 6000], 'contract_description' => ['events.contract.update', 'Cláusula ficticia']] as $field => [$permission,$value]) {
            $this->grant($permission);
            $this->withHeader('Idempotency-Key', (string) Str::uuid())->putJson('/api/admin/events/'.$this->event->id, [$field => $value])->assertOk();
            $this->assertEquals($value, $this->event->fresh()->$field);
        }
        $this->assertSame('preparing', $this->event->fresh()->logistics_status);
        $this->assertDatabaseCount('event_custody_movements', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_supervisor_reviews_without_changing_physical_or_financial_declarations(): void
    {
        $this->grant('events.supervise');
        $incident = app(\App\Services\Inventory\EventOperationIncidentService::class)->detect($this->event->id, 'departure', 1, 'f4-supervision', 'quantity_mismatch', 'Diferencia ficticia', $this->reviewer->id, $this->reviewer->id);
        $path = '/api/event-operation-control/incidents/'.$incident;
        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.incident.confirmed_cost_cents');
        $this->postJson($path.'/review', ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'stage' => 'pending_review', 'notes' => 'Solicito revisar la evidencia'])->assertOk();
        $this->postJson($path.'/review', ['request_id' => (string) Str::uuid(), 'expected_version' => 2, 'stage' => 'investigation', 'notes' => 'No autorizado', 'confirmed_cost_cents' => 500])->assertForbidden();
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseHas('mobile_incidents', ['id' => $incident, 'description' => 'Diferencia ficticia', 'responsibility' => 'undetermined']);
    }

    public function test_helper_reads_assigned_capture_and_only_own_earnings_without_responsible_actions(): void
    {
        $this->grant('events.view_assigned');
        $this->grant('events.sheet.view');
        $level = InventoryData::insert('experience_levels', ['name' => 'Nivel ficticio', 'description' => 'Prueba']);
        foreach ([$this->person, $this->reviewer] as $user) {
            $employee = InventoryData::insert('employees', ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'salary' => 125, 'experience_level_id' => $level, 'user_id' => $user->id]);
            foreach ([$this->event, $this->foreign] as $event) {
                DB::table('employee_event')->insert(['employee_id' => $employee, 'event_id' => $event->id, 'salary' => 125, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->event->forceFill(['responsible_technician_id' => $this->reviewer->id])->save();
        $this->getJson('/api/events/'.$this->event->id.'/technician-sheet')->assertOk()->assertJsonPath('data.allowed_actions.review', false)->assertJsonPath('data.collection_summary', null);
        $this->getJson('/api/employee-events')->assertOk()->assertJsonPath('data.total', 1);
        $response = $this->getJson('/api/technician/earnings')->assertOk()->assertJsonPath('data.technicians', []);
        $assignments = $response->json('data.assignments');
        $this->assertCount(1, $assignments);
        $this->assertSame($this->event->id, $assignments[0]['event_id']);
        $this->getJson('/api/events/'.$this->foreign->id.'/technician-sheet')->assertForbidden();
        \Illuminate\Support\Facades\Storage::fake('local');
        $url = $this->getJson('/api/event/'.$this->event->id)->assertOk()->assertJsonPath('data.collection_summary', null)->json('data.pdf_url');
        $pdf = $this->get($url)->assertOk()->streamedContent();
        $text = (new \Smalot\PdfParser\Parser)->parseContent($pdf)->getText();
        $this->assertStringNotContainsString('Saldo por cobrar', $text);
        $this->event->forceFill(['responsible_technician_id' => $this->person->id])->save();
        $pdf = $this->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('Saldo por cobrar', (new \Smalot\PdfParser\Parser)->parseContent($pdf)->getText());
        $this->event->forceFill(['responsible_technician_id' => $this->reviewer->id])->save();
        $pdf = $this->get($url)->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Saldo por cobrar', (new \Smalot\PdfParser\Parser)->parseContent($pdf)->getText());
        $this->actingAs($this->reviewer, 'api')->get($url, ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_multi_event_departure_requires_permission_on_every_event_and_honors_denials(): void
    {
        $this->grant('events.preparation.view');
        $departure = InventoryData::insert('event_departures', ['folio' => 'F4-SCOPE', 'technician_id' => $this->reviewer->id, 'created_by' => $this->person->id]);
        foreach ([$this->event, $this->foreign] as $e) {
            DB::table('event_departure_events')->insert(['departure_id' => $departure, 'event_id' => $e->id, 'source_version' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->getJson('/api/event-departures/'.$departure)->assertForbidden();
        $this->getJson('/api/event-departures')->assertOk()->assertJsonPath('total', 0);
        $this->grant('events.preparation.view', null, $this->foreign->id);
        $this->getJson('/api/event-departures/'.$departure)->assertOk();
        DB::table('user_permission_denials')->insert(['user_id' => $this->person->id, 'permission' => 'events.preparation.view']);
        $this->assertFalse(app(EventAccess::class)->departure($this->person, 'events.preparation.view', $departure));
        $this->getJson('/api/event-departures/'.$departure)->assertForbidden();
    }
}
