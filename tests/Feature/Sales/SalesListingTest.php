<?php

namespace Tests\Feature\Sales;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesListingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'admin']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'phone' => '3120009090']));
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
    }

    private function sale(string $date, string $amount = '10.10', string $status = 'completed', string $customer = 'Cliente prueba'): int
    {
        return DB::table('sales')->insertGetId(['client_name' => $customer, 'client_email' => '', 'client_phone' => '', 'date' => $date, 'status' => $status, 'total' => $amount]);
    }

    private function paidSale(string $method, string $amount = '10.00', array $snapshot = []): int
    {
        $id = $this->sale('2026-12-24', $amount);
        DB::table('cashier_receipts')->insert(['sale_id' => $id, 'received_by' => auth()->id(), 'amount_cents' => \App\Services\Commercial\Fixed::parse($amount), 'method' => $method, 'receipt' => json_encode($snapshot + ['method' => $method], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_payment_method_includes_each_positive_component_of_combined_receipts(): void
    {
        $cash = $this->paidSale('cash', '100.00');
        $card = $this->paidSale('card', '200.00');
        $bank = $this->paidSale('transfer', '300.00');
        $mp = $this->paidSale('mercadopago', '400.00');
        $mixed = $this->paidSale('mixed', '500.00', ['payment_breakdown' => ['cash_cents' => 10000, 'card_cents' => 40000]]);
        $multiple = $this->paidSale('multiple', '600.00', ['payment_breakdown' => ['cash_cents' => 0, 'transfer_cents' => 20000, 'card_cents' => 40000]]);
        $pending = $this->paidSale('pending', '700.00');
        $unrecorded = $this->sale('2026-12-24', '800.00');
        foreach (['cash' => [$cash, $mixed], 'card' => [$card, $mixed, $multiple], 'transfer' => [$bank, $multiple], 'mercadopago' => [$mp], 'mixed' => [$mixed, $multiple], 'pending' => [$pending], 'unrecorded' => [$unrecorded]] as $method => $ids) {
            rsort($ids);
            $this->getJson('/inventory/operations/sales?payment_method='.$method)->assertOk()
                ->assertJsonPath('total', count($ids))->assertJsonPath('metrics.completed', count($ids))
                ->assertJsonPath('data', fn ($rows) => array_column($rows, 'id') === $ids);
        }
        $this->getJson('/inventory/operations/sales?payment_method=cash')->assertOk()
            ->assertJsonPath('metrics.total_cents', 60000)->assertJsonPath('metrics.average_ticket_cents', 30000);
        $this->getJson('/inventory/operations/sales?payment_method=card')->assertOk()
            ->assertJsonPath('metrics.total_cents', 130000)->assertJsonPath('metrics.average_ticket_cents', 43333);
    }

    public function test_older_mixed_receipts_use_numeric_applied_money_and_never_count_change_as_cash(): void
    {
        $cash = $this->paidSale('mixed', '50.00', ['cash_received_cents' => 1000, 'transfer_received_cents' => 4900, 'change_cents' => 900]);
        $electronic = $this->paidSale('mixed', '50.00', ['cash_received_cents' => 6000, 'transfer_received_cents' => 5000, 'change_cents' => 6000]);
        $normalized = $this->paidSale('mixed', '50.00', ['payment_breakdown' => ['cash_cents' => 0, 'card_cents' => 5000], 'cash_received_cents' => 6000, 'change_cents' => 6000]);
        $provider = $this->paidSale('mixed', '50.00', ['cash_received_cents' => 2000, 'other_cents' => 4000, 'change_cents' => 1000]);
        $this->getJson('/inventory/operations/sales?payment_method=cash')->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data', fn ($rows) => array_column($rows, 'id') === [$provider, $cash]);
        $this->getJson('/inventory/operations/sales?payment_method=transfer')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/inventory/operations/sales?payment_method=card')->assertOk()->assertJsonPath('data.0.id', $normalized);
        $this->getJson('/inventory/operations/sales?payment_method=mercadopago')->assertOk()->assertJsonPath('data.0.id', $provider);
    }

    public function test_payment_filter_combines_with_dates_status_and_pagination_and_follows_payment_corrections(): void
    {
        for ($i = 0; $i < 16; $i++) {
            $this->paidSale('mixed', '10.00', ['payment_breakdown' => ['cash_cents' => 500, 'transfer_cents' => 500]]);
        }
        $this->paidSale('card', '999.00');
        $changed = $this->paidSale('cash', '100.00');
        DB::table('cashier_receipts')->where('sale_id', $changed)->update(['method' => 'card', 'receipt' => json_encode(['method' => 'card'])]);
        foreach ([1, 2] as $page) {
            $this->getJson('/inventory/operations/sales?payment_method=cash&date_from=2026-12-24&date_to=2026-12-24&status=completed&q=Cliente&page='.$page)->assertOk()
                ->assertJsonPath('total', 16)->assertJsonPath('metrics.total_cents', 16000)->assertJsonPath('metrics.average_ticket_cents', 1000)
                ->assertJsonPath('current_page', $page)->assertJsonPath('first_page_url', fn ($url) => str_contains($url, 'payment_method=cash'));
        }
        $this->getJson('/inventory/operations/sales?payment_method=card')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.id', $changed);
        $this->getJson('/inventory/operations/sales?payment_method=cash&date_from=2026-12-25')->assertOk()
            ->assertJsonPath('total', 0)->assertJsonPath('metrics.total_cents', 0)->assertJsonPath('metrics.average_ticket_cents', null);
        $this->getJson('/inventory/operations/sales?payment_method=invalid')->assertUnprocessable()->assertJsonValidationErrors('payment_method');
    }

    public function test_totals_cover_all_filtered_pages_and_exclude_drafts_and_cancellations(): void
    {
        for ($i = 0; $i < 16; $i++) {
            $this->sale($i === 0 ? '2026-12-01' : '2026-12-24');
        }
        $this->sale('2026-12-24', '50.00', 'draft');
        $this->sale('2026-12-24', '90.00', 'cancelled');
        $this->sale('2026-12-24', '70.00', 'legacy');
        $this->sale('2026-11-30', '200.00');
        $this->sale('2026-12-25', '300.00');
        $this->sale('2026-12-24', '400.00', 'completed', 'Otro');
        $query = 'date_from=2026-12-01&date_to=2026-12-24&q=Cliente';
        foreach ([1, 2] as $page) {
            $this->getJson('/inventory/operations/sales?'.$query.'&page='.$page)->assertOk()
                ->assertJsonPath('total', 19)->assertJsonPath('metrics.records', 19)
                ->assertJsonPath('metrics.completed', 16)->assertJsonPath('metrics.drafts', 1)
                ->assertJsonPath('metrics.total_cents', 16160)
                ->assertJsonPath('metrics.average_ticket_cents', 1010)
                ->assertJsonPath('current_page', $page);
        }
        $this->getJson('/inventory/operations/sales?'.$query.'&status=draft')->assertOk()
            ->assertJsonPath('metrics.records', 1)->assertJsonPath('metrics.total_cents', 0)
            ->assertJsonPath('metrics.average_ticket_cents', null);
    }

    public function test_average_ticket_rounds_to_cents_and_distinguishes_zero_from_no_completed_sales(): void
    {
        $this->sale('2026-12-01', '0.01');
        $this->sale('2026-12-01', '0.02');
        $this->sale('2026-12-02', '0.00');
        $this->sale('2026-12-03', '999.00', 'cancelled');

        $this->getJson('/inventory/operations/sales?date_to=2026-12-01')->assertOk()
            ->assertJsonPath('metrics.average_ticket_cents', 2);
        $this->getJson('/inventory/operations/sales?date_from=2026-12-02&date_to=2026-12-02')->assertOk()
            ->assertJsonPath('metrics.average_ticket_cents', 0);
        $this->getJson('/inventory/operations/sales?date_from=2026-12-03')->assertOk()
            ->assertJsonPath('metrics.average_ticket_cents', null);
        $this->getJson('/inventory/operations/sales?date_from=2026-12-04')->assertOk()
            ->assertJsonPath('metrics.average_ticket_cents', null);
    }

    public function test_one_sided_inclusive_ranges_empty_results_and_validation(): void
    {
        $this->sale('2026-12-01', '0.10');
        $this->sale('2026-12-24', '0.20');
        foreach (['date_to=2026-12-01' => 10, 'date_from=2026-12-24' => 20, 'date_from=2026-12-25' => 0, '' => 30] as $filter => $cents) {
            $this->getJson('/inventory/operations/sales?'.$filter)->assertOk()->assertJsonPath('metrics.total_cents', $cents);
        }
        $this->getJson('/inventory/operations/sales?date_from=2026-12-24&date_to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('date_to');
        $this->getJson('/inventory/operations/sales?date_from=invalid')->assertUnprocessable()->assertJsonValidationErrors('date_from');
        $this->getJson('/inventory/operations/sales?date_to=2026-02-30')->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_sales_page_and_totals_keep_sales_permission(): void
    {
        $this->get('/panel/sales')->assertOk()->assertSee('id="sales-metrics"', false);
        $role = Role::create(['name' => 'no_sales', 'permissions_configured' => true]);
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'phone' => '3120009090']));
        $this->getJson('/inventory/operations/sales')->assertForbidden();
        $this->get('/panel/sales')->assertForbidden();
    }
}
