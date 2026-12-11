<?php

namespace Tests\Feature\Products;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Products\ProductCsvFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductCsvTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $location;

    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['name' => 'admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3120001000']);
        $this->actingAs($this->admin, 'api');
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Almacén de CSV', 'code' => 'CSV', 'type' => 'warehouse']);
    }

    private function row(array $changes = []): array
    {
        return array_replace(array_fill_keys(ProductCsvFormat::HEADERS, ''), ['Handle' => 'Artículo', 'REF' => '00100', 'Nombre' => 'Artículo', 'Vendido por peso' => 'N', 'Seguir el Inventario' => 'N', 'Disponibles para la venta [Pirotecnia San Rafael]' => 'Y', 'Coste' => '0.00', 'Precio [Pirotecnia San Rafael]' => '25.50'], $changes);
    }

    private function csv(array $rows): string
    {
        $file = fopen('php://temp', 'w+');
        fputcsv($file, ProductCsvFormat::HEADERS, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($file, array_values($row), ',', '"', '');
        }rewind($file);
        $text = stream_get_contents($file);
        fclose($file);

        return $text;
    }

    private function preview(array $rows, array $options = []): array
    {
        return $this->postJson('/api/products/csv/preview', ['file' => UploadedFile::fake()->createWithContent('items.csv', $this->csv($rows)), 'product_role_id' => 1] + $options)->assertOk()->json('data');
    }

    private function confirm(string $id)
    {
        return $this->postJson('/api/products/csv/imports/'.$id.'/confirm');
    }

    public function test_csv_rejects_replacement_characters_and_preserves_valid_spanish(): void
    {
        $bad = $this->preview([$this->row(['Nombre' => "Ca\u{FFFD}on"])]);
        $this->assertFalse($bad['valid']);
        $this->assertStringContainsString('caracteres de reemplazo', json_encode($bad, JSON_UNESCAPED_UNICODE));
        $good = $this->preview([$this->row(['Nombre' => 'Cañón de celebración'])]);
        $this->assertTrue($good['valid']);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_preview_inherits_group_data_and_does_not_write_catalog_or_stock(): void
    {
        $a = $this->row(['Opción 1 nombre' => 'Presentación', 'Opción 1 valor' => 'c/25']);
        $b = $this->row(['REF' => '00101', 'Nombre' => '', 'Vendido por peso' => '', 'Seguir el Inventario' => '', 'Opción 1 valor' => 'c/u']);
        $preview = $this->preview([$a, $b]);
        $this->assertTrue($preview['valid']);
        $this->assertSame(2, $preview['summary']['variants']);
        $this->assertSame(1, $preview['summary']['groups']);
        $this->assertSame('Artículo · c/u', $preview['rows'][1]['name']);
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->confirm($preview['id'])->assertOk()->assertJsonPath('data.created', 2);
        $this->assertDatabaseHas('products', ['sku' => '00100', 'name' => 'Artículo · c/25', 'unit' => 'c/25', 'sale_price' => '25.50', 'tracks_inventory' => false, 'requires_document_review' => true]);
        $this->assertDatabaseHas('product_csv_variants', ['reference' => '00101', 'base_name' => 'Artículo']);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_repeating_confirmation_and_reimport_update_by_ref_without_duplicates(): void
    {
        $preview = $this->preview([$this->row()]);
        $this->confirm($preview['id'])->assertOk()->assertJsonPath('data.created', 1);
        $this->confirm($preview['id'])->assertOk()->assertJsonPath('data.created', 1);
        $this->assertDatabaseCount('products', 1);
        $new = $this->preview([$this->row(['Precio [Pirotecnia San Rafael]' => '99.25'])]);
        $this->assertSame(1, $new['summary']['updates']);
        $this->confirm($new['id'])->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseHas('products', ['sku' => '00100', 'sale_price' => '99.25']);
    }

    public function test_stock_requires_explicit_choice_and_blank_stock_preserves_balance(): void
    {
        $row = $this->row(['Seguir el Inventario' => 'Y', 'En inventario [Pirotecnia San Rafael]' => '10.125', 'Existencias bajas [Pirotecnia San Rafael]' => '3']);
        $p = $this->preview([$row], ['location_id' => $this->location, 'apply_stock' => true]);
        $this->confirm($p['id'])->assertOk();
        $product = Product::where('sku', '00100')->firstOrFail();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $product->id, 'quantity' => 10.125]);
        $this->assertDatabaseHas('inventory_stock_policies', ['product_id' => $product->id, 'minimum_stock' => 3]);
        $p = $this->preview([$this->row(['Seguir el Inventario' => 'Y', 'Precio [Pirotecnia San Rafael]' => '40.00'])], ['location_id' => $this->location, 'apply_stock' => true]);
        $this->confirm($p['id'])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $product->id, 'quantity' => 10.125]);
        $this->assertDatabaseCount('inventory_movements', 1);
        $row['En inventario [Pirotecnia San Rafael]'] = '0';
        $p = $this->preview([$row], ['location_id' => $this->location, 'apply_stock' => false]);
        $this->confirm($p['id'])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $product->id, 'quantity' => 10.125]);
    }

    public function test_explicit_zero_stock_is_audited_once_and_stale_stock_rolls_back_catalog(): void
    {
        $row = $this->row(['Seguir el Inventario' => 'Y', 'En inventario [Pirotecnia San Rafael]' => '10']);
        $p = $this->preview([$row], ['location_id' => $this->location, 'apply_stock' => true]);
        $this->confirm($p['id'])->assertOk();
        $product = Product::where('sku', '00100')->firstOrFail();
        $row['En inventario [Pirotecnia San Rafael]'] = '0';
        $row['Precio [Pirotecnia San Rafael]'] = '999.00';
        $stale = $this->preview([$row], ['location_id' => $this->location, 'apply_stock' => true]);
        app(InventoryMovementService::class)->record($product->id, 1, null, $this->location, 'adjustment_in', $this->admin->id, 'Otra recepción física');
        $this->confirm($stale['id'])->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'sale_price' => '25.50']);
        $fresh = $this->preview([$row], ['location_id' => $this->location, 'apply_stock' => true]);
        $this->confirm($fresh['id'])->assertOk();
        $this->confirm($fresh['id'])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['quantity' => 0]);
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_invalid_rows_report_errors_and_import_nothing(): void
    {
        foreach ([
            [$this->row(['Precio [Pirotecnia San Rafael]' => '-1'])],
            [$this->row(), $this->row()],
            [$this->row(['Seguir el Inventario' => 'maybe'])],
            [$this->row(['En inventario [Pirotecnia San Rafael]' => '1,000'])],
            [$this->row(['REF del componente' => 'unknown', 'Cantidad del componente' => '2'])],
        ] as $rows) {
            $p = $this->preview($rows);
            $this->assertFalse($p['valid']);
            $this->assertNull($p['id']);
            $this->assertNotEmpty($p['errors']);
        }
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_csv_imports', 0);
    }

    public function test_export_has_exact_headers_and_round_trips_variants_barcodes_and_weight(): void
    {
        $a = $this->row(['Handle' => 'Peso', 'Nombre' => 'Producto pesado', 'Vendido por peso' => 'Y', 'Categoria' => 'Categoría ácida', 'Descripción' => "Texto, con comillas \"y acento\"\notra línea", 'Opción 1 nombre' => 'Presentación', 'Opción 1 valor' => 'Granel', 'Codigo de barras' => '000001234']);
        $b = $this->row(['Handle' => 'Peso', 'REF' => '00101', 'Nombre' => '', 'Vendido por peso' => '', 'Seguir el Inventario' => '', 'Opción 1 valor' => 'Bolsa', 'Precio [Pirotecnia San Rafael]' => '50.00']);
        $p = $this->preview([$a, $b]);
        $this->confirm($p['id'])->assertOk();
        $out = $this->get('/api/products/csv/export')->assertOk()->streamedContent();
        $file = fopen('php://temp', 'w+');
        fwrite($file, preg_replace('/^\xEF\xBB\xBF/', '', $out));
        rewind($file);
        $this->assertSame(ProductCsvFormat::HEADERS, fgetcsv($file, 0, ',', '"', ''));
        $row = fgetcsv($file, 0, ',', '"', '');
        $this->assertSame('000001234', $row[13]);
        $this->assertSame('Y', $row[5]);
        fclose($file);
        $p = $this->postJson('/api/products/csv/preview', ['file' => UploadedFile::fake()->createWithContent('roundtrip.csv', $out), 'product_role_id' => 1])->assertOk()->json('data');
        $this->assertTrue($p['valid']);
        $this->confirm($p['id'])->assertOk()->assertJsonPath('data.updated', 2);
        $this->assertDatabaseCount('products', 2);
    }

    public function test_export_assigns_durable_identity_without_changing_sku_and_can_reimport_it(): void
    {
        $legacy = app(ProductCatalogService::class)->save(['name' => 'Sin REF', 'product_role_id' => 1, 'unit' => 'pz', 'sale_price' => '10.00'], $this->admin->id);
        // This export regression covers historical rows without a reference.
        DB::table('products')->where('id', $legacy['id'])->update(['sku' => null]);
        $first = $this->get('/api/products/csv/export')->assertOk()->streamedContent();
        $second = $this->get('/api/products/csv/export')->assertOk()->streamedContent();
        $this->assertSame($first, $second);
        $this->assertDatabaseHas('products', ['name' => 'Sin REF', 'sku' => null]);
        $p = $this->postJson('/api/products/csv/preview', ['file' => UploadedFile::fake()->createWithContent('items.csv', $first), 'product_role_id' => 1])->assertOk()->json('data');
        $this->assertSame(1, $p['summary']['updates']);
        $this->confirm($p['id'])->assertOk();
        $this->assertDatabaseCount('products', 1);
    }

    public function test_catalog_changes_after_preview_are_not_overwritten(): void
    {
        $p = $this->preview([$this->row()]);
        $this->confirm($p['id'])->assertOk();
        $next = $this->preview([$this->row(['Precio [Pirotecnia San Rafael]' => '999.00'])]);
        Product::where('sku', '00100')->update(['sale_price' => 35]);
        $this->confirm($next['id'])->assertConflict()->assertJsonPath('code', 'CSV_PREVIEW_STALE');
        $this->assertDatabaseHas('products', ['sale_price' => 35]);
    }

    public function test_components_resolve_forward_refs_round_trip_and_reject_cycles(): void
    {
        $parent = $this->row(['REF' => 'KIT', 'REF del componente' => 'PART', 'Cantidad del componente' => '2']);
        $part = $this->row(['REF' => 'PART', 'Handle' => 'Parte', 'Nombre' => 'Parte']);
        $p = $this->preview([$parent, $part]);
        $this->assertTrue($p['valid']);
        $this->confirm($p['id'])->assertOk();
        $parentId = Product::where('sku', 'KIT')->value('id');
        $componentId = Product::where('sku', 'PART')->value('id');
        $this->assertDatabaseHas('productables', ['productable_type' => Product::class, 'productable_id' => $parentId, 'product_id' => $componentId, 'quantity' => 2]);
        $part['REF del componente'] = 'KIT';
        $part['Cantidad del componente'] = '1';
        $p = $this->preview([$parent, $part]);
        $this->assertFalse($p['valid']);
    }

    public function test_import_is_owned_permission_checked_and_expirable(): void
    {
        $p = $this->preview([$this->row()]);
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3120001001']);
        $this->actingAs($other, 'api');
        $this->confirm($p['id'])->assertNotFound();
        $this->getJson('/api/products/csv/imports/'.$p['id'])->assertNotFound();
        $this->actingAs($this->admin, 'api');
        DB::table('product_csv_imports')->where('id', $p['id'])->update(['expires_at' => now()->subSecond()]);
        $this->confirm($p['id'])->assertUnprocessable();
        $role = Role::create(['name' => 'technician']);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3120001002']);
        $this->actingAs($user, 'api')->get('/api/products/csv/export')->assertForbidden();
        $this->getJson('/api/products/csv/options')->assertForbidden();
    }

    public function test_web_page_uses_original_shell_and_operational_endpoints(): void
    {
        $this->actingAs($this->admin, 'web')->get('/settings/products/import')->assertOk()->assertSee('id="app-sidebar"', false)->assertSee('product-csv-form', false)->assertSee('21 columnas');
        $this->getJson('/inventory/operations/products/csv/options')->assertOk()->assertJsonCount(21, 'data.headers');
    }

    public function test_malformed_headers_and_wrong_file_types_do_not_create_a_preview(): void
    {
        foreach (['old.xlsx', 'items.csv'] as $filename) {
            $this->postJson('/api/products/csv/preview', ['file' => UploadedFile::fake()->createWithContent($filename, 'Name,Stock'."\n".'Product,10'), 'product_role_id' => 1])->assertUnprocessable();
        }
        $this->assertDatabaseCount('product_csv_imports', 0);
    }

    public function test_multiple_component_rows_round_trip_without_duplicate_variants(): void
    {
        $parent = $this->row(['REF' => 'KIT', 'REF del componente' => 'P1', 'Cantidad del componente' => '2']);
        $continuation = array_fill_keys(ProductCsvFormat::HEADERS, '');
        $continuation['Handle'] = 'Artículo';
        $continuation['REF'] = 'KIT';
        $continuation['REF del componente'] = 'P2';
        $continuation['Cantidad del componente'] = '3';
        $p1 = $this->row(['REF' => 'P1', 'Handle' => 'Uno', 'Nombre' => 'Uno']);
        $p2 = $this->row(['REF' => 'P2', 'Handle' => 'Dos', 'Nombre' => 'Dos']);
        $preview = $this->preview([$parent, $continuation, $p1, $p2]);
        $this->assertTrue($preview['valid']);
        $this->assertSame(3, $preview['summary']['variants']);
        $this->confirm($preview['id'])->assertOk();
        $out = $this->get('/api/products/csv/export')->assertOk()->streamedContent();
        $roundtrip = $this->postJson('/api/products/csv/preview', ['file' => UploadedFile::fake()->createWithContent('items.csv', $out), 'product_role_id' => 1])->assertOk()->json('data');
        $this->assertTrue($roundtrip['valid']);
        $this->assertSame(3, $roundtrip['summary']['updates']);
        $this->confirm($roundtrip['id'])->assertOk();
        $this->assertDatabaseCount('products', 3);
    }

    public function test_unsafe_formula_text_is_exported_as_literal_csv_data(): void
    {
        $preview = $this->preview([$this->row(['Handle' => '=DANGER', 'Nombre' => '=DANGER', 'Codigo de barras' => '+00123'])]);
        $this->confirm($preview['id'])->assertOk();
        $out = $this->get('/api/products/csv/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=DANGER", $out);
        $this->assertStringContainsString("'+00123", $out);
    }

    public function test_export_includes_the_full_catalog_and_location_specific_physical_stock(): void
    {
        $rows = [];
        foreach (range(1, 60) as $n) {
            $rows[] = $this->row(['Handle' => 'Handle '.$n, 'Nombre' => 'Producto '.$n, 'REF' => 'REF-'.$n, 'Seguir el Inventario' => 'Y', 'En inventario [Pirotecnia San Rafael]' => '2']);
        }
        $p = $this->preview($rows, ['location_id' => $this->location, 'apply_stock' => true]);
        $this->confirm($p['id'])->assertOk()->assertJsonPath('data.created', 60);
        $response = $this->get('/api/products/csv/export?location_id='.$this->location)->assertOk();
        $file = fopen('php://temp', 'w+');
        fwrite($file, $response->streamedContent());
        rewind($file);
        $count = 0;
        fgetcsv($file, 0, ',', '"', '');
        while (($row = fgetcsv($file, 0, ',', '"', '')) !== false) {
            $count++;
            $this->assertSame('2.000', $row[19]);
        }$this->assertSame(60, $count);
        fclose($file);
    }

    public function test_disabling_inventory_with_physical_stock_is_rejected_in_preview(): void
    {
        $p = $this->preview([$this->row(['Seguir el Inventario' => 'Y', 'En inventario [Pirotecnia San Rafael]' => '2'])], ['location_id' => $this->location, 'apply_stock' => true]);
        $this->confirm($p['id'])->assertOk();
        $invalid = $this->preview([$this->row()]);
        $this->assertFalse($invalid['valid']);
        $this->assertDatabaseHas('products', ['sku' => '00100', 'tracks_inventory' => true]);
    }

    public function test_exported_identifiers_for_recipes_without_skus_resolve_existing_components(): void
    {
        $a = app(ProductCatalogService::class)->save(['name' => 'Conjunto sin REF', 'unit' => 'pz', 'product_role_id' => 1], $this->admin->id);
        $b = app(ProductCatalogService::class)->save(['name' => 'Parte sin REF', 'unit' => 'pz', 'product_role_id' => 1], $this->admin->id);
        DB::table('productables')->insert(['productable_type' => Product::class, 'productable_id' => $a['id'], 'product_id' => $b['id'], 'quantity' => 2, 'price' => 0]);
        $out = $this->get('/api/products/csv/export')->assertOk()->streamedContent();
        $preview = $this->postJson('/api/products/csv/preview', ['file' => UploadedFile::fake()->createWithContent('items.csv', $out), 'product_role_id' => 1])->assertOk()->json('data');
        $this->assertTrue($preview['valid']);
        $this->assertSame(2, $preview['summary']['updates']);
        $this->confirm($preview['id'])->assertOk();
        $this->assertDatabaseCount('products', 2);
    }

    public function test_current_permissions_and_warehouse_scope_are_checked_at_confirmation(): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $user = User::factory()->create(['role_id' => Role::where('name', 'warehouse_manager')->value('id'), 'phone' => '3120001008']);
        DB::table('inventory_permissions')->insert(['user_id' => $user->id, 'permission' => 'products.manage']);
        DB::table('authorization_scopes')->insert(['user_id' => $user->id, 'kind' => 'warehouse', 'resource_id' => $this->location]);
        $this->actingAs($user, 'api');
        $p = $this->preview([$this->row()]);
        DB::table('user_permission_denials')->insert(['user_id' => $user->id, 'permission' => 'products.manage']);
        $this->confirm($p['id'])->assertForbidden();
        $this->get('/api/products/csv/export')->assertForbidden();
        $this->actingAs($this->admin, 'api')->getJson('/api/products/csv/imports/'.$p['id'])->assertNotFound();
        DB::table('user_permission_denials')->where('user_id', $user->id)->delete();
        $outside = InventoryData::insert('inventory_locations', ['name' => 'Ajeno', 'code' => 'CSV-OTHER', 'type' => 'warehouse']);
        $this->actingAs($user, 'api')->get('/api/products/csv/export?location_id='.$outside)->assertNotFound();
        $this->postJson('/api/products/csv/preview', ['file' => UploadedFile::fake()->createWithContent('items.csv', $this->csv([$this->row()])), 'product_role_id' => 1, 'location_id' => $outside])->assertNotFound();
    }
}
