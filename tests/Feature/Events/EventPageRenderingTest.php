<?php

namespace Tests\Feature\Events;

use App\Livewire\Panel\Events\EventForm;
use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class EventPageRenderingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => true]);
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']));
        Queue::fake();
    }

    public function test_create_page_renders_and_livewire_can_update_and_validate_the_form(): void
    {
        $this->get(route('events.create'))->assertOk()->assertSee('wire:snapshot', false);
        Livewire::test(EventForm::class)
            ->set('client_name', 'Cliente de prueba')
            ->call('save')
            ->assertHasErrors('phone');
        $this->assertDatabaseCount('events', 0);
    }

    public function test_event_details_render_status_and_inventory_for_future_today_and_past_dates(): void
    {
        foreach ([now()->addDays(2), now()->startOfDay(), now()->subDays(2)] as $date) {
            $event = Event::create(['date' => now()->toDateString(), 'client_name' => 'Cliente de prueba', 'phone' => '3120000000', 'event_address' => 'Ubicación de prueba', 'event_date' => $date]);
            $this->get(route('events.show', $event->id))->assertOk()
                ->assertSee('Cliente de prueba')->assertSee('Abastecimiento de inventario')
                ->assertDontSee('$statusBadgeClass')->assertDontSee('@php');
            $this->get(route('events.edit', $event->id))->assertOk()->assertSee('wire:snapshot', false);
        }
    }
}
