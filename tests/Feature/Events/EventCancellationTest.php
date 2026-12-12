<?php

namespace Tests\Feature\Events;

use App\Helper\Reminder;
use App\Jobs\SendReminder;
use App\Livewire\Panel\Events\EventCalendar;
use App\Models\Event;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\EventPickingService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\InventorySupplyService;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class EventCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Product $product;
    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfWeek()->addDay()->setTime(12, 0));
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']);
        $this->actingAs($this->admin);
        Queue::fake();
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
        $this->product = Product::findOrFail(app(ProductCatalogService::class)->save(['name' => 'Producto de prueba', 'product_role_id' => 1, 'unit' => 'pz', 'requires_document_review' => false], $this->admin->id)['id']);
        $this->warehouse = InventoryData::insert('inventory_locations', ['name' => 'Almacén', 'code' => 'CANCEL', 'type' => 'warehouse']);
        app(InventoryMovementService::class)->record($this->product->id, 5, null, $this->warehouse, 'adjustment_in', $this->admin->id, 'Existencias verificadas');
    }

    private function event(int $days = 2): Event
    {
        $event = Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDays($days), 'client_name' => 'Cliente de prueba', 'phone' => '3120000000', 'event_address' => 'Salón', 'advance' => 100]);
        $event->products()->attach($this->product->id, ['quantity' => 5, 'price' => 10]);
        app(InventorySupplyService::class)->synchronize($event, $this->admin->id, $this->warehouse);
        return $event;
    }

    public function test_cancel_preserves_contract_releases_reservations_and_records_reason(): void
    {
        $event = $this->event();
        $event->update(['client_name' => 'Cliente cancelado de prueba']);
        $next = $this->event(3);
        $movements = DB::table('inventory_movements')->count();
        $this->get(route('events.show', $event))->assertOk()->assertSee('Confirmar cancelación');
        $this->post(route('events.cancel', $event), ['reason' => 'El cliente canceló'])->assertRedirect(route('events.show', $event))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $event->fresh()->status);
        $this->assertEquals(100, $event->fresh()->advance);
        $this->assertCount(1, $event->products()->get());
        $this->assertDatabaseHas('inventory_reservations', ['event_id' => $event->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('event_requirements', ['event_id' => $event->id, 'status' => 'cancelled', 'quantity_allocated' => 0]);
        $this->assertEquals(5, app(InventorySupplyService::class)->event($next->id)['reserved']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->warehouse, 'quantity' => 5]);
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $audit = DB::table('inventory_audits')->where('action', 'admin_event_cancel')->where('entity_id', $event->id)->first();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame('El cliente canceló', json_decode($audit->new_values, true)['reason']);
        $this->get(route('events.show', $event))->assertOk()->assertSee('Evento cancelado')->assertDontSee('Confirmar cancelación')->assertDontSee('Enviar recordatorio');
        $this->get(route('events.index'))->assertOk()->assertDontSee('Cliente cancelado de prueba')->assertViewHas('events', fn ($rows) => !$rows->contains('id', $event->id))->assertDontSee('Eliminar evento');
        $this->get(route('dashboard'))->assertOk()->assertViewHas('upcomingEvents', fn ($rows) => !collect($rows)->contains('client', 'Cliente cancelado de prueba'));
        Livewire::test(EventCalendar::class)->assertSet('events', fn ($events) => !collect($events)->contains('url', route('events.show', $event)));
    }

    public function test_reason_is_required_on_both_web_routes_and_retry_does_not_duplicate_audit(): void
    {
        $event = $this->event();
        $this->post(route('events.cancel', $event), ['reason' => ' '])->assertSessionHasErrors('reason');
        $this->delete(route('events.destroy', $event))->assertSessionHasErrors('reason');
        $this->assertSame('pending', $event->fresh()->status);
        $this->delete(route('events.destroy', $event), ['reason' => 'Registro de prueba'])->assertSessionHasNoErrors();
        $this->post(route('events.cancel', $event), ['reason' => 'Registro de prueba'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $event->fresh()->status);
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'admin_event_cancel')->where('entity_id', $event->id)->count());
    }

    public function test_user_without_permission_cannot_cancel(): void
    {
        $event = $this->event();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'events.manage']);
        $this->post(route('events.cancel', $event), ['reason' => 'Sin autorización'])->assertForbidden();
        $this->delete(route('events.destroy', $event), ['reason' => 'Sin autorización'])->assertForbidden();
        $this->assertSame('pending', $event->fresh()->status);
    }

    public function test_cancel_respects_warehouse_scope(): void
    {
        $event = $this->event();
        $role = Role::firstOrCreate(['name' => 'warehouse_manager']);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000002']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'operations_manager'])->id);
        $this->actingAs($user)->post(route('events.cancel', $event), ['reason' => 'Otro almacén'])->assertNotFound();
        $this->assertSame('pending', $event->fresh()->status);
    }

    public function test_closed_event_cannot_be_cancelled(): void
    {
        $event = $this->event();
        $event->forceFill(['status' => 'closed'])->save();
        $this->from(route('events.show', $event))->post(route('events.cancel', $event), ['reason' => 'Cambio tardío'])->assertRedirect(route('events.show', $event))->assertSessionHasErrors('inventory');
        $this->assertSame('closed', $event->fresh()->status);
    }

    public function test_cancel_invalidates_completed_picking_without_creating_movements(): void
    {
        $event = $this->event();
        app(\App\Services\Inventory\EventPreparationService::class)->transition($event->id, false, $this->admin->id);
        $service = app(EventPickingService::class);
        $picking = $service->create($event->id, $this->warehouse, $this->admin->id);
        foreach ($picking['items'] as $item) {
            $service->confirm($event->id, $picking['picking']['id'], $item->id, (float) $item->quantity_required, $this->admin->id);
        }
        $service->complete($event->id, $picking['picking']['id'], $this->admin->id);
        $count = DB::table('inventory_movements')->count();
        $this->post(route('events.cancel', $event), ['reason' => 'Cliente canceló antes de entrega'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('event_pickings', ['id' => $picking['picking']['id'], 'status' => 'cancelled']);
        $this->assertSame($count, DB::table('inventory_movements')->count());
    }

    public function test_cancelled_event_does_not_send_queued_or_new_reminders(): void
    {
        $event = $this->event();
        $job = new SendReminder('whatsapp', $event);
        $this->post(route('events.cancel', $event), ['reason' => 'Cliente canceló'])->assertSessionHasNoErrors();
        Reminder::send($event, 'whatsapp', 0);
        Queue::assertNotPushed(SendReminder::class);
        $job->handle();
        $this->assertSame('cancelled', $event->fresh()->status);
    }
}
