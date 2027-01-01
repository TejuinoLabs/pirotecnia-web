<?php

namespace Tests\Feature\Sales;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductSalesReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $role = Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120009092']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin);
        $this->role = DB::table('product_roles')->insertGetId(['name' => 'Producto de prueba']);
    }

    private function product(string $name, array $extra = []): Product
    {
        return Product::forceCreate($extra + ['name' => $name, 'description' => 'Datos sintéticos del reporte', 'sku' => 'QA-'.bin2hex(random_bytes(5)), 'unit' => 'pza', 'active' => true, 'product_role_id' => $this->role]);
    }

    private function sale(array $extra = []): int
    {
        return DB::table('sales')->insertGetId($extra + ['client_name' => 'Cliente sintético', 'client_email' => '', 'client_phone' => '', 'date' => '2026-12-24', 'status' => 'completed', 'total' => '10.00']);
    }

    private function line(int $sale, Product $product, string $quantity, array $extra = []): int
    {
        return DB::table('operational_sale_items')->insertGetId($extra + ['sale_id' => $sale, 'product_id' => $product->id, 'product_name' => $product->name, 'unit' => $product->unit, 'quantity' => $quantity, 'unit_price' => '1.00', 'subtotal' => Fixed::money(Fixed::line(Fixed::parse($quantity, 3), 100))]);
    }

    public function test_ranking_excludes_cancellations_drafts_and_superseded_sale_revisions(): void
    {
        $a = $this->product('Más vendido');
        $b = $this->product('Menos vendido');
        $this->product('Sin ninguna venta');
        $corrected = $this->sale(['edit_revision' => 1]);
        $this->line($corrected, $a, '200.000');
        $this->line($corrected, $b, '300.000');
        $this->line($corrected, $a, '3.000', ['sale_revision' => 1]);
        $this->line($this->sale(), $b, '1.000');
        foreach (['cancelled', 'draft', 'legacy'] as $status) {
            $this->line($this->sale(['status' => $status]), $b, '999.000');
        }
        $this->getJson('/panel/sales/products')->assertOk()->assertJsonPath('summary.products', 2)->assertJsonPath('summary.sales', 2)
            ->assertJsonPath('summary.line_amount_cents', 400)->assertJsonPath('rows.data.0.product_id', $a->id)->assertJsonPath('rows.data.0.equivalent_milli', 3000);
        $this->getJson('/panel/sales/products?sort=least')->assertOk()->assertJsonPath('rows.data.0.product_id', $b->id);
        $this->getJson('/panel/sales/products?view=detail')->assertOk()->assertJsonCount(2, 'rows.data')->assertDontSee('999.000');
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('operational_sale_items', 7);
    }

    public function test_snapshot_presentation_multipliers_and_current_catalog_names_are_preserved(): void
    {
        $root = $this->product('Nombre del catálogo anterior', ['catalog_name' => 'Nombre comercial actual']);
        $a = $this->product('Nombre físico anterior', ['catalog_parent_id' => $root->id, 'inventory_pack_size' => 24, 'open_unit_name' => 'pieza', 'active' => false]);
        $b = $this->product('Referencia independiente', ['catalog_parent_id' => $root->id]);
        $sale = $this->sale();
        $this->line($sale, $a, '2.000', ['price_tier' => 'package', 'presentation_label' => 'Paquete histórico de 12', 'presentation_units' => 12, 'inventory_pack_size' => 12]);
        $this->line($sale, $a, '1.000', ['presentation_label' => 'Pieza', 'presentation_units' => 1, 'inventory_pack_size' => 12]);
        $this->line($sale, $b, '3.000');
        $response = $this->getJson('/panel/sales/products')->assertOk()->assertJsonPath('summary.products', 2)->assertJsonPath('summary.sales', 1)
            ->assertJsonPath('rows.data.0.name', 'Nombre comercial actual')->assertJsonPath('rows.data.0.product_id', $a->id)
            ->assertJsonPath('rows.data.0.equivalent_milli', 25000)->assertJsonPath('rows.data.0.sales_count', 1)->assertJsonPath('rows.data.0.active', false);
        $this->assertSame(2, $response->json('rows.total'));
        $this->getJson('/panel/sales/products?'.http_build_query(['q' => 'Nombre físico']))->assertOk()->assertJsonPath('rows.total', 1)->assertJsonPath('rows.data.0.name', 'Nombre comercial actual');
        $this->getJson('/panel/sales/products?product_id='.$a->id.'&view=detail')->assertOk()->assertJsonCount(2, 'rows.data')->assertJsonPath('rows.data.0.presentation_label', 'Paquete histórico de 12');
        $this->get('/panel/sales/products?product_id='.$a->id.'&view=detail')->assertOk()->assertSee('Paquete histórico de 12')->assertSee('Nombre comercial actual');
        $this->get('/panel/sales/products')->assertOk()->assertSee('Nombre comercial actual');
    }

    public function test_inclusive_dates_location_search_and_payment_filters_apply_to_all_metrics(): void
    {
        $a = $this->product('Decimal vendido', ['unit' => 'kg']);
        $first = InventoryData::insert('inventory_locations', ['name' => 'Sucursal A', 'code' => 'QA-A', 'type' => 'warehouse']);
        $other = InventoryData::insert('inventory_locations', ['name' => 'Sucursal B', 'code' => 'QA-B', 'type' => 'stand']);
        foreach ([['2026-12-01', $first, 'cash'], ['2026-12-24', $first, 'mixed'], ['2026-12-25', $first, 'cash'], ['2026-12-24', $other, 'cash']] as [$date, $location, $method]) {
            $sale = $this->sale(['date' => $date, 'warehouse_location_id' => $location]);
            $this->line($sale, $a, '1.250', ['discount_cents' => 25]);
            DB::table('cashier_receipts')->insert(['sale_id' => $sale, 'received_by' => $this->admin->id, 'amount_cents' => 100, 'method' => $method, 'receipt' => json_encode(['payment_breakdown' => ['cash_cents' => 50, 'card_cents' => 50]])]);
        }
        $query = http_build_query(['q' => $a->sku, 'date_from' => '2026-12-01', 'date_to' => '2026-12-24', 'location_id' => $first, 'payment_method' => 'cash']);
        $this->getJson('/panel/sales/products?'.$query)->assertOk()->assertJsonPath('summary.sales', 2)->assertJsonPath('summary.line_amount_cents', 250)->assertJsonPath('rows.data.0.equivalent_milli', 2500);
        $this->getJson('/panel/sales/products?'.$query.'&view=detail')->assertOk()->assertJsonCount(2, 'rows.data')->assertJsonPath('rows.data.0.quantity_milli', 1250);
        $this->getJson('/panel/sales/products?payment_method=card')->assertOk()->assertJsonPath('summary.sales', 1);
    }

    public function test_summary_and_detail_pagination_are_stable_and_keep_filters(): void
    {
        $sale = $this->sale();
        for ($i = 0; $i < 31; $i++) {
            $this->line($sale, $this->product('Producto '.str_pad((string) $i, 2, '0', STR_PAD_LEFT)), '1.000');
        }
        foreach (['summary', 'detail'] as $view) {
            $this->getJson('/panel/sales/products?date_from=2026-12-01&view='.$view.'&page=2')->assertOk()->assertJsonCount(1, 'rows.data')
                ->assertJsonPath('summary.products', 31)->assertJsonPath('summary.sales', 1)->assertJsonPath('summary.line_amount_cents', 3100)
                ->assertJsonPath('rows.current_page', 2)->assertJsonPath('rows.first_page_url', fn ($url) => str_contains($url, 'date_from=2026-12-01'));
        }
    }

    public function test_view_empty_state_validation_and_sales_permission(): void
    {
        $this->get('/panel/sales/products')->assertOk()->assertSee('Productos vendidos')->assertSee('No hay productos vendidos con estos filtros')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/panel/sales')->assertOk()->assertSee(route('sales.products'), false);
        foreach (['date_from=invalid', 'date_from=2026-12-24&date_to=2026-12-01', 'sort=untrusted', 'view=unknown', 'payment_method=unknown'] as $query) {
            $this->getJson('/panel/sales/products?'.$query)->assertUnprocessable();
        }
        $role = Role::create(['name' => 'no_sales_report', 'permissions_configured' => true]);
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'phone' => '3120009093']));
        $this->get('/panel/sales/products')->assertForbidden();
        $this->getJson('/panel/sales/products')->assertForbidden();
    }

    public function test_scoped_locations_constrain_rows_totals_and_filter_options(): void
    {
        $allowed = InventoryData::insert('inventory_locations', ['name' => 'Autorizada', 'code' => 'REPORT-YES', 'type' => 'warehouse']);
        $other = InventoryData::insert('inventory_locations', ['name' => 'Sucursal reservada', 'code' => 'REPORT-NO', 'type' => 'stand']);
        $product = $this->product('Producto visible');
        $this->line($this->sale(['warehouse_location_id' => $allowed]), $product, '1.000');
        $this->line($this->sale(['warehouse_location_id' => $other]), $product, '500.000');
        $this->mock(\App\Services\Cashier\PosAccess::class, function ($mock) use ($allowed) {
            $mock->shouldReceive('scoped')->with($this->admin)->andReturnTrue();
            $mock->shouldReceive('ids')->with($this->admin, 'sales.view')->andReturn([$allowed]);
        });
        $this->getJson('/panel/sales/products')->assertOk()->assertJsonPath('summary.sales', 1)->assertJsonPath('summary.line_amount_cents', 100)
            ->assertJsonPath('rows.data.0.equivalent_milli', 1000)->assertJsonCount(1, 'locations')->assertDontSee('Sucursal reservada');
        $this->getJson('/panel/sales/products?view=detail&location_id='.$other)->assertOk()->assertJsonPath('summary.products', 0)->assertJsonCount(0, 'rows.data');
    }
}
