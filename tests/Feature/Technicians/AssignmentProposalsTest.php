<?php

namespace Tests\Feature\Technicians;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Technicians\AssignmentProposals;
use App\Services\Technicians\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssignmentProposalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_are_snapshotted_as_nullable_proposals_without_confirming_or_repricing_history(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-22 18:00:00', 'UTC'));
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $admin = User::factory()->create(['phone' => '3120012345', 'role_id' => Role::where('name', 'admin')->value('id')]);
        $employee = InventoryData::insert('employees', ['name' => 'Técnico prueba', 'email' => 'proposal@example.test', 'phone' => '3120001234', 'salary' => '0']);
        $rates = app(ReconciliationService::class);
        $rates->rate($admin, $employee, ['base' => '1200', 'allowance' => '300', 'version' => 0]);
        $event = Event::create(['date' => '2026-12-22', 'event_date' => '2027-01-01 20:00:00', 'client_name' => 'Evento de prueba', 'phone' => '3120000000', 'event_address' => 'Colima']);
        $event->employees()->attach($employee);
        app(AssignmentProposals::class)->snapshotNew($event->id, [$employee]);
        $this->assertDatabaseHas('employee_event', ['event_id' => $event->id, 'employee_id' => $employee, 'salary' => '1200.00', 'allowance_cents' => 30000]);
        $this->assertDatabaseCount('technician_compensations', 0);
        $rates->rate($admin, $employee, ['base' => '1500', 'allowance' => '500', 'version' => 1]);
        $this->assertDatabaseHas('employee_event', ['event_id' => $event->id, 'employee_id' => $employee, 'salary' => '1200.00', 'allowance_cents' => 30000]);
        DB::table('employee_event')->where('event_id', $event->id)->update(['salary' => '0', 'allowance_cents' => 0]);
        app(AssignmentProposals::class)->snapshotNew($event->id, [$employee]);
        $this->assertDatabaseHas('employee_event', ['event_id' => $event->id, 'employee_id' => $employee, 'salary' => '0', 'allowance_cents' => 0]);
        $past = Event::create(['date' => '2026-12-22', 'event_date' => '2025-01-01 20:00:00', 'client_name' => 'Histórico sin acuerdo', 'phone' => '3120000000', 'event_address' => 'Colima']);
        $past->employees()->attach($employee);
        app(AssignmentProposals::class)->snapshotNew($past->id, [$employee]);
        $this->assertDatabaseHas('employee_event', ['event_id' => $past->id, 'employee_id' => $employee, 'salary' => null, 'allowance_cents' => null]);
        $past->employees()->updateExistingPivot($employee, ['salary' => '0', 'allowance_cents' => 0]);
        app(AssignmentProposals::class)->snapshotNew($past->id, [$employee]);
        $this->assertDatabaseHas('employee_event', ['event_id' => $past->id, 'employee_id' => $employee, 'salary' => '0', 'allowance_cents' => 0]);
        $rates->rate($admin, $employee, ['base' => '', 'allowance' => '', 'version' => 2]);
        $this->assertSame(['salary' => null, 'allowance_cents' => null], app(AssignmentProposals::class)->defaults($employee));
    }
}
