<?php

namespace Tests\Feature\Events;

use App\Livewire\Panel\Events\EventForm;
use App\Models\Employee;
use App\Models\Event;
use App\Models\Package;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class EventEmployeeSalaryTest extends TestCase
{
    use RefreshDatabase;

    private int $typeId;

    private Package $package;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $role = \App\Models\Role::firstOrCreate(['name' => 'admin']);
        $this->actingAs(\App\Models\User::factory()->create(['role_id' => $role->id, 'phone' => '3120000011']));

        Queue::fake();
        $this->typeId = DB::table('event_types')->insertGetId(['name' => 'Especial', 'description' => 'Evento especial']);
        $this->package = Package::create(['name' => 'Show', 'description' => 'Show especial', 'price' => 1000]);
        $this->employee = new Employee;
        $this->employee->forceFill(['name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '3121234567', 'salary' => '500'])->save();
    }

    public function test_salary_override_is_saved_for_only_one_event_and_can_be_edited_or_cleared(): void
    {
        $this->newEventForm()
            ->set('employeeSalaries.'.$this->employee->id, '850.50')
            ->call('save')
            ->assertHasNoErrors();
        $event = Event::firstOrFail();
        $this->assertSame(850.5, (float) $event->employees->first()->pivot->salary);
        $this->assertSame('500', $this->employee->fresh()->salary);

        $this->newEventForm()->call('save')->assertHasNoErrors();
        $otherEvent = Event::latest('id')->firstOrFail();
        $this->assertNull($otherEvent->employees->first()->pivot->salary);

        Livewire::test(EventForm::class, ['event' => $event->fresh()])
            ->assertSet('employeeSalaries.'.$this->employee->id, '850.50')
            ->assertSee('Sueldo para este evento')
            ->set('employeeSalaries.'.$this->employee->id, '975')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(975.0, (float) $event->fresh()->employees->first()->pivot->salary);

        Livewire::test(EventForm::class, ['event' => $event->fresh()])
            ->set('employeeSalaries.'.$this->employee->id, '')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertNull($event->fresh()->employees->first()->pivot->salary);
        $this->assertSame('500', $this->employee->fresh()->salary);
    }

    public function test_invalid_salary_is_rejected_before_saving(): void
    {
        foreach (['-1', 'abc', '12.345', '10000000000'] as $salary) {
            $this->newEventForm()
                ->set('employeeSalaries.'.$this->employee->id, $salary)
                ->call('save')
                ->assertHasErrors('employeeSalaries.'.$this->employee->id);
        }
        $this->assertDatabaseCount('events', 0);
    }

    public function test_salary_stays_with_the_employee_when_assignment_rows_change(): void
    {
        $other = new Employee;
        $other->forceFill(['name' => 'Luis', 'email' => 'luis@example.com', 'phone' => '3127654321', 'salary' => '600'])->save();

        $this->newEventForm()
            ->set('employeeSalaries.'.$this->employee->id, '850')
            ->set('employee_id', [$other->id])
            ->call('save')
            ->assertHasNoErrors();

        $assigned = Event::firstOrFail()->employees->sole();
        $this->assertSame($other->id, $assigned->id);
        $this->assertNull($assigned->pivot->salary);
    }

    public function test_zero_is_a_valid_override(): void
    {
        $this->newEventForm()
            ->set('employeeSalaries.'.$this->employee->id, '0')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(0.0, (float) Event::firstOrFail()->employees->sole()->pivot->salary);
    }

    public function test_configured_default_is_suggested_and_event_override_is_snapshotted(): void
    {
        app(\App\Services\Technicians\ReconciliationService::class)->rate(auth()->user(), $this->employee->id, ['base' => '650.25', 'allowance' => '125.50', 'version' => 0]);
        $this->newEventForm()->assertSet('employeeAllowances.'.$this->employee->id, '125.50')->assertSet('employeeSalaries.'.$this->employee->id, '650.25')->set('employeeSalaries.'.$this->employee->id, '700.50')->call('save')->assertHasNoErrors();
        $this->assertDatabaseCount('technician_compensations', 0);
        $this->assertDatabaseHas('employee_event', ['employee_id' => $this->employee->id, 'salary' => '700.50', 'allowance_cents' => 12550]);
        app(\App\Services\Technicians\ReconciliationService::class)->rate(auth()->user(), $this->employee->id, ['base' => '800', 'version' => 1]);
        $this->assertDatabaseCount('technician_compensations', 0);
        $this->assertDatabaseHas('employee_event', ['employee_id' => $this->employee->id, 'salary' => '700.50', 'allowance_cents' => 12550]);
    }

    public function test_scoped_operator_cannot_forge_allowance_but_can_snapshot_unchanged_default(): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $actor = auth()->user();
        app(\App\Services\Technicians\ReconciliationService::class)->rate($actor, $this->employee->id, ['base' => '100', 'allowance' => '25', 'version' => 0]);
        $permissions = app(\App\Services\Authorization\AuthorizationService::class)->effective($actor);
        $role = \App\Models\Role::create(['name' => 'scoped_no_allowance', 'active' => true, 'permissions_configured' => true]);
        foreach (array_diff($permissions, ['finance.allowance.record']) as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }
        $actor->forceFill(['authorization_version' => 2])->save();
        DB::table('authorization_role_assignments')->insert(['user_id' => $actor->id, 'role_id' => $role->id, 'scope_type' => 'global', 'granted_by' => $actor->id, 'reason' => 'Prueba aislada', 'request_id' => (string) \Illuminate\Support\Str::uuid(), 'payload_hash' => str_repeat('a', 64)]);
        $this->newEventForm()->set('employeeAllowances.'.$this->employee->id, '200')->call('save')->assertForbidden();
        $this->assertDatabaseCount('employee_event', 0);
        $this->newEventForm()->assertSet('employeeAllowances.'.$this->employee->id, '25.00')->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('employee_event', ['employee_id' => $this->employee->id, 'allowance_cents' => 2500]);
    }

    public function test_current_defaults_are_not_prefilled_for_historical_event_assignment(): void
    {
        app(\App\Services\Technicians\ReconciliationService::class)->rate(auth()->user(), $this->employee->id, ['base' => '1200', 'allowance' => '300', 'version' => 0]);
        $event = Event::create(['date' => '2020-01-01', 'event_date' => '2020-01-01 20:00:00', 'client_name' => 'Histórico', 'phone' => '3120000000', 'event_address' => 'Colima']);
        Livewire::test(EventForm::class, ['event' => $event])->set('employee_id', [$this->employee->id])->assertSet('employeeSalaries', [])->assertSet('employeeAllowances', []);
    }

    private function newEventForm()
    {
        return Livewire::test(EventForm::class)
            ->set('date', now()->format('Y-m-d'))
            ->set('phone', '3121234567')
            ->set('client_name', 'Cliente')
            ->set('event_address', 'Salón')
            ->set('event_date', now()->addMonth()->format('Y-m-d'))
            ->set('event_time', '20:00')
            ->set('event_type_id', $this->typeId)
            ->set('packageMode', 'registered')
            ->set('package_id', [$this->package->id])
            ->set('employee_id', [$this->employee->id]);
    }
}
