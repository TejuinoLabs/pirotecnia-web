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

    private function sale(string $date, string $amount = '10.10', string $status = 'completed', string $customer = 'Cliente prueba'): void
    {
        DB::table('sales')->insert(['client_name' => $customer, 'client_email' => '', 'client_phone' => '', 'date' => $date, 'status' => $status, 'total' => $amount]);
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
