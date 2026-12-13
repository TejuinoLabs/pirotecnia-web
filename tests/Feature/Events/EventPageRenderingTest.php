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

    public function test_event_detail_renders_the_technician_financial_summary_and_payment_link(): void
    {
        $event = Event::create(['date' => now()->toDateString(), 'client_name' => 'Evento con técnico', 'phone' => '3120000000', 'event_address' => 'Ubicación de prueba', 'event_date' => now()->addDay()]);
        $employee = \App\Services\Inventory\InventoryData::insert('employees', ['name' => 'Técnico del evento', 'email' => 'tech@example.test', 'phone' => '3120000002', 'salary' => '500']);
        $event->employees()->attach($employee, ['salary' => '750.25']);
        $this->get(route('events.show', $event->id))->assertOk()
            ->assertSee('Compensación del personal')
            ->assertSee('Técnico del evento')
            ->assertSee('$750.25 MXN')
            ->assertSee(route('technicians.index', ['event_id' => $event->id]), false)
            ->assertDontSee('@php');
    }

    public function test_event_detail_does_not_load_financial_data_without_the_independent_permission(): void
    {
        $event = Event::create(['date' => now()->toDateString(), 'client_name' => 'Evento sin permiso financiero', 'phone' => '3120000000', 'event_address' => 'Ubicación de prueba', 'event_date' => now()->addDay()]);
        \Illuminate\Support\Facades\DB::table('user_permission_denials')->insert(['user_id' => auth()->id(), 'permission' => 'technicians.view']);
        $ledger = \Mockery::mock(\App\Services\Technicians\EarningsService::class);
        $ledger->shouldNotReceive('report');
        $this->app->instance(\App\Services\Technicians\EarningsService::class, $ledger);
        $this->get(route('events.show', $event->id))->assertOk()
            ->assertSee('Evento sin permiso financiero')
            ->assertDontSee('Compensación del personal');
    }
}
