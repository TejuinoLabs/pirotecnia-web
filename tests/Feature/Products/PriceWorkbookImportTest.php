<?php

namespace Tests\Feature\Products;

use App\Models\User;
use App\Services\Cashier\PosPriceService;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class PriceWorkbookImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private array $types = ['public' => 11, 'medium' => 22, 'credit' => 33, 'wholesale' => 44];

    private array $paths = [];

    private string $base = '/api/products/price-matrix/workbook-';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
        DB::table('product_roles')->insert(['id' => 7, 'name' => 'Mercancía']);
        foreach ($this->types as $name => $id) {
            DB::table('client_types')->insert(['id' => $id, 'name' => $name, 'description' => 'Prueba']);
        }
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3125550001']);
        $this->actingAs($this->admin, 'api');
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function product(string $name): array
    {
        $p = app(ProductCatalogService::class)->save(['name' => $name, 'product_role_id' => 7, 'unit' => 'pz', 'purchase_cost' => '5.00'], $this->admin->id);
        $model = \App\Models\Product::findOrFail($p['id']);

        return [$p['id'], app(PosPriceService::class)->presentation($model)];
    }

    /** Minimal OOXML fixture with deliberately wrong cached formula values. */
    private function workbook(array $rows): UploadedFile
    {
        $rows = [1 => ['A' => 'Productos', 'C' => 'PRECIO POR PIEZA', 'E' => 'Precio Mayorista', 'F' => 'Precio Mayoreo Credito', 'G' => 'Precio Medio Mayoreo', 'H' => 'Precio publico']] + $rows;
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        $escape = fn ($text) => htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        foreach ($rows as $number => $cells) {
            $xml .= '<row r="'.$number.'">';
            foreach ($cells as $column => $value) {
                if ($value === null) {
                    continue;
                }
                $xml .= '<c r="'.$column.$number.'"';
                if (is_int($value) || is_float($value)) {
                    $xml .= '><v>'.$value.'</v>';
                } elseif (str_starts_with($value, '=')) {
                    $xml .= '><f>'.$escape(substr($value, 1)).'</f><v>9999</v>';
                } else {
                    $xml .= ' t="inlineStr"><is><t>'.$escape($value).'</t></is>';
                }
                $xml .= '</c>';
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';
        $path = tempnam(sys_get_temp_dir(), 'psr-price-xlsx-');
        $this->paths[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Precios" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();

        return new UploadedFile($path, 'lista.xlsx', null, null, true);
    }

    private function row(string $name, int $number = 2): array
    {
        return ['A' => $name, 'C' => 12.35, 'D' => 999, 'E' => '=C'.$number.'*1.7', 'F' => '=C'.$number.'*2.1', 'G' => '=C'.$number.'*2.3', 'H' => 50];
    }

    private function preview(array $rows): array
    {
        return $this->post($this->base.'preview', ['file' => $this->workbook($rows)], ['Accept' => 'application/json'])->assertOk()->json('data');
    }

    private function review(array $source, ?array $matches = null): array
    {
        return $this->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types, 'matches' => $matches ?? array_map(fn ($r) => ['row' => $r['row'], 'presentation_id' => $r['presentation_id']], $source['matches'])])->assertOk()->json('data');
    }

    public function test_import_previews_exact_decimal_prices_and_confirms_cost_and_four_tariffs_idempotently(): void
    {
        [$id, $presentation] = $this->product('Producto exacto');
        $source = $this->preview([2 => $this->row('Producto exacto'), 3 => ['A' => 'Sección sin productos'], 4 => ['B' => 'Continuación']]);
        $this->assertCount(1, $source['matches']);
        $this->assertSame($presentation, $source['matches'][0]['presentation_id']);
        $this->assertSame('21.00', $source['matches'][0]['prices']['wholesale']);
        $this->assertSame('25.94', $source['matches'][0]['prices']['credit']);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseHas('products', ['id' => $id, 'purchase_cost' => 5]);
        $review = $this->review($source);
        $this->assertSame(4, $review['price_count']);
        $body = ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']];
        $this->postJson($this->base.'confirm', $body)->assertOk()->assertJsonPath('data.products', 1)->assertJsonPath('data.prices', 4);
        $this->postJson($this->base.'confirm', $body)->assertOk();
        $this->travel(61)->minutes();
        $this->postJson($this->base.'confirm', $body)->assertOk()->assertJsonPath('data.prices', 4);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $id, 'purchase_cost' => 12.35]);
        $this->assertDatabaseHas('product_presentations', ['id' => $presentation, 'cost' => 12.35]);
        $this->assertDatabaseHas('price_list_items', ['product_presentetion_id' => $presentation, 'client_type_id' => 11, 'price' => 5000]);
        $this->assertDatabaseCount('price_list_items', 4);
        $this->assertDatabaseCount('client_types', 4);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->actingAs($this->admin)->get('/settings/product-price-matrix/import')->assertOk()->assertSee('Importar lista de precios Excel');
    }

    public function test_ambiguous_names_require_explicit_presentation_and_unknown_names_can_be_mapped(): void
    {
        [$id, $presentation] = $this->product('Dos presentaciones');
        $stock = \App\Models\Product::findOrFail($id)->replicate();
        $stock->forceFill(['sku' => 'OTHER', 'name' => 'Dos presentaciones · Caja', 'catalog_parent_id' => $id, 'catalog_handle' => null, 'catalog_name' => null])->save();
        DB::table('product_presentations')->insert(['product_id' => $id, 'inventory_product_id' => $stock->id, 'name' => 'Otra presentación', 'sku' => 'OTHER', 'multiplier_to_base' => 1, 'barcode' => '', 'is_active' => true]);
        $source = $this->preview([2 => $this->row('Dos presentaciones'), 3 => $this->row('Nombre del proveedor', 3)]);
        $this->assertNull($source['matches'][0]['presentation_id']);
        $this->assertNull($source['matches'][1]['presentation_id']);
        $this->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types, 'matches' => [['row' => 2, 'presentation_id' => $presentation], ['row' => 3, 'presentation_id' => $presentation]]])->assertUnprocessable();
        $review = $this->review($source, [['row' => 3, 'presentation_id' => $presentation]]);
        $this->assertSame(1, $review['omitted_rows']);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_stale_tariff_rolls_back_costs_and_every_price_in_the_import(): void
    {
        [$id, $presentation] = $this->product('Cambio concurrente');
        $review = $this->review($this->preview([2 => $this->row('Cambio concurrente')]));
        app(\App\Services\Products\PresentationPriceMatrix::class)->save($this->admin, ['request_id' => (string) Str::uuid(), 'rows' => [['presentation_id' => $presentation, 'client_type_id' => 44, 'price' => '99.00', 'expected_price' => null]]]);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertUnprocessable()->assertJsonPath('code', 'PRICE_CHANGED');
        $this->assertDatabaseHas('products', ['id' => $id, 'purchase_cost' => 5]);
        $this->assertDatabaseCount('price_list_items', 1);
        $this->assertDatabaseHas('price_list_items', ['price' => 9900]);
    }

    public function test_changed_cost_or_presentation_identity_requires_a_new_review(): void
    {
        [$id, $presentation] = $this->product('Costo concurrente');
        $review = $this->review($this->preview([2 => $this->row('Costo concurrente')]));
        DB::table('products')->where('id', $id)->update(['purchase_cost' => 6]);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertConflict();
        DB::table('products')->where('id', $id)->update(['purchase_cost' => 5]);
        DB::table('product_presentations')->where('id', $presentation)->update(['sku' => 'CHANGED-SKU']);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertConflict();
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_formulas_never_execute_external_or_other_row_references_and_zero_is_rejected(): void
    {
        $this->product('Fórmula no autorizada');
        $source = $this->preview([2 => array_replace($this->row('Fórmula no autorizada'), ['E' => '=WEBSERVICE("https://example.test")']), 3 => array_replace($this->row('Otro', 3), ['H' => '=C2*4']), 4 => array_replace($this->row('Cero', 4), ['H' => 0])]);
        $this->assertCount(3, $source['errors']);
        $this->assertSame([], $source['matches']);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_signed_reviews_are_account_bound_expiring_and_permission_checked_at_confirmation(): void
    {
        $this->product('Permisos');
        $source = $this->preview([2 => $this->row('Permisos')]);
        $review = $this->review($source);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'prices.view']);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertForbidden();
        DB::table('user_permission_denials')->delete();
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550002']);
        $this->actingAs($other, 'api')->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types, 'matches' => [['row' => 2, 'presentation_id' => $source['matches'][0]['presentation_id']]]])->assertConflict();
        $this->actingAs($this->admin, 'api');
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => 'manipulado'])->assertUnprocessable();
        $this->travel(61)->minutes();
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertConflict();
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_a_full_file_can_import_more_than_two_hundred_tariffs_atomically(): void
    {
        $rows = [];
        for ($index = 2; $index <= 54; $index++) {
            $name = 'Producto '.$index;
            $this->product($name);
            $rows[$index] = $this->row($name, $index);
        }
        $review = $this->review($this->preview($rows));
        $last = $review['entries'][52];
        app(\App\Services\Products\PresentationPriceMatrix::class)->save($this->admin, ['request_id' => (string) Str::uuid(), 'rows' => [['presentation_id' => $last['presentation_id'], 'client_type_id' => 44, 'price' => '99.00', 'expected_price' => null]]]);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertUnprocessable();
        $this->assertDatabaseCount('price_list_items', 1);
        $this->assertSame(53, DB::table('products')->where('purchase_cost', 5)->count());
        $review = $this->review($this->preview($rows));
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertOk()->assertJsonPath('data.products', 53)->assertJsonPath('data.prices', 212);
        $this->assertDatabaseCount('price_list_items', 212);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_reviewed_new_articles_are_created_with_unique_references_costs_and_tariffs_once(): void
    {
        $source = $this->preview([2 => $this->row('Artículo nuevo'), 3 => $this->row('Segundo artículo', 3)]);
        $this->assertFalse($source['matches'][0]['name_exists']);
        $this->assertDatabaseCount('products', 0);
        $review = $this->postJson($this->base.'review', [
            'token' => $source['token'], 'types' => $this->types, 'new_product' => ['product_role_id' => 7, 'unit' => 'pz', 'active' => false],
            'matches' => [['row' => 2, 'create' => true, 'presentation_id' => null], ['row' => 3, 'create' => true, 'presentation_id' => null]],
        ])->assertOk()->assertJsonPath('data.create_count', 2)->json('data');
        $this->assertDatabaseCount('products', 0);
        $body = ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']];
        $this->postJson($this->base.'confirm', $body)->assertOk()->assertJsonPath('data.created', 2)->assertJsonPath('data.prices', 8);
        $this->postJson($this->base.'confirm', $body)->assertOk();
        $this->assertDatabaseCount('products', 2);
        $this->assertSame(2, DB::table('products')->distinct()->count('sku'));
        $p = DB::table('products')->first();
        $this->assertNotEmpty($p->sku);
        $this->assertFalse((bool) $p->active);
        $this->assertTrue((bool) $p->requires_document_review);
        $this->assertSame('pz', $p->unit);
        $this->assertEquals('12.35', $p->purchase_cost);
        $this->assertDatabaseHas('product_presentations', ['product_id' => $p->id, 'sku' => $p->sku, 'cost' => 12.35]);
        $this->assertDatabaseCount('price_list_items', 8);
        $this->assertDatabaseCount('public_catalog_entries', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('sales', 0);
        $again = $this->preview([2 => $this->row('Artículo nuevo'), 3 => $this->row('Segundo artículo', 3)]);
        $this->assertNotNull($again['matches'][0]['presentation_id']);
        $review = $this->review($again);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertOk()->assertJsonPath('data.created', 0);
        $this->assertDatabaseCount('products', 2);
        $this->assertSame(0, DB::table('products')->where('active', true)->count());
    }

    public function test_creating_requires_a_real_product_type_and_detects_a_concurrent_registration(): void
    {
        $source = $this->preview([2 => $this->row('Alta concurrente')]);
        $request = ['token' => $source['token'], 'types' => $this->types, 'matches' => [['row' => 2, 'create' => true]]];
        $this->postJson($this->base.'review', $request)->assertUnprocessable();
        $review = $this->postJson($this->base.'review', $request + ['new_product' => ['product_role_id' => 7, 'unit' => 'pz', 'active' => true]])->assertOk()->json('data');
        $this->product('Alta concurrente');
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertConflict();
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_a_conflict_in_an_existing_article_rolls_back_new_article_creation_too(): void
    {
        [$id, $presentation] = $this->product('Ya registrado');
        $source = $this->preview([2 => $this->row('Artículo por crear'), 3 => $this->row('Ya registrado', 3)]);
        $review = $this->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types,
            'new_product' => ['product_role_id' => 7, 'unit' => 'pz', 'active' => true],
            'matches' => [['row' => 2, 'create' => true], ['row' => 3, 'presentation_id' => $presentation]],
        ])->assertOk()->json('data');
        DB::table('products')->where('id', $id)->update(['purchase_cost' => 6]);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertConflict();
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseMissing('products', ['name' => 'Artículo por crear']);
        $this->assertDatabaseCount('product_presentations', 1);
        $this->assertDatabaseCount('price_list_items', 0);
    }
}
