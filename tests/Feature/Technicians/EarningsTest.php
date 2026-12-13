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

class EarningsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tech;

    private int $employee;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->admin = User::factory()->create(['phone' => '3120000001', 'role_id' => Role::where('name', 'admin')->value('id')]);
        $this->tech = User::factory()->create(['phone' => '3120000002', 'role_id' => Role::where('name', 'technician')->value('id')]);
        $this->employee = InventoryData::insert('employees', ['name' => 'Ana', 'email' => $this->tech->email, 'phone' => '3121110000', 'salary' => '999', 'user_id' => $this->tech->id]);
        $this->event = $this->event();
    }

    private function event(string $status = 'closed', ?string $salary = null): Event
    {
        $e = Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'Evento de prueba', 'phone' => '3122220000', 'event_address' => 'Salón']);
        $e->forceFill(['status' => $status])->save();
        $e->employees()->attach($this->employee, ['salary' => $salary]);

        return $e;
    }

    private function configure(?Event $event = null, string $base = '1000.25', int $version = 0, array $extra = []): void
    {
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/compensation/'.$this->employee.'/'.($event ?? $this->event)->id, $extra + ['base' => $base, 'version' => $version])->assertOk();
    }

    private function payload(array $allocations = []): array
    {
        return ['employee_id' => $this->employee, 'idempotency_key' => (string) Str::uuid(), 'paid_on' => now()->toDateString(), 'method' => 'transfer', 'notes' => 'SECRETO-PAGO', 'reference' => 'TEST-001', 'allocations' => $allocations ?: [['event_id' => $this->event->id, 'amount' => '400.10']]];
    }

    private function pay(array $data): int
    {
        return $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', $data)->assertCreated()->json('data.id');
    }

    private function report(): array
    {
        return $this->actingAs($this->admin, 'api')->getJson('/api/technician-payments')->assertOk()->json('data');
    }

    public function test_historical_missing_is_not_zero_and_does_not_use_employee_default(): void
    {
        $r = $this->report();
        $this->assertSame(1, $r['summary']['missing']);
        $this->assertNull($r['assignments'][0]['base_cents']);
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', $this->payload())->assertUnprocessable()->assertJsonValidationErrors('allocations');
        $this->configure(base: '0');
        $this->assertSame('paid', $this->report()['assignments'][0]['status']);
    }

    public function test_partial_full_idempotency_reversal_and_adjustment_preserve_history(): void
    {
        $this->configure();
        $payload = $this->payload();
        $id = $this->pay($payload);
        $this->assertSame($id, $this->pay($payload));
        $r = $this->report();
        $this->assertSame(100025, $r['summary']['confirmed']);
        $this->assertSame(40010, $r['summary']['paid']);
        $this->assertSame(60015, $r['summary']['outstanding']);
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', array_replace($payload, ['reference' => 'CHANGED']))->assertUnprocessable();
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/compensation/'.$this->employee.'/'.$this->event->id, ['base' => '399', 'version' => 1])->assertUnprocessable();
        $this->pay($this->payload([['event_id' => $this->event->id, 'amount' => '600.15']]));
        $this->assertSame('paid', $this->report()['assignments'][0]['status']);
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', $this->payload())->assertUnprocessable();
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments/'.$id.'/reverse', ['reason' => 'Captura duplicada'])->assertOk();
        $this->assertSame(60015, $this->report()['summary']['paid']);
        $this->assertDatabaseCount('technician_payments', 2);
        $this->assertDatabaseCount('technician_payment_reversals', 1);
        $this->assertDatabaseHas('inventory_audits', ['action' => 'technician_payment_reversed', 'entity_id' => $id]);
    }

    public function test_advance_batch_allocations_do_not_duplicate_payment_or_confirm_future_income(): void
    {
        $future = $this->event('confirmed');
        $this->configure();
        $this->configure($future, '250.50');
        $id = $this->pay($this->payload([['event_id' => $this->event->id, 'amount' => '1000.25'], ['event_id' => $future->id, 'amount' => '50.50']]));
        $r = $this->report();
        $this->assertSame(['confirmed' => 100025, 'paid' => 105075, 'outstanding' => 0, 'estimated' => 25050, 'missing' => 0, 'confirmed_paid' => 100025, 'advance_paid' => 5050, 'review_credit' => 0], array_intersect_key($r['summary'], array_flip(['confirmed', 'paid', 'outstanding', 'estimated', 'missing', 'confirmed_paid', 'advance_paid', 'review_credit'])));
        $this->assertDatabaseHas('technician_payments', ['id' => $id, 'amount_cents' => 105075]);
        $this->assertDatabaseCount('technician_payment_allocations', 2);
        $future->forceFill(['status' => 'closed'])->save();
        $this->assertSame(20000, $this->report()['summary']['outstanding']);
    }

    public function test_cancelled_event_requires_explicit_agreement_and_flags_preexisting_advances(): void
    {
        $this->configure();
        $this->pay($this->payload());
        $this->event->forceFill(['status' => 'cancelled'])->save();
        $r = $this->report();
        $this->assertSame(0, $r['summary']['confirmed']);
        $this->assertTrue($r['assignments'][0]['review_required']);
        $this->configure(base: '1000.25', version: 1, extra: ['cancellation' => '450.10']);
        $this->assertSame(5000, $this->report()['summary']['outstanding']);
        $this->assertDatabaseHas('technician_payment_allocations', ['compensation_version' => 1]);
    }

    public function test_technician_cannot_write_or_read_others_and_private_notes_do_not_leak(): void
    {
        $this->configure(extra: ['notes' => 'SECRETO-ADMIN']);
        $id = $this->pay($this->payload());
        $own = $this->actingAs($this->tech, 'api')->getJson('/api/technician/earnings')->assertOk()->assertDontSee('SECRETO-ADMIN')->assertDontSee('SECRETO-PAGO')->json('data');
        $this->assertSame($this->report()['summary'], $own['summary']);
        $this->actingAs($this->tech, 'api')->getJson('/api/technician-payments')->assertForbidden();
        $this->actingAs($this->tech, 'api')->postJson('/api/technician-payments/payments', $this->payload())->assertForbidden();
        $other = User::factory()->create(['phone' => '3120000003', 'role_id' => $this->tech->role_id]);
        $this->actingAs($other, 'api')->getJson('/api/technician/earnings')->assertOk()->assertJsonCount(0, 'data.assignments');
        $this->actingAs($other, 'api')->get('/api/technician/earnings/payments/'.$id.'/receipt')->assertForbidden();
        $this->actingAs($this->tech, 'api')->get('/api/technician/earnings/payments/'.$id.'/receipt')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->tech->id]);
    }

    public function test_distinct_technicians_event_settlement_and_web_exports(): void
    {
        $this->configure();
        $other = InventoryData::insert('employees', ['salary' => '0', 'name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '3120000000']);
        $this->event->employees()->attach($other);
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/compensation/'.$other.'/'.$this->event->id, ['base' => '750', 'version' => 0])->assertOk();
        $this->pay($this->payload([['event_id' => $this->event->id, 'amount' => '1000.25']]));
        $this->assertSame(75000, $this->report()['summary']['outstanding']);
        $this->assertSame(1, $this->report()['events']['partial']);
        $this->actingAs($this->admin, 'web')->get('/technician-payments')->assertOk()->assertSee('Pagos a técnicos')->assertSee('Luis');
        $csv = $this->get('/technician-payments?export=csv')->assertOk()->streamedContent();
        $lines = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($csv)));
        $this->assertSame('1000.25', $lines[1][6]);
        $this->assertSame('750.00', $lines[2][7]);
        $this->get('/technician-payments?export=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $filtered = $this->actingAs($this->admin, 'api')->getJson('/api/technician-payments?employee_id='.$this->employee)->assertOk()->json('data');
        $this->assertSame(1, $filtered['events']['partial']);
    }

    public function test_invalid_money_versions_duplicates_and_permission_revocation(): void
    {
        foreach (['1.001', '-1', 'abc', 1.25] as $base) {
            $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/compensation/'.$this->employee.'/'.$this->event->id, ['base' => $base, 'version' => 0])->assertUnprocessable();
        }
        $this->configure();
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/compensation/'.$this->employee.'/'.$this->event->id, ['base' => '1', 'version' => 0])->assertUnprocessable();
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', $this->payload([['event_id' => $this->event->id, 'amount' => '100'], ['event_id' => $this->event->id, 'amount' => '100']]))->assertUnprocessable();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'technicians.pay']);
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', $this->payload())->assertForbidden();
    }

    public function test_signed_receipt_links_expire_and_recheck_account_access(): void
    {
        $this->configure(extra: ['notes' => 'NOTA-PRIVADA']);
        $id = $this->pay($this->payload());
        $url = $this->actingAs($this->tech, 'api')->getJson('/api/technician/earnings/payments/'.$id.'/link')->assertOk()->json('data.url');
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $response = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $text = (new \Smalot\PdfParser\Parser)->parseContent($response->getContent())->getText();
        $this->assertStringContainsString('400.10', $text);
        $this->assertStringNotContainsString('NOTA-PRIVADA', $text);
        file_put_contents('/private/tmp/psr-technician-receipt.pdf', $response->getContent());
        DB::table('users')->where('id', $this->tech->id)->update(['status' => 'inactive']);
        $this->get($url)->assertForbidden();
        DB::table('users')->where('id', $this->tech->id)->update(['status' => 'active']);
        $this->travel(6)->minutes();
        $this->get($url)->assertStatus(410);
    }

    public function test_attachments_are_private_and_cannot_be_read_by_another_technician(): void
    {
        $this->configure();
        $data = $this->payload() + ['attachment' => \Illuminate\Http\UploadedFile::fake()->createWithContent('comprobante.pdf', '%PDF-receipt')];
        $id = $this->actingAs($this->admin, 'web')->post('/technician-payments/payments', $data)->assertRedirect();
        $payment = DB::table('technician_payments')->first();
        Storage::disk('local')->assertExists($payment->attachment_path);
        $url = $this->actingAs($this->tech, 'api')->getJson('/api/technician/earnings/payments/'.$payment->id.'/link?kind=attachment')->assertOk()->json('data.url');
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->get($url)->assertOk();
    }

    public function test_reports_filters_and_exact_component_arithmetic(): void
    {
        $this->configure(base: '120.25', extra: ['bonus' => '25.10', 'allowance' => '30.20', 'adjustment' => '-5.05']);
        $this->assertSame(17050, $this->report()['summary']['confirmed']);
        $this->pay($this->payload([['event_id' => $this->event->id, 'amount' => '10.01']]));
        $r = $this->actingAs($this->admin, 'api')->getJson('/api/technician-payments?status=paid&method=cash')->assertOk()->json('data');
        $this->assertEmpty($r['assignments']);
        $this->assertEmpty($r['payments']);
        $this->assertSame(16049, $r['summary']['outstanding']);
        $this->configure(base: '200.25', version: 1);
        $this->assertSame(1001, $this->report()['summary']['paid']);
        $this->assertDatabaseHas('technician_payment_allocations', ['compensation_version' => 1, 'amount_cents' => 1001]);
        // Financial agreement survives operational unassignment and blocks destructive deletion.
        $this->event->employees()->detach();
        $this->assertCount(1, $this->report()['assignments']);
        try {
            $this->event->delete();
            $this->fail('Financial event must be retained.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_batch_failure_rolls_back_every_allocation_and_payment(): void
    {
        $this->configure();
        $future = $this->event('confirmed');
        $this->configure($future, '100');
        $this->actingAs($this->admin, 'api')->postJson('/api/technician-payments/payments', $this->payload([['event_id' => $this->event->id, 'amount' => '50'], ['event_id' => $future->id, 'amount' => '100.01']]))->assertUnprocessable();
        $this->assertDatabaseCount('technician_payments', 0);
        $this->assertDatabaseCount('technician_payment_allocations', 0);
        $this->assertSame(0, $this->report()['summary']['paid']);
    }

    public function test_existing_ten_digit_salary_remains_exact_and_can_be_configured(): void
    {
        $this->event->employees()->updateExistingPivot($this->employee, ['salary' => '9999999999.99']);
        $this->assertSame(999999999999, $this->report()['assignments'][0]['base_cents']);
        $this->configure(base: '9999999999.99');
        $this->assertSame(999999999999, $this->report()['summary']['confirmed']);
    }
}
