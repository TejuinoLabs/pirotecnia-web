<?php

namespace Tests\Feature\Inventory;

use App\Models\Event;
use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventTechnicianSheetTest extends TestCase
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
        DB::table('roles')->insert([['id' => 1, 'name' => 'warehouse_manager'], ['id' => 2, 'name' => 'technician'], ['id' => 3, 'name' => 'admin']]);
        $this->warehouse = User::factory()->create(['role_id' => 1, 'phone' => '3121111000']);
        $this->tech = User::factory()->create(['role_id' => 2, 'phone' => '3121111001']);
        $this->other = User::factory()->create(['role_id' => 2, 'phone' => '3121111002']);
        DB::table('product_roles')->insert(['id' => 7, 'name' => 'Equipo']);
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Almacén sintético', 'code' => 'SHEET-WH', 'type' => 'warehouse']);
        DB::table('authorization_scopes')->insert(['user_id' => $this->warehouse->id, 'kind' => 'warehouse', 'resource_id' => $this->location]);
        $catalogAdmin = User::factory()->create(['role_id' => 3, 'phone' => '3121111004']);
        $p = app(ProductCatalogService::class)->save(['name' => 'Radio de prueba', 'unit' => 'pza', 'product_role_id' => 7, 'is_returnable' => true, 'tracks_inventory' => true, 'is_event_usable' => true, 'requires_document_review' => false], $catalogAdmin->id);
        $this->product = Product::findOrFail($p['id']);
        app(InventoryMovementService::class)->record($this->product->id, 20, null, $this->location, 'adjustment_in', $this->warehouse->id, 'Saldo sintético');
        $this->actingAs($this->warehouse, 'api');
    }

    private function event(): Event
    {
        $e = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'phone' => '3121111003', 'client_name' => 'Cliente ficticio hoja digital', 'event_address' => 'Sitio de pruebas', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $this->location, 'responsible_technician_id' => $this->tech->id, 'price' => '5300.00', 'advance' => '1500.00']);
        $level = InventoryData::insert('experience_levels', ['name' => 'Prueba', 'description' => 'Prueba']);
        $employee = InventoryData::insert('employees', ['name' => $this->tech->name, 'email' => $this->tech->email, 'phone' => $this->tech->phone, 'salary' => 100, 'experience_level_id' => $level, 'user_id' => $this->tech->id]);
        DB::table('employee_event')->insert(['event_id' => $e->id, 'employee_id' => $employee, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([3, 1] as $q) {
            InventoryData::insert('event_requirements', ['event_id' => $e->id, 'requirement_type' => 'specific_product', 'product_id' => $this->product->id, 'quantity_required' => $q, 'snapshot' => ['product_name' => 'Radio de prueba']]);
        }

        return $e;
    }

    private function physical(Event $e): array
    {
        return $this->actingAs($this->warehouse, 'api')->getJson('/api/events/'.$e->id.'/preparation?physical_only=1')->assertOk()->json();
    }

    private function prepare(Event $e): array
    {
        foreach ($this->physical($e)['requirements'] as $r) {
            $this->postJson('/api/events/'.$e->id.'/preparation/items/'.$r['id'].'/capture', ['request_id' => (string) Str::uuid(), 'status' => 'ready', 'quantity' => (string) $r['quantity'], 'notes' => 'Observación almacén: preparados', 'expected_fingerprint' => $r['expected_fingerprint']])->assertOk();
        }
        $s = $this->physical($e);

        return $this->postJson('/api/events/'.$e->id.'/preparation/operations/finalize', ['request_id' => (string) Str::uuid(), 'expected_version' => $s['operations']['version']])->assertOk()->json('data');
    }

    private function departure(Event $e): array
    {
        return $this->actingAs($this->warehouse, 'api')->postJson('/api/event-departures', ['request_id' => (string) Str::uuid(), 'technician_id' => $this->tech->id, 'event_ids' => [$e->id], 'expected_versions' => [$e->id => $e->fresh()->preparation_version]])->assertOk()->json('data');
    }

    private function action(array $s, string $action, array $data, ?User $actor = null): array
    {
        return $this->actingAs($actor ?? $this->warehouse, 'api')->postJson('/api/event-departures/'.$s['departure']['id'].'/'.$action, ['request_id' => (string) Str::uuid(), 'expected_version' => $s['departure']['version']] + $data)->assertOk()->json('data');
    }

    private function deliver(Event $e): array
    {
        $this->prepare($e);
        $s = $this->departure($e);

        return $this->action($s, 'deliver', ['items' => array_map(fn ($r) => ['line_id' => $r['id'], 'quantity' => $r['quantity_prepared'], 'notes' => 'Entregados por almacén'], $s['lines'])]);
    }

    private function sheet(Event $e, ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->warehouse, 'api')->getJson('/api/events/'.$e->id.'/technician-sheet')->assertOk();
    }

    private function review(array $s, string $first = '3.000'): array
    {
        $h = $s['handoffs'][0];

        return $this->action($s, 'receive', ['handoff_id' => $h['id'], 'items' => array_map(fn ($i, $index) => ['item_id' => $i['id'], 'quantity' => $index === 0 ? $first : '1.000', 'condition' => 'good', 'notes' => $index === 0 && $first === '2.000' ? 'Solo llegaron dos radios' : 'Revisado por técnico'], $h['items'], array_keys($h['items']))], $this->tech);
    }

    public function test_scoped_warehouse_and_technician_share_independent_captures_and_documents(): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        foreach ([[$this->warehouse, 'warehouse_manager'], [$this->tech, 'technician']] as [$user,$role]) {
            DB::table('users')->where('id', $user->id)->update(['authorization_version' => 2]);
            DB::table('authorization_role_assignments')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('name', $role)->value('id'), 'scope_type' => 'warehouse', 'scope_id' => $this->location, 'granted_by' => $this->warehouse->id, 'reason' => 'Aceptación ficticia F4', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('c', 64)]);
        }
        $this->test_two_independent_reviews_correction_keeps_the_other_confirmation_and_pdf_history();
    }

    public function test_a_multi_role_technician_can_prepare_own_event_but_cannot_also_confirm_receipt(): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('users')->where('id', $this->tech->id)->update(['authorization_version' => 2]);
        foreach (['warehouse_manager', 'technician'] as $role) {
            DB::table('authorization_role_assignments')->insert(['user_id' => $this->tech->id, 'role_id' => DB::table('roles')->where('name', $role)->value('id'), 'scope_type' => 'warehouse', 'scope_id' => $this->location, 'granted_by' => $this->warehouse->id, 'reason' => 'Prueba ficticia de una persona con dos funciones', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('d', 64)]);
        }
        $event = $this->event();
        $path = '/api/events/'.$event->id;
        $state = $this->actingAs($this->tech, 'api')->getJson($path.'/preparation?physical_only=1')->assertOk()->json();
        foreach ($state['requirements'] as $row) {
            $this->postJson($path.'/preparation/items/'.$row['id'].'/capture', ['request_id' => (string) Str::uuid(), 'status' => 'ready', 'quantity' => (string) $row['quantity'], 'expected_fingerprint' => $row['expected_fingerprint']])->assertOk();
        }
        $state = $this->getJson($path.'/preparation?physical_only=1')->assertOk()->json();
        $this->postJson($path.'/preparation/operations/finalize', ['request_id' => (string) Str::uuid(), 'expected_version' => $state['operations']['version']])->assertOk();
        $this->assertDatabaseHas('event_preparations', ['event_id' => $event->id, 'sealed_by' => $this->tech->id]);
        $departure = $this->departure($event);
        $departure = $this->action($departure, 'deliver', ['items' => array_map(fn ($line) => ['line_id' => $line['id'], 'quantity' => $line['quantity_prepared']], $departure['lines'])]);
        $handoff = $departure['handoffs'][0];
        $this->actingAs($this->tech, 'api')->postJson('/api/event-departures/'.$departure['departure']['id'].'/receive', ['request_id' => (string) Str::uuid(), 'expected_version' => $departure['departure']['version'], 'handoff_id' => $handoff['id'], 'items' => array_map(fn ($line) => ['item_id' => $line['id'], 'quantity' => $line['quantity_delivered'], 'condition' => 'good'], $handoff['items'])])->assertForbidden();
        $this->assertDatabaseMissing('event_departure_handoffs', ['id' => $handoff['id'], 'received_by' => $this->tech->id]);
    }

    public function test_two_independent_reviews_correction_keeps_the_other_confirmation_and_pdf_history(): void
    {
        $e = $this->event();
        $s = $this->deliver($e);
        $before = DB::table('inventory_movements')->count();
        $this->sheet($e, $this->tech)->assertJsonPath('data.sheet.status', 'pending_review')->assertJsonPath('data.handoffs.0.items.0.quantity_received', null);
        $s = $this->review($s, '2.000');
        $this->sheet($e)->assertJsonPath('data.sheet.status', 'differences')->assertJsonPath('data.sheet.technician_progress.differences', 1)->assertJsonPath('data.handoffs.0.items.0.warehouse_notes', 'Entregados por almacén')->assertJsonPath('data.handoffs.0.items.0.technician_notes', 'Solo llegaron dos radios');
        $h = $s['handoffs'][0];
        $untouched = DB::table('event_departure_handoff_items')->find($h['items'][1]['id']);
        $s = $this->action($s, 'correct_delivery', ['handoff_id' => $h['id'], 'notes' => 'Revisado físicamente: son tres', 'items' => [['item_id' => $h['items'][0]['id'], 'quantity' => '3.000']]]);
        $this->assertEquals($untouched, DB::table('event_departure_handoff_items')->find($untouched->id));
        $this->sheet($e, $this->tech)->assertJsonPath('data.sheet.status', 'requires_review')->assertJsonPath('data.handoffs.0.items.0.quantity_received', null);
        $s = $this->action($s, 'receive', ['handoff_id' => $h['id'], 'items' => [['item_id' => $h['items'][0]['id'], 'quantity' => '3.000', 'condition' => 'good', 'notes' => 'Ahora verifiqué tres']]], $this->tech);
        $this->sheet($e)->assertJsonPath('data.sheet.status', 'validated')->assertJsonPath('data.sheet.technician_progress.reviewed', 2);
        $this->getJson('/api/events/'.$e->id.'/technician-sheet/history')->assertOk()->assertJsonFragment(['action' => 'sheet_line_corrected']);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->assertDatabaseCount('event_custody_movements', 0);
        $preview = $this->getJson('/api/event-operation-documents/preview?kind=technician&resource_id='.$e->id)->assertOk()->json('data');
        $document = $this->postJson('/api/event-operation-documents', ['request_id' => (string) Str::uuid(), 'kind' => 'technician', 'resource_id' => $e->id, 'expected_version' => $preview['version']])->assertOk()->json('data');
        $bytes = $this->get($document['url'])->assertOk()->getContent();
        $text = preg_replace('/\s+/u', ' ', (new \Smalot\PdfParser\Parser)->parseContent($bytes)->getText());
        foreach (['Hoja digital', 'Validada', 'Ahora verifiqué tres', 'Revisado físicamente'] as $value) {
            $this->assertStringContainsString($value, $text);
        }file_put_contents('/private/tmp/psr-digital-sheet-validated.pdf', $bytes);
    }

    public function test_preparation_change_invalidates_only_affected_line_and_preserves_prior_declaration(): void
    {
        $e = $this->event();
        $s = $this->review($this->deliver($e));
        $h = $s['handoffs'][0];
        $keep = DB::table('event_departure_handoff_items')->find($h['items'][1]['id']);
        $row = $this->physical($e)['requirements'][0];
        $this->postJson('/api/events/'.$e->id.'/preparation/items/'.$row['id'].'/capture', ['request_id' => (string) Str::uuid(), 'status' => 'ready', 'quantity' => '3.000', 'expected_fingerprint' => $row['expected_fingerprint'], 'notes' => 'Cambio autorizado de observación'])->assertOk();
        $this->assertEquals($keep, DB::table('event_departure_handoff_items')->find($keep->id));
        $this->sheet($e, $this->tech)->assertJsonPath('data.sheet.status', 'requires_review')->assertJsonPath('data.handoffs.0.items.0.quantity_received', null);
        $audit = DB::table('inventory_audits')->where('action', 'sheet_review_invalidated')->first();
        $this->assertSame(3000, \App\Services\Mobile\MobileContract::milli(InventoryData::json($audit->old_values)['quantity_received']));
    }

    public function test_a_source_contract_change_requires_review_without_discarding_other_confirmations(): void
    {
        $e = $this->event();
        $s = $this->review($this->deliver($e));
        $h = $s['handoffs'][0];
        $line = $s['lines'][0];
        DB::table('event_requirements')->where('id', $line['requirement_id'])->update(['quantity_required' => 4]);
        $this->sheet($e, $this->tech)->assertJsonPath('data.sheet.status', 'requires_review')->assertJsonPath('data.sheet.technician_progress.reviewed', 1)->assertJsonPath('data.handoffs.0.items.0.review_current', false)->assertJsonPath('data.handoffs.0.items.1.review_current', true);
        $this->assertNotNull(DB::table('event_departure_handoff_items')->where('id', $h['items'][0]['id'])->value('quantity_received'));
    }

    public function test_another_technician_and_warehouse_cannot_sign_or_modify_the_other_review(): void
    {
        $e = $this->event();
        $s = $this->deliver($e);
        $h = $s['handoffs'][0];
        $this->actingAs($this->other, 'api')->getJson('/api/events/'.$e->id.'/technician-sheet')->assertForbidden();
        foreach ([$this->other, $this->warehouse] as $actor) {
            $this->actingAs($actor, 'api')->postJson('/api/event-departures/'.$s['departure']['id'].'/receive', ['request_id' => (string) Str::uuid(), 'expected_version' => $s['departure']['version'], 'handoff_id' => $h['id'], 'items' => [['item_id' => $h['items'][0]['id'], 'quantity' => '3.000']]])->assertForbidden();
        }
        $r = $this->physical($e)['requirements'][0];
        $this->actingAs($this->tech, 'api')->postJson('/api/events/'.$e->id.'/preparation/items/'.$r['id'].'/capture', ['request_id' => (string) Str::uuid(), 'status' => 'pending', 'expected_fingerprint' => $r['expected_fingerprint']])->assertForbidden();
    }

    public function test_fingerprint_conflict_and_duplicate_uuid_are_safe_and_granular_denials_apply(): void
    {
        $e = $this->event();
        $r = $this->physical($e)['requirements'][0];
        $url = '/api/events/'.$e->id.'/preparation/items/'.$r['id'].'/capture';
        $payload = ['request_id' => (string) Str::uuid(), 'status' => 'ready', 'quantity' => '2.000', 'expected_fingerprint' => $r['expected_fingerprint']];
        $this->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk();
        $this->assertSame(1, DB::table('event_physical_preparation_items')->value('revision'));
        $this->postJson($url, array_replace($payload, ['request_id' => (string) Str::uuid(), 'quantity' => '1.000']))->assertConflict();
        DB::table('user_permission_denials')->insert(['user_id' => $this->warehouse->id, 'permission' => 'events.preparation.edit']);
        $this->postJson($url, $payload)->assertForbidden();
        $permissions = app(\App\Services\Authorization\AuthorizationService::class)->effective($this->warehouse);
        $this->assertContains('events.preparation.view', $permissions);
        $this->assertNotContains('events.preparation.edit', $permissions);
    }

    public function test_evidence_is_private_and_does_not_change_stock_or_quantities(): void
    {
        Storage::fake('local');
        $e = $this->event();
        $s = $this->deliver($e);
        $sheet = $this->sheet($e)->json('data');
        $r = $sheet['requirements'][0];
        $before = DB::table('inventory_movements')->count();
        $url = '/api/events/'.$e->id.'/technician-sheet/preparation/'.$r['record_id'].'/attachments';
        $data = ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'file' => \Illuminate\Http\UploadedFile::fake()->image('prueba.jpg')];
        $file = $this->post($url, $data, ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertNotSame($sheet['sheet']['version'], $this->sheet($e)->json('data.sheet.version'));
        $this->get($url.'/'.$file['id'])->assertOk();
        $this->actingAs($this->other, 'api')->get($url.'/'.$file['id'])->assertForbidden();
        $this->assertSame($before, DB::table('inventory_movements')->count());
    }

    public function test_login_contract_preserves_warehouse_and_technician_identity_and_permissions(): void
    {
        $this->mock(\Laravel\Passport\PersonalAccessTokenFactory::class, function ($mock) {
            $mock->shouldReceive('make')->twice()->andReturn(new \Laravel\Passport\PersonalAccessTokenResult(['access_token' => 'synthetic-role-token']));
        });
        auth()->shouldUse('web');
        foreach ([$this->warehouse, $this->tech] as $user) {
            $user->forceFill(['password' => 'local-only-passphrase'])->save();
            $response = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'local-only-passphrase'])->assertOk()->assertJsonPath('data.user.id', $user->id);
            $grants = $response->json('data.user.authorization.permissions');
            $this->assertContains($user->id === $this->warehouse->id ? 'events.preparation.finalize' : 'events.sheet.review', $grants);
        }
    }

    public function test_existing_assigned_team_is_available_without_implicitly_assigning_a_responsible_technician(): void
    {
        $event = $this->event();
        DB::table('events')->where('id', $event->id)->update(['responsible_technician_id' => null]);
        $state = $this->physical($event);
        $this->assertNull($state['operations']['responsible_id']);
        $this->assertSame($this->tech->id, $state['operations']['assigned_technicians'][0]['id']);
        $this->assertDatabaseHas('events', ['id' => $event->id, 'responsible_technician_id' => null]);
        DB::table('events')->where('id', $event->id)->update(['responsible_technician_id' => $this->tech->id]);
        $state = $this->physical($event);
        $this->assertSame($this->tech->name, $state['operations']['responsible_name']);
    }

    public function test_granular_view_without_the_legacy_master_grant_is_read_only(): void
    {
        $e = $this->event();
        DB::table('roles')->where('id', 1)->update(['permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => 1, 'permission' => 'events.preparation.view']);
        $this->getJson('/api/event-preparations?period=tomorrow')->assertOk();
        $this->getJson('/api/events/'.$e->id.'/preparation?physical_only=1')->assertOk()->assertJsonPath('operations.allowed_actions.capture', false);
        $this->sheet($e)->assertJsonPath('data.allowed_actions.prepare', false);
        $this->postJson('/api/events/'.$e->id.'/preparation/items/1/capture', ['request_id' => (string) Str::uuid(), 'status' => 'pending', 'expected_fingerprint' => str_repeat('a', 64)])->assertForbidden();
    }

    public function test_backlog_and_web_digital_page_are_available_to_the_warehouse_role(): void
    {
        $e = $this->event();
        $e->update(['event_date' => now()->subDays(60)]);
        $this->getJson('/api/event-preparations?period=backlog')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('summary.differences', 0);
        $this->actingAs($this->warehouse, 'web')->get('/events/'.$e->id.'/technician-sheet')->assertOk()->assertSee('data-section="sheet"', false);
    }
}
