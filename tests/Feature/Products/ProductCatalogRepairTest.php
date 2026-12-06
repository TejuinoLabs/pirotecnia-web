<?php

namespace Tests\Feature\Products;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Products\ProductCatalogBackup;
use App\Services\Products\ProductCsvExport;
use App\Services\Products\ProductCsvFormat;
use App\Services\Products\ProductCsvService;
use App\Services\Products\ProductImportRepair;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductCatalogRepairTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $file;

    private array $ids = [];

    private int $location;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3121234567']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin, 'api');
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Almacén de prueba', 'code' => 'REPAIR', 'type' => 'warehouse']);
        $this->file = $this->tmp('.csv');
        $out = fopen($this->file, 'wb');
        fputcsv($out, ProductCsvFormat::HEADERS, ',', '"', '');
        foreach ([['abejorro', 'Abejorro', 'c/12', 250], ['abejorro', 'Abejorro', 'c/u', 25], ['abejita', 'Abejita', 'c/25', 95], ['abejita', 'Abejita', 'c/u', 5]] as $n => $v) {
            [$handle,$name,$unit,$price] = $v;
            $ref = str_pad((string) ($n + 1), 5, '0', STR_PAD_LEFT);
            $p = new Product;
            $p->forceFill(['name' => $name.' · '.$unit, 'product_role_id' => 1, 'description' => 'Descripción existente', 'unit' => $unit, 'sku' => $ref, 'tracks_inventory' => true, 'is_sellable' => true, 'requires_document_review' => false, 'sale_price' => $price, 'purchase_cost' => 8])->save();
            $this->ids[] = $p->id;
            DB::table('product_csv_variants')->insert(['product_id' => $p->id, 'reference' => $ref, 'handle' => $handle, 'base_name' => $name, 'sold_by_weight' => false, 'options' => json_encode([['name' => 'Presentación', 'value' => $unit]]), 'barcode' => '00'.$ref, 'position' => $n, 'created_at' => now(), 'updated_at' => now()]);
            $r = array_fill(0, 21, '');
            $r[0] = $handle;
            $r[1] = $ref;
            if ($n % 2 === 0) {
                $r[2] = $name;
                $r[5] = 'N';
                $r[6] = 'Presentación';
                $r[16] = 'Y';
            }$r[7] = $unit;
            $r[12] = '8.00';
            $r[13] = '00'.$ref;
            $r[17] = 'Y';
            $r[18] = (string) $price;
            fputcsv($out, $r, ',', '"', '');
        }fclose($out);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
            @unlink($f.'.manifest.json');
        }parent::tearDown();
    }

    private function tmp(string $suffix): string
    {
        $p = sys_get_temp_dir().'/catalog-'.Str::uuid().$suffix;
        $this->files[] = $p;

        return $p;
    }

    private function service(): ProductImportRepair
    {
        return app(ProductImportRepair::class);
    }

    private function repair(): array
    {
        $plan = $this->service()->diagnose($this->file);
        $backup = $this->tmp('.json.gz');
        app(ProductCatalogBackup::class)->create($this->file, $backup);

        return $this->service()->apply($this->file, $this->admin, $plan['expected_hash'], $backup.'.manifest.json', 'Consolidación revisada');
    }

    private function databaseHash(): string
    {
        $rows = [];
        foreach (Schema::getTables() as $t) {
            $rows[$t['name']] = DB::table($t['name'])->get()->toArray();
        }

        return hash('sha256', json_encode($rows));
    }

    public function test_dry_run_and_default_command_do_not_modify_any_record(): void
    {
        $before = $this->databaseHash();
        $plan = $this->service()->diagnose($this->file);
        $this->assertSame(2, $plan['main_products']);
        $this->assertSame(4, $plan['presentations']);
        $this->assertSame(2, $plan['redundant_catalog_records']);
        $this->assertSame([], $plan['conflicts']);
        $this->assertSame($before, $this->databaseHash());
        $report = $this->tmp('.json');
        $this->artisan('inventory:repair-import', ['--file' => $this->file, '--report' => $report])->assertExitCode(0);
        $this->assertSame($before, $this->databaseHash());
    }

    public function test_existing_duplicates_are_consolidated_with_permanent_mapping_and_independent_stock_ids(): void
    {
        $r = $this->repair();
        $this->assertDatabaseCount('products', 4);
        $this->assertSame(2, DB::table('products')->whereNull('catalog_parent_id')->count());
        $this->assertDatabaseCount('product_presentations', 4);
        $this->assertDatabaseCount('product_catalog_mappings', 4);
        $this->assertTrue($r['operations_unchanged']);
        $this->assertDatabaseHas('products', ['id' => $this->ids[1], 'catalog_parent_id' => $this->ids[0], 'active' => true]);
        $this->assertDatabaseHas('product_presentations', ['sku' => '00002', 'product_id' => $this->ids[0], 'inventory_product_id' => $this->ids[1], 'price' => 25, 'multiplier_to_base' => 1, 'equivalence_verified' => false]);
    }

    public function test_repair_preserves_balances_and_movements_without_summing_units(): void
    {
        foreach ([$this->ids[0] => 7, $this->ids[1] => 3] as $id => $q) {
            app(InventoryMovementService::class)->record($id, $q, null, $this->location, 'adjustment_in', $this->admin->id, 'Existencia previa');
        }$balances = DB::table('inventory_balances')->orderBy('id')->get()->toArray();
        $moves = DB::table('inventory_movements')->orderBy('id')->get()->toArray();
        $this->repair();
        $this->assertEquals($balances, DB::table('inventory_balances')->orderBy('id')->get()->toArray());
        $this->assertEquals($moves, DB::table('inventory_movements')->orderBy('id')->get()->toArray());
    }

    public function test_sales_and_receipts_remain_byte_for_byte_unchanged_after_repair(): void
    {
        DB::table('authorization_scopes')->insert(['user_id' => $this->admin->id, 'kind' => 'sale_location', 'resource_id' => $this->location]);
        $sale = $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente previo', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $this->ids[1], 'quantity' => '2']]])->assertCreated()->json('data.sale.id');
        $before = DB::table('sales')->where('id', $sale)->first();
        $items = DB::table('operational_sale_items')->get()->toArray();
        $receipt = DB::table('cashier_receipts')->get()->toArray();
        $this->repair();
        $this->assertEquals($before, DB::table('sales')->where('id', $sale)->first());
        $this->assertEquals($items, DB::table('operational_sale_items')->get()->toArray());
        $this->assertEquals($receipt, DB::table('cashier_receipts')->get()->toArray());
    }

    public function test_plan_changes_are_detected_and_apply_is_atomic(): void
    {
        $plan = $this->service()->diagnose($this->file);
        $backup = $this->tmp('.gz');
        app(ProductCatalogBackup::class)->create($this->file, $backup);
        Product::whereKey($this->ids[1])->update(['sale_price' => 26]);
        try {
            $this->service()->apply($this->file, $this->admin, $plan['expected_hash'], $backup.'.manifest.json', 'Revisión');
            $this->fail('Expected stale plan');
        } catch (\App\Services\Inventory\InventoryException $e) {
            $this->assertSame('CATALOG_REPAIR_STALE', $e->errorCode);
        } $this->assertDatabaseCount('product_catalog_repairs', 0);
        $this->assertDatabaseCount('product_presentations', 0);
    }

    public function test_repeated_repair_is_idempotent_and_reversion_preserves_ids(): void
    {
        $r = $this->repair();
        $plan = $this->service()->diagnose($this->file);
        $backup = $this->tmp('.gz');
        app(ProductCatalogBackup::class)->create($this->file, $backup);
        $again = $this->service()->apply($this->file, $this->admin, $plan['expected_hash'], $backup.'.manifest.json', 'Repetición');
        $this->assertTrue($again['replayed']);
        $this->assertDatabaseCount('product_catalog_repairs', 1);
        $this->assertDatabaseCount('product_presentations', 4);
        $this->service()->revert($r['repair_id'], $this->file, $this->admin, $r['after_hash'], 'Reversión revisada');
        $this->assertSame(4, DB::table('products')->whereNull('catalog_parent_id')->count());
        $this->assertDatabaseCount('product_presentations', 4);
        $this->assertSame(4, DB::table('product_catalog_mappings')->where('active', false)->count());
    }

    public function test_import_after_repair_is_idempotent_updates_only_presentation_price_and_preserves_blank_fields(): void
    {
        $this->repair();
        $csv = app(ProductCsvService::class);
        $preview = $csv->preview($this->admin, $this->file, ['product_role_id' => 1, 'apply_stock' => false]);
        $this->assertTrue($preview['valid']);
        $csv->confirm($this->admin, $preview['id']);
        $this->assertDatabaseCount('products', 4);
        $this->assertDatabaseCount('product_presentations', 4);
        $this->assertDatabaseHas('products', ['id' => $this->ids[0], 'description' => 'Descripción existente']);
        $rows = file($this->file);
        $rows[2] = str_replace(',25', ',27', $rows[2]);
        file_put_contents($this->file, implode('', $rows));
        $preview = $csv->preview($this->admin, $this->file, ['product_role_id' => 1]);
        $csv->confirm($this->admin, $preview['id']);
        $this->assertDatabaseHas('product_presentations', ['sku' => '00002', 'price' => 27]);
    }

    public function test_legacy_import_must_be_repaired_before_reimport_and_conflicting_refs_are_rejected(): void
    {
        $p = app(ProductCsvService::class)->preview($this->admin, $this->file, ['product_role_id' => 1]);
        $this->assertFalse($p['valid']);
        $this->assertSame('CATALOG_REPAIR_REQUIRED', $p['errors'][0]['code']);
        $this->assertSame(2, $p['repair_required']['groups']);
        $this->assertSame(1, $p['error_count']);
        DB::table('product_csv_variants')->where('product_id', $this->ids[1])->update(['handle' => 'otro']);
        $this->assertNotEmpty($this->service()->diagnose($this->file)['conflicts']);
    }

    public function test_pos_has_one_card_per_main_and_can_search_and_sell_the_exact_reference(): void
    {
        $this->repair();
        $r = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->assertJsonCount(2, 'data.products.data')->json('data.products.data');
        $a = collect($r)->firstWhere('name', 'Abejorro');
        $this->assertCount(8, $a['price_options']);
        $this->assertCount(2, collect($a['price_options'])->where('price_tier','unit'));
        $p = collect($a['price_options'])->firstWhere('reference', '00002');
        $this->assertSame($this->ids[1], $p['product_id']);
        $this->assertEquals('25.00', $p['unit_price']);
        $this->getJson('/api/cashier/context?q=00002&location_id='.$this->location)->assertOk()->assertJsonCount(1, 'data.products.data');
        $this->getJson('/api/cashier/context?q=0000002&location_id='.$this->location)->assertOk()->assertJsonCount(1, 'data.products.data');
        $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente posterior', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $p['product_id'], 'presentation_id' => $p['presentation_id'], 'quantity' => '1']]])->assertCreated()->assertJsonPath('data.receipt.amount_cents', 2500)->assertJsonPath('data.items.0.presentation_id', $p['presentation_id']);
    }

    public function test_export_and_reimport_preserve_refs_prices_and_counts(): void
    {
        $this->repair();
        $rows = app(ProductCsvExport::class)->rows($this->admin);
        $out = $this->tmp('.csv');
        $f = fopen($out, 'wb');
        fputcsv($f, ProductCsvFormat::HEADERS, ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($f, $r, ',', '"', '');
        }fclose($f);
        $csv = app(ProductCsvService::class);
        $preview = $csv->preview($this->admin, $out, ['product_role_id' => 1]);
        $this->assertTrue($preview['valid'], json_encode($preview['errors']));
        $csv->confirm($this->admin, $preview['id']);
        $this->assertDatabaseCount('product_presentations', 4);
        $this->assertSame(2, DB::table('products')->whereNull('catalog_parent_id')->count());
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_fresh_import_creates_one_main_per_handle_even_when_names_match_old_products(): void
    {
        $lines = [];
        $f = fopen($this->file, 'rb');
        $header = fgetcsv($f, 0, ',', '"', '');
        while (($r = fgetcsv($f, 0, ',', '"', '')) !== false) {
            $r[0] = 'new-'.$r[0];
            $r[1] = 'NEW-'.$r[1];
            $lines[] = $r;
        }fclose($f);
        $out = $this->tmp('.csv');
        $f = fopen($out, 'wb');
        fputcsv($f, $header, ',', '"', '');
        foreach ($lines as $r) {
            fputcsv($f, $r, ',', '"', '');
        }fclose($f);
        $csv = app(ProductCsvService::class);
        $p = $csv->preview($this->admin, $out, ['product_role_id' => 1]);
        $this->assertTrue($p['valid']);
        $r = $csv->confirm($this->admin, $p['id']);
        $this->assertSame(2, $r['main_products']);
        $this->assertSame(2, DB::table('products')->where('catalog_handle', 'like', 'new-%')->count());
        $this->assertDatabaseCount('products', 8);
        $p = $csv->preview($this->admin, $out, ['product_role_id' => 1]);
        $csv->confirm($this->admin, $p['id']);
        $this->assertDatabaseCount('products', 8);
        $this->assertDatabaseCount('product_presentations', 4);
    }

    public function test_missing_presentation_is_not_deleted_by_a_partial_reimport(): void
    {
        $this->repair();
        $lines = file($this->file);
        array_splice($lines, 2, 1);
        file_put_contents($this->file, implode('', $lines));
        $csv = app(ProductCsvService::class);
        $p = $csv->preview($this->admin, $this->file, ['product_role_id' => 1]);
        $this->assertTrue($p['valid']);
        $csv->confirm($this->admin, $p['id']);
        $this->assertDatabaseHas('product_presentations', ['sku' => '00002', 'is_active' => true]);
        $this->assertDatabaseCount('product_presentations', 4);
    }

    public function test_reservations_and_event_requirements_are_not_reallocated_or_duplicated(): void
    {
        app(InventoryMovementService::class)->record($this->ids[1], 10, null, $this->location, 'adjustment_in', $this->admin->id, 'Saldo previo');
        $event = \App\Models\Event::create(['date' => now()->toDateString(), 'client_name' => 'Evento anterior', 'phone' => '3120000000', 'event_address' => 'Lugar de prueba', 'event_date' => now()->addDays(3)]);
        $event->products()->attach($this->ids[1], ['quantity' => 6, 'price' => 0]);
        app(\App\Services\Inventory\InventorySupplyService::class)->synchronize($event, $this->admin->id, $this->location);
        $before = [];
        foreach (['event_requirements', 'requirement_allocations', 'inventory_reservations', 'productables'] as $t) {
            $before[$t] = DB::table($t)->get()->toArray();
        }$this->repair();
        foreach ($before as $t => $rows) {
            $this->assertEquals($rows, DB::table($t)->get()->toArray());
        }$this->assertDatabaseHas('products', ['id' => $this->ids[1], 'active' => true]);
    }

    public function test_commercial_custody_ledger_payments_and_stock_remain_unchanged(): void
    {
        app(InventoryMovementService::class)->record($this->ids[1], 20, null, $this->location, 'adjustment_in', $this->admin->id, 'Stock para cuenta');
        $member = User::factory()->create(['role_id' => 1, 'phone' => '3128882222']);
        $account = $this->postJson('/api/commercial/accounts', ['name' => 'Cuenta anterior', 'type' => 'stand', 'mode' => 'consignment', 'principal_id' => $member->id, 'active' => true, 'authorization' => 'approved'])->assertCreated()->json('data.id');
        $base = '/api/commercial/accounts/'.$account;
        $proposal = ['type' => 'delivery', 'date' => now()->toDateString(), 'currency' => 'MXN', 'amount' => null, 'method' => null, 'reference' => null, 'notes' => 'Entrega previa', 'location_id' => $this->location, 'related_id' => null, 'document_reviewed' => false, 'duplicate_reviewed' => false, 'items' => [['product_id' => $this->ids[1], 'quantity' => '5', 'unit_price' => '25.00', 'unit' => 'c/u']]];
        $op = $this->postJson($base.'/operations', ['request_id' => (string) Str::uuid()])->assertCreated()->json('data');
        $op = $this->putJson($base.'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $proposal])->assertOk()->json('data');
        $op = $this->postJson($base.'/operations/'.$op['id'].'/submit', ['version' => $op['version']])->assertOk()->json('data');
        $this->postJson($base.'/operations/'.$op['id'].'/confirm', ['version' => $op['version']])->assertOk();
        $before = [];
        foreach (Schema::getTables() as $table) {
            if (str_starts_with($table['name'], 'commercial_')) {
                $before[$table['name']] = DB::table($table['name'])->get()->toArray();
            }
        }$this->repair();
        foreach ($before as $t => $rows) {
            $this->assertEquals($rows, DB::table($t)->get()->toArray());
        }
    }

    public function test_backup_is_verifiable_and_corruption_prevents_application(): void
    {
        $p = $this->service()->diagnose($this->file);
        $backup = $this->tmp('.gz');
        app(ProductCatalogBackup::class)->create($this->file, $backup);
        file_put_contents($backup, 'invalid');
        $this->expectException(\App\Services\Inventory\InventoryException::class);
        $this->service()->apply($this->file, $this->admin, $p['expected_hash'], $backup.'.manifest.json', 'Revisión');
    }

    public function test_error_mid_repair_rolls_back_all_catalog_changes(): void
    {
        $p = $this->service()->diagnose($this->file);
        $backup = $this->tmp('.gz');
        app(ProductCatalogBackup::class)->create($this->file, $backup);
        $before = $this->databaseHash();
        $this->app->instance(\App\Services\Products\ProductCatalogGrouping::class, new class extends \App\Services\Products\ProductCatalogGrouping
        {
            public function attach(array $items, array $ids, ?string $repairId = null): array
            {
                $r = parent::attach($items, $ids, $repairId);
                throw new \RuntimeException('Injected failure');
            }
        });
        try {
            $this->service()->apply($this->file, $this->admin, $p['expected_hash'], $backup.'.manifest.json', 'Prueba de reversión');
            $this->fail('Expected failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('Injected failure', $e->getMessage());
        }$this->assertSame($before, $this->databaseHash());
    }

    public function test_editing_and_disabling_one_presentation_preserves_siblings_and_checks_parent_ownership(): void
    {
        $this->repair();
        $p = DB::table('product_presentations')->where('sku', '00002')->first();
        $this->putJson('/api/products/'.$this->ids[0].'/presentations/'.$p->id, ['name' => 'c/u', 'sku' => '00002', 'barcode' => '0000002', 'price' => '30.00', 'cost' => '8.00', 'unit' => 'c/u', 'is_active' => false])->assertOk();
        $this->assertDatabaseHas('product_presentations', ['sku' => '00001', 'price' => 250, 'is_active' => true]);
        $this->assertDatabaseHas('product_presentations', ['sku' => '00002', 'price' => 30, 'is_active' => false]);
        $this->putJson('/api/products/'.$this->ids[2].'/presentations/'.$p->id, ['name' => 'c/u', 'sku' => '00002', 'unit' => 'c/u', 'is_active' => true])->assertNotFound();
    }

    public function test_a_changed_source_file_or_new_sale_after_diagnosis_cannot_be_applied_as_the_reviewed_plan(): void
    {
        $p = $this->service()->diagnose($this->file);
        $backup = $this->tmp('.gz');
        app(ProductCatalogBackup::class)->create($this->file, $backup);
        file_put_contents($this->file, file_get_contents($this->file).'
');
        $this->expectException(\App\Services\Inventory\InventoryException::class);
        $this->service()->apply($this->file, $this->admin, $p['expected_hash'], $backup.'.manifest.json', 'Plan previo');
    }

    public function test_reversion_does_not_hide_or_disable_the_original_stock_catalog(): void
    {
        $r = $this->repair();
        $this->service()->revert($r['repair_id'], $this->file, $this->admin, $r['after_hash'], 'Reversión de metadatos');
        $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->assertJsonCount(4, 'data.products.data');
        $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Venta tras reversión', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $this->ids[1], 'quantity' => '1']]])->assertCreated();
    }

    public function test_a_sale_after_the_reviewed_backup_invalidates_the_repair_plan(): void
    {
        $plan = $this->service()->diagnose($this->file);
        $backup = $this->tmp('.gz');
        app(ProductCatalogBackup::class)->create($this->file, $backup);
        $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Venta concurrente', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $this->ids[1], 'quantity' => '1']]])->assertCreated();
        try {
            $this->service()->apply($this->file, $this->admin, $plan['expected_hash'], $backup.'.manifest.json', 'Plan anterior');
            $this->fail('Expected stale plan');
        } catch (\App\Services\Inventory\InventoryException $e) {
            $this->assertSame('CATALOG_REPAIR_STALE', $e->errorCode);
        }
        $this->assertDatabaseCount('product_catalog_repairs', 0);
        $this->assertDatabaseCount('cashier_receipts', 1);
    }

    public function test_export_keeps_one_handle_when_presentations_have_different_inventory_flags(): void
    {
        $this->repair();
        DB::table('products')->where('id', $this->ids[1])->update(['tracks_inventory' => false]);
        DB::table('product_csv_variants')->where('product_id', $this->ids[1])->update(['sold_by_weight' => true]);
        $rows = app(ProductCsvExport::class)->rows($this->admin);
        $this->assertCount(2, array_unique(array_column($rows, 0)));
    }

    public function test_repair_after_revert_reuses_ids_and_can_be_reverted_again(): void
    {
        $first = $this->repair();
        $this->service()->revert($first['repair_id'], $this->file, $this->admin, $first['after_hash'], 'Primera reversión');
        $second = $this->repair();
        $this->assertDatabaseCount('product_presentations', 4);
        $this->service()->revert($second['repair_id'], $this->file, $this->admin, $second['after_hash'], 'Segunda reversión');
        $this->assertSame(4, DB::table('product_catalog_mappings')->where('active', false)->count());
    }

    public function test_backup_only_reads_the_current_database_schema(): void
    {
        DB::statement("ATTACH DATABASE ':memory:' AS unrelated");
        // The test connection closes after rollback; SQLite cannot detach during RefreshDatabase's transaction.
        DB::statement('CREATE TABLE unrelated.private_records (id INTEGER PRIMARY KEY, secret TEXT)');
        $backup = $this->tmp('.gz');
        $manifest = app(ProductCatalogBackup::class)->create($this->file, $backup);
        $this->assertArrayNotHasKey('private_records', $manifest['tables']);
        $this->assertArrayHasKey('products', $manifest['tables']);
    }

    public function test_admin_can_add_a_presentation_under_the_same_main_and_read_its_history(): void
    {
        $this->repair();
        $data = $this->postJson('/api/products/'.$this->ids[0].'/presentations', ['name' => 'Caja especial', 'sku' => 'NEW-REF', 'barcode' => '0123456789', 'price' => '300.00', 'cost' => '120.00', 'unit' => 'caja', 'is_active' => true, 'tracks_inventory' => true])->assertOk()->json();
        $presentation = DB::table('product_presentations')->where('sku', 'NEW-REF')->first();
        $this->assertNotNull($presentation);
        $this->assertEquals($this->ids[0], $presentation->product_id);
        $this->assertDatabaseHas('products', ['id' => $presentation->inventory_product_id, 'catalog_parent_id' => $this->ids[0]]);
        $this->assertSame(2, DB::table('products')->whereNull('catalog_parent_id')->count());
        $this->getJson('/api/products/'.$this->ids[0].'/presentations/'.$presentation->id.'/history')->assertOk();
    }

    public function test_an_old_renamed_reference_cannot_be_imported_as_a_new_product(): void
    {
        $this->repair();
        $p = DB::table('product_presentations')->where('sku', '00002')->first();
        $this->putJson('/api/products/'.$this->ids[0].'/presentations/'.$p->id, ['name' => 'c/u', 'sku' => 'RENAMED', 'unit' => 'c/u', 'is_active' => true])->assertOk();
        $preview = app(ProductCsvService::class)->preview($this->admin, $this->file, ['product_role_id' => 1]);
        $this->assertFalse($preview['valid']);
        $this->assertStringContainsString('mapeo histórico', json_encode($preview['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertDatabaseHas('product_presentations', ['sku' => 'RENAMED', 'price' => 25, 'cost' => 8]);
    }

    public function test_explicit_review_of_one_reference_matches_its_pos_option_without_changing_its_sibling(): void
    {
        DB::table('products')->whereIn('id', $this->ids)->update(['requires_document_review' => true]);
        $this->repair();
        $presentation = DB::table('product_presentations')->where('sku', '00002')->first();
        $price = Product::findOrFail($this->ids[1])->sale_price;
        $this->putJson('/api/products/catalog/'.$presentation->inventory_product_id, ['requires_document_review' => false])->assertOk();
        $cards = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->json('data.products.data');
        $card = collect($cards)->firstWhere('id', $this->ids[0]);
        $this->assertTrue($card['can_sell']);
        $this->assertSame(['c/12', 'c/u'], collect($card['price_options'])->pluck('presentation_name')->unique()->values()->all());
        $reviewed = collect($card['price_options'])->where('product_id', $this->ids[1]);
        $this->assertCount(4, $reviewed);
        foreach ($reviewed as $option) {
            $this->assertArrayNotHasKey('requires_document_review', $option);
            $this->assertTrue($option['can_sell']);
            $this->assertStringNotContainsString('c/u · c/u', $option['presentation']);
        }
        $this->assertTrue(collect($card['price_options'])->firstWhere('product_id', $this->ids[0])['can_sell']);
        $this->assertEquals($price, Product::findOrFail($this->ids[1])->sale_price);
        $this->assertDatabaseCount('inventory_movements', 0);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'inventory.capture.regulated']);
        $this->putJson('/api/products/catalog/'.$this->ids[0], ['requires_document_review' => false])->assertForbidden();
        $this->assertDatabaseHas('products', ['id' => $this->ids[0], 'requires_document_review' => true]);
    }

    public function test_document_review_is_explicit_per_presentation_and_reimport_does_not_reset_it(): void
    {
        DB::table('products')->whereIn('id', $this->ids)->update(['requires_document_review' => true]);
        $this->repair();
        $this->assertSame(4, DB::table('products')->where('requires_document_review', true)->count());
        $p = DB::table('product_presentations')->where('sku', '00002')->first();
        $this->putJson('/api/products/'.$this->ids[0].'/presentations/'.$p->id, ['name' => 'c/u', 'sku' => '00002', 'unit' => 'c/u', 'is_active' => true, 'requires_document_review' => false])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $this->ids[1], 'requires_document_review' => false]);
        $this->assertDatabaseHas('products', ['id' => $this->ids[0], 'requires_document_review' => true]);
        $csv = app(ProductCsvService::class);
        $preview = $csv->preview($this->admin, $this->file, ['product_role_id' => 1]);
        $this->assertTrue($preview['valid']);
        $csv->confirm($this->admin, $preview['id']);
        $this->assertDatabaseHas('products', ['id' => $this->ids[1], 'requires_document_review' => false]);
        $this->assertDatabaseHas('products', ['id' => $this->ids[0], 'requires_document_review' => true]);
    }
}
