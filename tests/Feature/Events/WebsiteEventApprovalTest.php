<?php

namespace Tests\Feature\Events;

use App\Livewire\Panel\Events\EventForm;
use App\Models\Event;
use App\Models\EventType;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteEventRequest;
use App\Services\Website\PublicAvailability;
use App\Services\Website\WebsiteEventApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class WebsiteEventApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000011']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        Queue::fake();
    }

    private function source(): WebsiteEventRequest
    {
        $this->postJson('/eventos/solicitar', ['request_id' => (string) Str::uuid(), 'name' => 'Cliente desde landing', 'phone' => '3121112233', 'email' => 'cliente@example.test', 'requested_date' => now('America/Mexico_City')->addDays(2)->toDateString(), 'estimated_time' => '20:00', 'venue_name' => 'Salón solicitado', 'state' => 'Colima', 'municipality' => 'Colima', 'occasion' => 'Boda solicitada', 'consent' => true])->assertCreated();

        return WebsiteEventRequest::latest('id')->firstOrFail();
    }

    private function capture(?WebsiteEventRequest $source = null)
    {
        $type = new EventType;
        $type->forceFill(['name' => 'Boda', 'description' => 'Evento de prueba'])->save();
        $package = Package::create(['name' => 'Paquete real', 'description' => 'Servicio', 'price' => 5000, 'duration' => '10 min']);
        $form = Livewire::test(EventForm::class, ['websiteRequestId' => $source?->id]);
        if (! $source) {
            $form->set('client_name', 'Contratación del panel')->set('phone', '3125550000')->set('event_address', 'Salón confirmado')->set('event_date', now('America/Mexico_City')->addDays(2)->toDateString())->set('event_time', '20:00');
        }

        return $form->set('event_type_id', $type->id)->set('packageMode', 'registered')->set('package_id', [$package->id]);
    }

    public function test_panel_capture_is_confirmed_and_changes_automatic_availability(): void
    {
        $this->actingAs($this->admin);
        $this->capture()->call('save')->assertHasNoErrors();
        $event = Event::firstOrFail();
        $this->assertSame('confirmed', $event->status);
        $day = now('America/Mexico_City')->addDays(2)->startOfDay();
        $this->assertSame('yellow', app(PublicAvailability::class)->between($day, $day->copy()->endOfDay())[$day->toDateString()]['state']);
        $this->assertDatabaseHas('inventory_audits', ['action' => 'admin_event_confirm', 'entity_id' => $event->id]);
        for ($i = 0; $i < 4; $i++) {
            $event->replicate()->save();
        }
        $this->assertSame('red', app(PublicAvailability::class)->between($day, $day->copy()->endOfDay())[$day->toDateString()]['state']);
    }

    public function test_web_request_appears_in_events_and_is_only_converted_when_approved_and_saved(): void
    {
        $source = $this->source();
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $source->update(['status' => 'quotation_in_progress']);
        $this->actingAs($this->admin)->get(route('events.index'))->assertOk()->assertSee('Pendiente de aprobación')->assertSee('Cliente desde landing')->assertSee('Aprobar y crear evento')->assertSee('Rechazar');
        $this->get(route('events.create', ['website_request' => $source->id]))->assertOk()->assertSee('Cliente desde landing');
        $this->assertNull($source->fresh()->event_id);
        $form = $this->capture($source)->assertSet('client_name', 'Cliente desde landing')->assertSet('event_address', 'Salón solicitado');
        $form->call('save')->assertHasNoErrors();
        $source->refresh();
        $this->assertSame('confirmed', $source->status);
        $this->assertSame('confirmed', Event::findOrFail($source->event_id)->status);
        $this->assertDatabaseCount('events', 1);
        $this->assertSame(0, app(WebsiteEventApproval::class)->pending()->count());
        // An old form cannot create another event after approval.
        $form->call('save')->assertStatus(409);
        $this->assertDatabaseCount('events', 1);
    }

    public function test_failed_confirmation_rolls_back_both_event_and_request_approval(): void
    {
        $source = $this->source();
        $this->actingAs($this->admin);
        $settings = app(\App\Services\Website\WebsiteSettings::class);
        $settings->save($this->admin, ['revision' => 0, ...$settings->read()['configuration'], 'deposit_required_before_confirmation' => true]);
        $this->capture($source)->call('save')->assertHasErrors('event_confirmation');
        $this->assertDatabaseCount('events', 0);
        $this->assertNull($source->fresh()->event_id);
        $this->assertSame('received', $source->fresh()->status);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_rejection_is_authorized_versioned_and_creates_no_event(): void
    {
        $source = $this->source();
        $role = Role::create(['name' => 'sin_eventos', 'active' => true, 'permissions_configured' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3121113344']);
        $this->actingAs($user)->post(route('events.requests.reject', $source->id), ['revision' => 1])->assertForbidden();
        $this->actingAs($this->admin)->post(route('events.requests.reject', $source->id), ['revision' => 2])->assertStatus(409);
        $this->post(route('events.requests.reject', $source->id), ['revision' => 1])->assertRedirect(route('events.index'));
        $this->assertSame('rejected', $source->fresh()->status);
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->get(route('events.create', ['website_request' => $source->id]))->assertNotFound();
        $this->assertDatabaseHas('website_request_history', ['request_id' => $source->id, 'action' => 'reviewed']);
    }

    public function test_legacy_confirmation_excludes_web_requests_and_is_atomic(): void
    {
        $this->actingAs($this->admin);
        $first = Event::create(['date' => now()->toDateString(), 'client_name' => 'Anterior del panel', 'phone' => '3120000000', 'event_address' => 'Salón', 'event_date' => now()->addDay()]);
        $second = $first->replicate();
        $second->save();
        $source = $this->source();
        $source->update(['event_id' => $second->id]);
        $this->post(route('events.confirm-legacy'), ['event_ids' => [$first->id, $second->id]])->assertStatus(422);
        $this->assertSame('pending', $first->fresh()->status);
        $this->assertSame('pending', $second->fresh()->status);
        $this->post(route('events.confirm-legacy'), ['event_ids' => [$first->id]])->assertRedirect();
        $this->assertSame('confirmed', $first->fresh()->status);
        $this->assertDatabaseHas('inventory_audits', ['actor_id' => $this->admin->id, 'action' => 'admin_event_confirm', 'entity_id' => $first->id]);
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
