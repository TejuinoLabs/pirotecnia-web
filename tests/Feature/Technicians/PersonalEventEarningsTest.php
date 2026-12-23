<?php

namespace Tests\Feature\Technicians;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PersonalEventEarningsTest extends TestCase
{
    use RefreshDatabase;

    private User $tech;

    private int $employee;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->tech = User::factory()->create(['phone' => '312'.random_int(1000000, 9999999), 'role_id' => Role::where('name', 'technician')->value('id')]);
        $this->employee = InventoryData::insert('employees', ['salary' => '0', 'name' => 'Personal', 'email' => $this->tech->email, 'phone' => '3123330000', 'user_id' => $this->tech->id]);
        $this->event = $this->makeEvent();
    }

    private function makeEvent(): Event
    {
        $event = Event::create(['date' => '2026-01-01', 'event_date' => '2026-01-10 18:00:00', 'client_name' => 'Evento personal', 'phone' => '3121110000', 'event_address' => 'Colima']);
        $event->forceFill(['status' => 'closed'])->save();
        $event->employees()->attach($this->employee, ['salary' => null]);

        return $event;
    }

    private function agreement(Event $event): int
    {
        return DB::table('technician_compensations')->insertGetId(['updated_by' => $this->tech->id, 'employee_id' => $this->employee, 'event_id' => $event->id, 'base_cents' => 120000, 'allowance_cents' => 30000, 'bonus_cents' => 5000, 'adjustment_cents' => 0, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_event_projection_is_small_nullable_and_never_reads_another_employee(): void
    {
        $url = '/api/technician/events/'.$this->event->id.'/earnings';
        $this->actingAs($this->tech, 'api')->getJson($url)->assertOk()->assertJsonPath('data.base_cents', null)->assertJsonPath('data.allowance_cents', null)->assertJsonPath('data.base_and_allowance_cents', null);
        $this->agreement($this->event);
        $this->getJson($url.'?employee_id=999')->assertOk()->assertJsonPath('data.base_and_allowance_cents', 150000)->assertJsonPath('data.has_other_concepts', true)->assertJsonMissingPath('data.bonus_cents')->assertJsonMissingPath('data.assignments')->assertHeader('Cache-Control', 'no-store, private');
        $other = User::factory()->create(['phone' => '312'.random_int(1000000, 9999999), 'role_id' => $this->tech->role_id]);
        $this->actingAs($other, 'api')->getJson($url)->assertNotFound();
    }

    public function test_empty_period_count_is_distinct_from_settled_period(): void
    {
        $this->actingAs($this->tech, 'api')->getJson('/api/technician/earnings?from=2027-01-01&to=2027-01-31&section=pending&per_page=25')
            ->assertOk()->assertJsonPath('data.summary.assigned_events_count', 0)->assertJsonPath('data.summary.pending_events_count', 0);
        $this->agreement($this->event);
        $this->getJson('/api/technician/earnings?from=2026-01-01&to=2026-01-31&section=paid&per_page=25')
            ->assertOk()->assertJsonPath('data.summary.assigned_events_count', 1)->assertJsonPath('data.pagination.total', 0);
    }

    public function test_payment_history_uses_event_allocation_and_retains_reversal(): void
    {
        $first = $this->agreement($this->event);
        $second = $this->agreement($this->makeEvent());
        $payment = DB::table('technician_payments')->insertGetId(['employee_id' => $this->employee, 'amount_cents' => 70000, 'method' => 'cash', 'paid_on' => '2026-02-20', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'payload_hash' => str_repeat('a', 64), 'created_by' => $this->tech->id, 'notes' => 'PRIVATE', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$first => 40000, $second => 30000] as $id => $amount) {
            DB::table('technician_payment_allocations')->insert(['payment_id' => $payment, 'compensation_id' => $id, 'amount_cents' => $amount, 'compensation_version' => 1]);
        }
        $url = '/api/technician/events/'.$this->event->id.'/payment-history';
        $this->actingAs($this->tech, 'api')->getJson($url)->assertOk()->assertJsonPath('data.payments.0.amount_cents', 40000)->assertDontSee('PRIVATE');
        DB::table('technician_payment_reversals')->insert(['payment_id' => $payment, 'reason' => 'Private reason', 'created_by' => $this->tech->id, 'created_at' => now()]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.assignment.outstanding_cents', 155000)->assertJsonPath('data.payments.0.amount_cents', 40000)->assertDontSee('Private reason');
    }

    public function test_pagination_and_tabs_do_not_change_period_summary(): void
    {
        $this->agreement($this->event);
        for ($i = 0; $i < 26; $i++) {
            $this->agreement($this->makeEvent());
        }
        $this->actingAs($this->tech, 'api');
        $pending = $this->getJson('/api/technician/earnings?period=custom&from=2026-01-01&to=2026-01-31&section=pending&per_page=25')->assertOk();
        $pending->assertJsonPath('data.pagination.total', 27)->assertJsonCount(25, 'data.assignments')->assertJsonPath('data.summary.confirmed', 4185000);
        $paid = $this->getJson('/api/technician/earnings?period=custom&from=2026-01-01&to=2026-01-31&section=paid&per_page=25')->assertOk();
        $this->assertSame($pending->json('data.summary'), $paid->json('data.summary'));
        $this->getJson('/api/technician/earnings?per_page=25&page=2')->assertJsonCount(2, 'data.assignments');
    }
}
