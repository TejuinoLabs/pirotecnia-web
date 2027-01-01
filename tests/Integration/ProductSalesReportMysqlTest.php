<?php

namespace Tests\Integration;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Sales\ProductSalesReport;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class ProductSalesReportMysqlTest extends TestCase
{
    public function test_grouped_report_uses_current_revisions_and_exact_decimal_units_in_strict_mysql(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('Requires explicit local MySQL opt-in.');
        }
        $database = DisposableMysqlDatabase::create();
        try {
            $database->activate();
            $database->migrate();
            $role = Role::create(['name' => 'admin']);
            $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120009094']);
            $productRole = DB::table('product_roles')->insertGetId(['name' => 'Producto sintético']);
            $product = Product::forceCreate(['name' => 'Nombre físico', 'catalog_name' => 'Nombre actual del catálogo', 'description' => 'Datos sintéticos', 'sku' => 'REPORT-MYSQL-1', 'unit' => 'pza', 'product_role_id' => $productRole, 'inventory_pack_size' => 12]);
            $sale = DB::table('sales')->insertGetId(['client_name' => 'Cliente sintético', 'client_email' => '', 'client_phone' => '', 'date' => '2026-12-24', 'status' => 'completed', 'edit_revision' => 1]);
            foreach ([[0, 'unit', '999.000', 1, '999.00'], [1, 'package', '2.000', 12, '2.00'], [1, 'unit', '1.250', 1, '1.25']] as [$revision, $tier, $quantity, $units, $amount]) {
                DB::table('operational_sale_items')->insert(['sale_id' => $sale, 'product_id' => $product->id, 'product_name' => 'Nombre anterior', 'unit' => 'pza', 'quantity' => $quantity, 'unit_price' => '1.00', 'subtotal' => $amount, 'presentation_units' => $units, 'inventory_pack_size' => 12, 'price_tier' => $tier, 'sale_revision' => $revision]);
            }
            $report = app(ProductSalesReport::class)->read($actor, ['q' => 'REPORT-MYSQL', 'sort' => 'most']);
            $this->assertSame(1, $report['summary']['products']);
            $this->assertSame(1, $report['summary']['sales']);
            $this->assertSame(325, $report['summary']['line_amount_cents']);
            $this->assertSame(25250, $report['rows']->items()[0]['equivalent_milli']);
            $this->assertSame('Nombre actual del catálogo', $report['rows']->items()[0]['name']);
            $detail = app(ProductSalesReport::class)->read($actor, ['view' => 'detail']);
            $this->assertSame(2, $detail['rows']->total());
            $this->assertSame(325, $detail['summary']['line_amount_cents']);
            $this->assertSame(3, DB::table('operational_sale_items')->count());
        } finally {
            $database->drop();
        }
    }
}
