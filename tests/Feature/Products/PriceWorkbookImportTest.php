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
    private function workbook(array $rows, bool $polvorin = false): UploadedFile
    {
        $rows = [1 => $polvorin ? ['A' => 'PRODUCTO', 'B' => 'Nvos precios distrinuidor', 'C' => 'PRECIO', 'D' => 'EXISTENCIA', 'E' => 'TOTAL', 'F' => 'MENUDEO', 'G' => 'M MAYOEREO', 'H' => 'Precios Mayoreo', 'I' => 'Precio ESPECIAL'] : ['A' => 'Productos', 'C' => 'PRECIO POR PIEZA', 'E' => 'Precio Mayorista', 'F' => 'Precio Mayoreo Credito', 'G' => 'Precio Medio Mayoreo', 'H' => 'Precio publico']] + $rows;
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
        $this->actingAs($this->admin)->get('/settings/product-price-matrix/import')->assertOk()->assertSee('Importar productos, precios y existencias Excel');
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

    private function progress(array $source): array
    {
        return ['token' => $source['token'], 'revision' => $source['draft']['revision'], 'state' => [
            'page' => 1, 'types' => $this->types, 'new_product' => ['product_role_id' => 7, 'unit' => 'pz', 'active' => false],
            'matches' => array_map(fn ($row) => ['row' => $row['row'], 'presentation_id' => $row['presentation_id'], 'selected' => true, 'create' => false,
                'newName' => $row['name'], 'newRole' => null, 'newUnit' => '', 'search' => ''], $source['matches']),
        ]];
    }

    public function test_unique_keyword_matches_are_linked_and_ambiguous_or_missing_rows_appear_first(): void
    {
        $this->product('CAKE PACHANGA');
        $this->product('CAKE PACHANGA PLUS');
        [, $tigre] = $this->product('CAKE TIGRE');
        [, $exact] = $this->product('Artículo exacto');
        $source = $this->preview([2 => $this->row('CAKE PACHANGA 0.8 X 10'), 3 => $this->row('CAKE TIGRE 1 X 20', 3), 4 => $this->row('Sin coincidencia', 4), 5 => $this->row('Artículo exacto', 5)]);
        $this->assertSame([2, 4, 3, 5], array_column($source['matches'], 'row'));
        $this->assertSame([null, null, $tigre, $exact], array_column($source['matches'], 'presentation_id'));
        $this->assertDatabaseCount('price_workbook_drafts', 0);
    }

    public function test_progress_survives_long_sessions_and_reupload_even_when_prices_are_corrected(): void
    {
        [, $one] = $this->product('CAKE PACHANGA');
        [, $two] = $this->product('CAKE PACHANGA PLUS');
        $rows = [2 => $this->row('CAKE PACHANGA 0.8 X 10'), 3 => $this->row('Artículo pendiente', 3)];
        $source = $this->preview($rows);
        $body = $this->progress($source);
        $body['state']['page'] = 2;
        $body['state']['matches'][0]['presentation_id'] = $two;
        $body['state']['matches'][1] = array_replace($body['state']['matches'][1], ['create' => true, 'newName' => 'Nombre revisado', 'newUnit' => 'caja', 'newRole' => 7, 'selected' => false]);
        $products = DB::table('products')->get()->toJson();
        $this->travel(2)->hours();
        $this->postJson($this->base.'progress', $body)->assertOk()->assertJsonPath('data.revision', 1);
        $this->travel(2)->days();
        $rows[2]['H'] = 75;
        $again = $this->preview($rows);
        $matches = collect($again['matches'])->keyBy('row');
        $this->assertSame($two, $matches[2]['presentation_id']);
        $this->assertSame('75.00', $matches[2]['prices']['public']);
        $this->assertFalse($matches[3]['selected']);
        $this->assertTrue($matches[3]['create']);
        $this->assertSame('Nombre revisado', $matches[3]['newName']);
        $this->assertSame('caja', $matches[3]['newUnit']);
        $this->assertSame(2, $again['draft']['state']['page']);
        $this->assertSame($this->types, $again['draft']['state']['types']);
        $this->assertSame($products, DB::table('products')->get()->toJson());
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('price_workbook_drafts', 1);
    }

    public function test_expired_sources_can_be_reviewed_again_without_losing_links_but_old_price_plans_cannot_be_applied(): void
    {
        $this->product('Revisión prolongada');
        $source = $this->preview([2 => $this->row('Revisión prolongada')]);
        $this->postJson($this->base.'progress', $this->progress($source))->assertOk();
        $old = $this->review($source);
        $this->travel(2)->hours();
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $old['plan']])->assertConflict()->assertJsonPath('message', 'La revisión de precios venció. Vuelve a revisar los cambios; tus vinculaciones se conservan.');
        $fresh = $this->review($source);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $fresh['plan']])->assertOk();
        $this->assertDatabaseCount('price_list_items', 4);
    }

    public function test_drafts_are_account_bound_permission_checked_and_source_rows_cannot_be_forged(): void
    {
        [, $presentation] = $this->product('Artículo registrado');
        $rows = [2 => $this->row('Nombre distinto en Excel')];
        $source = $this->preview($rows);
        $body = $this->progress($source);
        $body['state']['matches'][0]['presentation_id'] = $presentation;
        $this->postJson($this->base.'progress', $body)->assertOk();
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550099']);
        $this->actingAs($other, 'api')->postJson($this->base.'progress', $body)->assertConflict();
        $otherSource = $this->preview($rows);
        $this->assertSame(0, $otherSource['draft']['revision']);
        $this->assertNull($otherSource['matches'][0]['presentation_id']);
        $this->actingAs($this->admin, 'api');
        $bad = $body;
        $bad['state']['matches'][0]['row'] = 999;
        $this->postJson($this->base.'progress', $bad)->assertUnprocessable();
        $bad = $body;
        $bad['state']['matches'][0]['newRole'] = 999999;
        $this->postJson($this->base.'progress', $bad)->assertUnprocessable();
        $bad = $body;
        $bad['token'] = 'manipulado';
        $this->postJson($this->base.'progress', $bad)->assertUnprocessable();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'prices.view']);
        $this->postJson($this->base.'progress', $body)->assertForbidden();
        $this->assertDatabaseCount('price_workbook_drafts', 1);
    }

    public function test_a_lost_progress_response_is_recoverable_and_stale_tabs_cannot_overwrite_newer_work(): void
    {
        $source = $this->preview([2 => $this->row('Pendiente')]);
        $first = $this->progress($source);
        $this->postJson($this->base.'progress', $first)->assertOk()->assertJsonPath('data.revision', 1);
        $this->postJson($this->base.'progress', $first)->assertOk()->assertJsonPath('data.revision', 1);
        $second = $first;
        $second['revision'] = 1;
        $second['state']['matches'][0]['selected'] = false;
        $this->postJson($this->base.'progress', $second)->assertOk()->assertJsonPath('data.revision', 2);
        $this->postJson($this->base.'progress', $first)->assertConflict();
        $this->assertFalse($this->preview([2 => $this->row('Pendiente')])['matches'][0]['selected']);
        $this->assertDatabaseCount('price_workbook_drafts', 1);
    }

    public function test_changed_presentation_identity_returns_the_saved_row_to_pending_without_reassigning_it(): void
    {
        [, $presentation] = $this->product('Presentación con cambios');
        $rows = [2 => $this->row('Presentación con cambios')];
        $source = $this->preview($rows);
        $this->postJson($this->base.'progress', $this->progress($source))->assertOk();
        DB::table('product_presentations')->where('id', $presentation)->update(['name' => 'Empaque distinto']);
        $again = $this->preview($rows);
        $this->assertNull($again['matches'][0]['presentation_id']);
        $this->assertStringContainsString('cambió', $again['matches'][0]['link_warning']);
    }

    public function test_imported_new_articles_remain_linked_on_reupload_with_their_reviewed_names(): void
    {
        $rows = [2 => $this->row('Nombre original del Excel')];
        $source = $this->preview($rows);
        $body = $this->progress($source);
        $body['state']['matches'][0]['create'] = true;
        $body['state']['matches'][0]['newName'] = 'Nombre revisado para crear';
        $this->postJson($this->base.'progress', $body)->assertOk();
        $review = $this->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types, 'new_product' => $body['state']['new_product'], 'matches' => [['row' => 2, 'create' => true, 'name' => 'Nombre revisado para crear']]])->assertOk()->json('data');
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertOk()->assertJsonPath('data.created', 1);
        $again = $this->preview($rows);
        $this->assertNotNull($again['matches'][0]['presentation_id']);
        $this->assertFalse($again['matches'][0]['create']);
        $this->assertSame('Nombre revisado para crear', $again['matches'][0]['newName']);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_changing_the_saved_choices_invalidates_a_previous_financial_review(): void
    {
        $this->product('Cambio de avance');
        $rows = [2 => $this->row('Cambio de avance')];
        $source = $this->preview($rows);
        $body = $this->progress($source);
        $this->postJson($this->base.'progress', $body)->assertOk();
        $review = $this->review($source);
        $body['revision'] = 1;
        $body['state']['matches'][0]['selected'] = false;
        $this->postJson($this->base.'progress', $body)->assertOk();
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertConflict();
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_progress_queries_do_not_grow_per_row(): void
    {
        $rows = [];
        for ($number = 2; $number <= 41; $number++) {
            $rows[$number] = $this->row('Pendiente '.$number, $number);
        }
        $source = $this->preview($rows);
        $large = $this->progress($source);
        foreach ($large['state']['matches'] as &$match) {
            $match['newRole'] = 7;
        }
        unset($match);
        $small = $large;
        $small['state']['matches'] = array_slice($small['state']['matches'], 0, 1);
        $service = app(\App\Services\Products\PriceWorkbookImport::class);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service->saveProgress($this->admin, $small);
        $smallCount = count(DB::getQueryLog());
        DB::flushQueryLog();
        $large['revision'] = 1;
        $service->saveProgress($this->admin, $large);
        $largeCount = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($smallCount + 2, $largeCount, 'Autosave must validate identities and roles in batches.');
    }

    public function test_duplicate_links_report_the_presentation_product_names_and_original_excel_rows(): void
    {
        [, $presentation] = $this->product('CAKE PACHANGA');
        $source = $this->preview([2 => $this->row('CAKE PACHANGA 10 DISPAROS'), 8 => $this->row('CAKE PACHANGA 20 DISPAROS', 8)]);
        $response = $this->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types, 'matches' => [
            ['row' => 8, 'presentation_id' => $presentation], ['row' => 2, 'presentation_id' => $presentation],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['matches.0.presentation_id', 'matches.1.presentation_id']);
        $message = $response->json('errors')['matches.0.presentation_id'][0];
        $this->assertStringContainsString('CAKE PACHANGA', $message);
        $this->assertStringContainsString('fila 8 «CAKE PACHANGA 20 DISPAROS»', $message);
        $this->assertStringContainsString('fila 2 «CAKE PACHANGA 10 DISPAROS»', $message);
        $this->assertStringContainsString('SKU', $message);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseCount('price_workbook_drafts', 0);
    }

    public function test_new_article_name_conflicts_are_attached_to_the_original_selected_row(): void
    {
        $this->product('Nombre ya registrado');
        $source = $this->preview([9 => $this->row('Artículo con nombre por corregir', 9)]);
        $this->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types,
            'new_product' => ['product_role_id' => 7, 'unit' => 'pz', 'active' => false],
            'matches' => [['row' => 9, 'create' => true, 'name' => 'Nombre ya registrado']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['matches.0.name']);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    private function polvorinSource(array $changes = [], string $costColumn = 'B'): array
    {
        return $this->post($this->base.'preview', ['file' => $this->workbook([
            3 => array_replace(['A' => 'ALIEN', 'B' => 840, 'C' => 1150, 'D' => 17, 'F' => 3335, 'G' => 2300, 'H' => 1900, 'I' => 1428], $changes),
            4 => ['E' => 14280], // A total is never a product.
        ], true), 'cost_column' => $costColumn], ['Accept' => 'application/json'])->assertOk()->json('data');
    }

    private function polvorinReview(array $source, ?int $location = null): array
    {
        return $this->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types,
            'matches' => array_map(fn ($r) => ['row' => $r['row'], 'presentation_id' => $r['presentation_id'], 'create' => ! $r['presentation_id']], $source['matches']),
            'new_product' => ['product_role_id' => 7, 'unit' => 'pz', 'active' => false],
            'stock' => ['apply' => $location !== null, 'location_id' => $location],
        ])->assertOk()->json('data');
    }

    private function polvorinLocation(): int
    {
        return \App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Polvorín 1', 'code' => 'POL-1', 'type' => 'warehouse']);
    }

    public function test_polvorin_requires_explicit_cost_column_and_keeps_special_distinct_from_credit(): void
    {
        $this->post($this->base.'preview', ['file' => $this->workbook([3 => ['A' => 'ALIEN', 'B' => 840]], true)], ['Accept' => 'application/json'])->assertUnprocessable();
        $source = $this->polvorinSource();
        $this->assertSame('polvorin', $source['format']);
        $this->assertSame('Especial (I)', $source['labels']['credit']);
        $this->assertCount(1, $source['matches']);
        $this->assertSame('840.00', $source['matches'][0]['cost']);
        $this->assertSame('17.000', $source['matches'][0]['stock']);
        $this->assertSame('1150.00', $this->polvorinSource([], 'C')['matches'][0]['cost']);
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_polvorin_creates_products_prices_and_final_stock_atomically_and_idempotently(): void
    {
        $location = $this->polvorinLocation();
        $review = $this->polvorinReview($this->polvorinSource(), $location);
        $this->assertSame(1, $review['stock_count']);
        $this->assertSame('Polvorín 1', $review['stock_location']);
        $this->assertSame('0', $review['entries'][0]['stock']['previous_quantity']);
        $this->assertDatabaseCount('products', 0);
        $body = ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']];
        $this->postJson($this->base.'confirm', $body)->assertOk()->assertJsonPath('data.stock_count', 1);
        $this->postJson($this->base.'confirm', $body)->assertOk();
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $location, 'quantity' => 17, 'initial_balance_pending' => false]);
        $this->assertDatabaseHas('price_list_items', ['client_type_id' => 33, 'price' => 142800]);
        $this->assertDatabaseHas('price_list_items', ['client_type_id' => 11, 'price' => 333500]);
        $this->assertDatabaseHas('products', ['name' => 'ALIEN', 'purchase_cost' => 840, 'requires_document_review' => true]);
        $again = $this->polvorinReview($this->polvorinSource(), $location);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $again['plan']])->assertOk()->assertJsonPath('data.created', 0);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_polvorin_catalog_only_does_not_apply_stock_and_blank_cost_is_preserved(): void
    {
        [$id] = $this->product('ALIEN');
        $review = $this->polvorinReview($this->polvorinSource(['B' => null]));
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertOk()->assertJsonPath('data.stock_count', 0);
        $this->assertDatabaseHas('products', ['id' => $id, 'purchase_cost' => 5]);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_polvorin_blank_stock_preserves_balance_but_zero_replaces_it(): void
    {
        [$id] = $this->product('ALIEN');
        $location = $this->polvorinLocation();
        \App\Services\Inventory\InventoryData::insert('inventory_balances', ['product_id' => $id, 'location_id' => $location, 'quantity' => 9]);
        $review = $this->polvorinReview($this->polvorinSource(['D' => null]), $location);
        $this->assertSame(0, $review['stock_count']);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $id, 'quantity' => 9]);
        $review = $this->polvorinReview($this->polvorinSource(['D' => 0]), $location);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $id, 'quantity' => 0]);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_polvorin_stock_conflict_rolls_back_costs_and_tariffs(): void
    {
        [$id] = $this->product('ALIEN');
        $location = $this->polvorinLocation();
        $review = $this->polvorinReview($this->polvorinSource(), $location);
        app(\App\Services\Inventory\InventoryMovementService::class)->record($id, 2, null, $location, 'adjustment_in', $this->admin->id, 'Otra recepción');
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $id, 'purchase_cost' => 5]);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $id, 'quantity' => 2]);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_polvorin_rechecks_stock_permission_at_confirmation(): void
    {
        $location = $this->polvorinLocation();
        $source = $this->polvorinSource();
        $review = $this->polvorinReview($source, $location);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'inventory.adjust']);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertForbidden();
        $this->postJson($this->base.'review', ['token' => $source['token'], 'types' => $this->types,
            'matches' => [['row' => 3, 'create' => true]], 'new_product' => ['product_role_id' => 7, 'unit' => 'pz'],
            'stock' => ['apply' => true, 'location_id' => $location],
        ])->assertForbidden();
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_polvorin_saved_formula_results_are_snapshots_and_negative_quantities_are_rejected(): void
    {
        $source = $this->polvorinSource(['D' => "='ENTRADAS POLVORIN 1'!T3-'SALIDAS POLVORIN 1'!T3"]);
        $this->assertSame('9999.000', $source['matches'][0]['stock']); // Fixture cached result, no evaluation.
        $bad = $this->polvorinSource(['D' => -1]);
        $this->assertNotEmpty($bad['errors']);
        $this->postJson($this->base.'review', ['token' => $bad['token'], 'types' => $this->types, 'matches' => [['row' => 3, 'create' => true]]])->assertUnprocessable();
        $this->assertDatabaseCount('products', 0);
    }

    public function test_polvorin_formula_without_saved_result_requires_recalculation_in_excel(): void
    {
        $file = $this->workbook([3 => ['A' => 'ALIEN', 'B' => 840, 'D' => '=T3-T4']], true);
        $zip = new ZipArchive;
        $zip->open($file->getPathname());
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<v>9999</v>', '', $xml));
        $zip->close();
        $source = $this->post($this->base.'preview', ['file' => $file, 'cost_column' => 'B'], ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertStringContainsString('Recalcula y guarda', $source['errors'][0]['message']);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_polvorin_blank_cost_can_create_an_article_without_inventing_a_cost(): void
    {
        $review = $this->polvorinReview($this->polvorinSource(['B' => null]));
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertOk();
        $this->assertDatabaseHas('products', ['name' => 'ALIEN', 'purchase_cost' => null]);
    }

    public function test_polvorin_tariff_conflict_rolls_back_a_stock_count_and_cost_change(): void
    {
        [$id, $presentation] = $this->product('ALIEN');
        $location = $this->polvorinLocation();
        $review = $this->polvorinReview($this->polvorinSource(), $location);
        app(\App\Services\Products\PresentationPriceMatrix::class)->save($this->admin, ['request_id' => (string) Str::uuid(), 'rows' => [
            ['presentation_id' => $presentation, 'client_type_id' => 11, 'price' => '55.00', 'expected_price' => null],
        ]]);
        $this->postJson($this->base.'confirm', ['request_id' => (string) Str::uuid(), 'plan' => $review['plan']])->assertUnprocessable();
        $this->assertDatabaseHas('products', ['id' => $id, 'purchase_cost' => 5]);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('price_list_items', 1);
        $this->assertDatabaseHas('price_list_items', ['client_type_id' => 11, 'price' => 5500]);
    }

    public function test_polvorin_requires_a_destination_and_rejects_identified_inventory(): void
    {
        [$id, $presentation] = $this->product('ALIEN');
        $source = $this->polvorinSource();
        $body = ['token' => $source['token'], 'types' => $this->types, 'matches' => [['row' => 3, 'presentation_id' => $presentation]],
            'stock' => ['apply' => true, 'location_id' => null]];
        $this->postJson($this->base.'review', $body)->assertUnprocessable();
        DB::table('products')->where('id', $id)->update(['tracks_individual_assets' => true]);
        $body['stock']['location_id'] = $this->polvorinLocation();
        $this->postJson($this->base.'review', $body)->assertUnprocessable();
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_polvorin_draft_restores_stock_options_and_does_not_write_stock(): void
    {
        [$id, $presentation] = $this->product('ALIEN');
        $source = $this->polvorinSource();
        $stock = ['apply' => true, 'location_id' => $this->polvorinLocation()];
        $this->postJson($this->base.'progress', ['token' => $source['token'], 'revision' => 0, 'state' => [
            'types' => $this->types, 'new_product' => ['product_role_id' => 7, 'unit' => 'pz', 'active' => false], 'page' => 1, 'stock' => $stock,
            'matches' => [['row' => 3, 'selected' => true, 'create' => false, 'presentation_id' => $presentation, 'newName' => 'ALIEN', 'newRole' => null, 'newUnit' => '', 'search' => '']],
        ]])->assertOk();
        $again = $this->polvorinSource();
        $this->assertSame($stock, $again['draft']['state']['stock']);
        $this->assertSame($presentation, $again['matches'][0]['presentation_id']);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseHas('products', ['id' => $id, 'purchase_cost' => 5]);
    }
}
