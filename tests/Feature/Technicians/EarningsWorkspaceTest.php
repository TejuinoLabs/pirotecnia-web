<?php

namespace Tests\Feature\Technicians;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EarningsWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tech;

    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-13 18:00:00', 'UTC'));
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'admin')->value('id'), 'phone' => '3120000001']);
        $this->tech = User::factory()->create(['role_id' => Role::where('name', 'technician')->value('id'), 'phone' => '3120000002']);
        $this->employee = InventoryData::insert('employees', ['name' => 'Ana', 'email' => $this->tech->email, 'phone' => $this->tech->phone, 'salary' => '800', 'user_id' => $this->tech->id]);
    }

    private function event(string $date = '2026-11-10 20:00:00', string $status = 'closed', ?string $salary = null): Event
    {
        $e = Event::create(['date' => '2026-12-13', 'event_date' => $date, 'phone' => '3121110000', 'client_name' => 'Celebración '.$date, 'event_address' => 'Salón']);
        $e->forceFill(['status' => $status])->save();
        $e->employees()->attach($this->employee, ['salary' => $salary]);

        return $e;
    }

    private function item(Event $e, array $changes = []): array
    {
        $c = DB::table('technician_compensations')->where('event_id', $e->id)->where('employee_id', $this->employee)->first();
        $h = DB::table('technician_reconciliations')->where('event_id', $e->id)->where('employee_id', $this->employee)->first();

        return $changes + ['event_id' => $e->id, 'version' => $c->version ?? 0, 'review_version' => $h->version ?? 0];
    }

    private function configure(Event $e, string $base = '1000.00'): void
    {
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/compensation/'.$this->employee.'/'.$e->id, ['version' => $this->item($e)['version'], 'base' => $base])->assertOk();
    }

    private function report(array $query = []): array
    {
        return $this->actingAs($this->admin, 'api')->getJson('/api/technician-payments?'.http_build_query($query))->assertOk()->json('data');
    }

    private function reconcile(string $status, array $items, array $extra = [])
    {
        return $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/bulk', $extra + ['action' => 'reconcile', 'status' => $status, 'employee_id' => $this->employee, 'items' => $items]);
    }

    private function pay(Event $e, string $amount, string $paidOn = '2026-12-13'): int
    {
        return $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', ['employee_id' => $this->employee, 'idempotency_key' => (string) Str::uuid(), 'method' => 'cash', 'paid_on' => $paidOn, 'kind' => 'settlement', 'allocations' => [['event_id' => $e->id, 'amount' => $amount]]])->assertCreated()->json('data.id');
    }

    public function test_legacy_assignments_are_unknown_not_debt_and_future_estimates_are_separate(): void
    {
        $this->event(salary: '900.00');
        $future = $this->event('2027-01-15 20:00:00', 'confirmed');
        $this->configure($future, '800');
        $r = $this->report();
        $this->assertSame(0, $r['summary']['outstanding']);
        $this->assertSame(0, $r['summary']['confirmed']);
        $this->assertSame(80000, $r['summary']['estimated']);
        $this->assertSame(1, $r['summary']['historical_unreviewed']);
        $this->assertNull($r['assignments'][0]['outstanding_cents']);
        $this->assertSame(0, $r['events']['unpaid'] ?? 0);
        $this->assertSame(1, $r['events']['upcoming']);
        $this->assertCount(0, $this->report(['view' => 'payment'])['assignments']);
    }

    public function test_unique_events_are_distinct_from_assignments_and_unknowns_do_not_hide_known_debt(): void
    {
        $e = $this->event();
        $this->configure($e, '300');
        $other = InventoryData::insert('employees', ['name' => 'Luis', 'email' => 'other@example.test', 'phone' => '3120000099', 'salary' => '0']);
        $e->employees()->attach($other);
        $r = $this->report();
        $this->assertCount(2, $r['assignments']);
        $this->assertSame(1, $r['events']['unpaid']);
        $this->assertSame(1, $r['summary']['historical_unreviewed']);
        $this->assertSame(30000, $r['summary']['outstanding']);
        $filtered = $this->report(['employee_id' => $this->employee]);
        $this->assertSame(1, $filtered['events']['unpaid']);
    }

    public function test_historical_paid_with_unknown_date_and_amount_is_not_current_cash_flow(): void
    {
        $e = $this->event();
        $this->reconcile('paid_history', [$this->item($e, ['base' => '500'])], ['notes' => 'NOTA-HISTORICA-PRIVADA'])->assertOk();
        $r = $this->report(['payment_from' => '2026-12-01', 'payment_to' => '2026-12-31']);
        $this->assertSame(0, $r['summary']['period_paid']);
        $this->assertSame(0, $r['summary']['paid']);
        $this->assertSame(50000, $r['summary']['settled_unknown']);
        $this->assertSame(0, $r['summary']['outstanding']);
        $this->assertSame(1, $r['events']['paid']);
        $this->assertNull($r['historical_payments'][0]['paid_on']);
        $this->assertNull($r['historical_payments'][0]['amount_cents']);
        $this->assertNotNull($r['historical_payments'][0]['reviewed_at']);
        $this->assertDatabaseCount('technician_payments', 0);
        $this->actingAs($this->tech, 'api')->getJson('/api/technician/earnings')->assertOk()->assertDontSee('NOTA-HISTORICA-PRIVADA')->assertJsonPath('data.assignments.0.historical_amount_unknown', true);
    }

    public function test_known_partial_opening_balances_modern_payment_and_reversal_reconcile(): void
    {
        $e = $this->event(status: 'confirmed');
        $this->reconcile('partial_history', [$this->item($e, ['base' => '1000', 'paid' => '400'])], ['historical_paid_on' => '2026-11-11'])->assertOk();
        $r = $this->report();
        $this->assertSame(100000, $r['summary']['confirmed']);
        $this->assertSame(40000, $r['summary']['paid']);
        $this->assertSame(60000, $r['summary']['outstanding']);
        $this->assertSame(0, $r['summary']['period_paid']);
        $id = $this->pay($e, '600');
        $r = $this->report();
        $this->assertSame(60000, $r['summary']['period_paid']);
        $this->assertSame(100000, $r['summary']['paid']);
        $this->assertSame(0, $r['summary']['outstanding']);
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments/'.$id.'/reverse', ['reason' => 'Corrección de captura'])->assertOk();
        $this->assertSame(60000, $this->report()['summary']['outstanding']);
        $this->reconcile('paid_history', [$this->item($e, ['base' => '1000', 'paid' => '1000'])])->assertUnprocessable();
        $this->assertDatabaseCount('technician_reconciliations', 1);
    }

    public function test_bulk_configuration_uses_overrides_and_is_atomic_for_paid_agreements(): void
    {
        $a = $this->event();
        $b = $this->event('2026-11-11 20:00:00');
        $items = [$this->item($a, ['base' => '200']), $this->item($b, ['base' => '250'])];
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/bulk', ['action' => 'configure', 'employee_id' => $this->employee, 'items' => $items])->assertOk();
        $this->assertSame(45000, $this->report()['summary']['outstanding']);
        $this->pay($b, '100');
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/bulk', ['action' => 'configure', 'employee_id' => $this->employee, 'items' => [$this->item($a, ['base' => '999']), $this->item($b, ['base' => '999'])]])->assertUnprocessable();
        $this->assertDatabaseHas('technician_compensations', ['event_id' => $a->id, 'base_cents' => 20000]);
    }

    public function test_default_rates_do_not_retroactively_change_existing_agreements(): void
    {
        $e = $this->event();
        $this->configure($e, '550');
        foreach ([['base' => '600', 'version' => 0], ['base' => '800', 'version' => 1]] as $payload) {
            $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/rates/'.$this->employee, $payload)->assertOk();
        }
        $this->assertDatabaseHas('technician_default_rates', ['employee_id' => $this->employee, 'base_cents' => 80000]);
        $this->assertDatabaseHas('technician_compensations', ['event_id' => $e->id, 'base_cents' => 55000]);
    }

    public function test_filters_separate_event_range_from_payment_range_and_keep_old_debts_by_default(): void
    {
        $old = $this->event('2025-02-10 20:00:00');
        $new = $this->event('2026-12-10 20:00:00');
        $this->configure($old, '100');
        $this->configure($new, '200');
        $this->pay($old, '25', '2026-11-01');
        $this->pay($new, '50');
        $r = $this->report(['period' => 'month', 'view' => 'events']);
        $this->assertCount(1, $r['assignments']);
        $this->assertSame($new->id, $r['assignments'][0]['event_id']);
        $this->assertSame(5000, $r['summary']['period_paid']);
        $this->assertSame(22500, $this->report()['summary']['outstanding']);
        $this->assertCount(1, $this->report(['to' => '2025-12-31'])['assignments']);
        $this->actingAs($this->admin, 'web')->get('/technician-payments?view=events&period=month')->assertOk()->assertSee('10 dic. 2026')->assertDontSee('10 feb. 2025');
        $this->get('/technician-payments')->assertOk()->assertViewHas('filters', fn ($filters) => $filters['period'] === 'month' && $filters['from'] === '2026-12-01');
    }

    public function test_reconciliation_requires_permission_and_preserves_unknown_or_nonapplicable_records(): void
    {
        $a = $this->event();
        $b = $this->event('2026-11-11 20:00:00');
        $this->reconcile('no_agreement', [$this->item($a)])->assertOk();
        $this->reconcile('not_applicable', [$this->item($b)])->assertOk();
        $r = $this->report();
        $this->assertNull($r['assignments'][0]['outstanding_cents']);
        $this->assertSame(0, $r['assignments'][1]['outstanding_cents']);
        $this->assertSame(0, $r['events']['paid'] ?? 0);
        $this->actingAs($this->tech, 'api')->postJson('/api/technician-payments/bulk', ['action' => 'reconcile'])->assertForbidden();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'technicians.reconcile']);
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/bulk', ['action' => 'reconcile'])->assertForbidden();
    }

    public function test_reconciliation_is_versioned_and_does_not_duplicate_openings_on_retry(): void
    {
        $e = $this->event();
        $item = $this->item($e, ['base' => '100', 'paid' => '100']);
        $this->reconcile('paid_history', [$item], ['historical_paid_on' => '2026-11-12'])->assertOk();
        $this->reconcile('paid_history', [$item], ['historical_paid_on' => '2026-11-12'])->assertUnprocessable();
        $this->assertDatabaseCount('technician_reconciliations', 1);
        $this->assertSame(10000, $this->report()['summary']['historical_paid']);
        $this->assertSame(0, $this->report(['period' => 'month'])['summary']['period_paid']);
    }

    public function test_future_reconciliation_and_paid_totals_mismatches_are_rejected_without_writes(): void
    {
        $future = $this->event('2027-01-01 20:00:00', 'confirmed');
        $this->reconcile('paid_history', [$this->item($future, ['base' => '100', 'paid' => '100'])])->assertUnprocessable();
        $past = $this->event();
        $this->reconcile('paid_history', [$this->item($past, ['base' => '100', 'paid' => '50'])])->assertUnprocessable();
        $this->assertDatabaseCount('technician_reconciliations', 0);
        $this->assertDatabaseCount('technician_compensations', 0);
    }

    public function test_workspace_uses_compact_paginated_views_and_protects_mutation_forms(): void
    {
        for ($i = 0; $i < 17; $i++) {
            $this->event('2026-11-'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT).' 20:00:00');
        }
        $this->actingAs($this->admin, 'web')->get('/technician-payments?view=unreviewed')->assertOk()->assertSee('Por técnico')->assertSee('Sin revisar')->assertSee('Siguiente')->assertDontSee('data-operation-row', false);
        $this->get('/technician-payments?view=unreviewed&page=2')->assertOk()->assertViewHas('page', fn ($page) => $page->count() === 2);
        foreach (['payment', 'advance', 'configure', 'reconcile', 'history'] as $view) {
            $this->get('/technician-payments?view='.$view.'&employee_id='.$this->employee)->assertOk()->assertDontSee('@php');
        }
    }

    public function test_historical_evidence_is_private_and_temporary_links_recheck_access(): void
    {
        $e = $this->event();
        $this->actingAs($this->admin, 'web')->post('/technician-payments/bulk', [
            'action' => 'reconcile', 'status' => 'paid_history', 'employee_id' => $this->employee, 'items' => [$this->item($e)],
            'attachment' => \Illuminate\Http\UploadedFile::fake()->createWithContent('evidencia.pdf', '%PDF-HISTORICO'),
        ])->assertRedirect();
        $h = DB::table('technician_reconciliations')->first();
        Storage::disk('local')->assertExists($h->evidence_path);
        $url = $this->actingAs($this->tech, 'api')->getJson('/api/technician/earnings/reconciliations/'.$h->id.'/link')->assertOk()->json('data.url');
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->get($url)->assertOk();
        $other = User::factory()->create(['role_id' => $this->tech->role_id, 'phone' => '3120000003']);
        $this->actingAs($other, 'api')->getJson('/api/technician/earnings/reconciliations/'.$h->id.'/link')->assertForbidden();
        $this->actingAs($other, 'api')->get('/api/technician/earnings/reconciliations/'.$h->id.'/attachment')->assertForbidden();
        DB::table('users')->where('id', $this->tech->id)->update(['status' => 'inactive']);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->get($url)->assertForbidden();
    }

    public function test_pdf_and_csv_export_unknown_balances_without_fabricating_zero(): void
    {
        $this->event(salary: '900');
        $this->actingAs($this->admin, 'web')->get('/technician-payments?view=unreviewed&export=pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $csv = $this->get('/technician-payments?view=unreviewed&export=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Por determinar', $csv);
        $this->assertStringContainsString('Sin revisar', $csv);
    }

    public function test_explicit_payment_workflows_cannot_mix_estimates_with_confirmed_obligations(): void
    {
        $future = $this->event('2027-01-01 20:00:00', 'confirmed');
        $this->configure($future, '100');
        $payload = ['employee_id' => $this->employee, 'idempotency_key' => (string) Str::uuid(), 'method' => 'cash', 'paid_on' => '2026-12-13', 'kind' => 'settlement', 'allocations' => [['event_id' => $future->id, 'amount' => '10']]];
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', $payload)->assertUnprocessable();
        $payload['kind'] = 'advance';
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->postJson('/api/technician-payments/payments', $payload)->assertCreated();
        $this->assertSame(0, $this->report()['summary']['confirmed']);
        $this->assertSame(1000, $this->report()['summary']['advance_paid']);
        $this->assertCount(1, $this->report(['view' => 'upcoming'])['assignments']);
        $this->assertCount(0, $this->report(['view' => 'payment'])['assignments']);
    }

    public function test_historical_payment_without_known_agreement_never_infers_income_from_legacy_salary(): void
    {
        $e = $this->event(salary: '900');
        $this->reconcile('paid_history', [$this->item($e)])->assertOk();
        $r = $this->report();
        $this->assertSame(0, $r['summary']['confirmed']);
        $this->assertNull($r['assignments'][0]['agreed_cents']);
        $this->assertNull($r['historical_payments'][0]['amount_cents']);
        $this->assertSame(0, $r['summary']['period_paid']);
    }
}
