<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Products\ProductSearch;
use App\Services\Products\ProductSearchCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $cometa;

    private Product $hulk;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3120000000']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin, 'api');
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->cometa = $this->product('Cometa', 'REF-001');
        $this->hulk = $this->product('Hulk', 'REF-002');
        app(ProductSearchCatalog::class)->save($this->admin, $this->cometa->id, ['aliases' => ['Cebollita', 'Luciérnaga'], 'keywords' => ['Chispas brillantes'], 'family_ids' => []]);
        $family = app(ProductSearchCatalog::class)->family($this->admin, ['name' => 'Cañones', 'aliases' => ['Truenos'], 'active' => true]);
        app(ProductSearchCatalog::class)->assign($this->admin, ['product_ids' => [$this->hulk->id], 'family_id' => $family['id']]);
    }

    private function product(string $name, string $sku): Product
    {
        $p = new Product;
        $p->forceFill(['name' => $name, 'sku' => $sku, 'description' => '', 'unit' => 'caja', 'product_role_id' => 1, 'sale_price' => '95.00'])->save();

        return $p;
    }

    private function ids(string $term): array
    {
        return app(ProductSearch::class)->apply(Product::where('active', true), $term, false, true)->get()->pluck('id')->all();
    }

    public function test_official_alias_family_keyword_normalization_and_typos(): void
    {
        foreach (['Cometa', 'cometas', ' CEBOLLÍTAS ', "LUCIE\u{0301}RNAGA", 'chispas-brillantes', 'cebollta', 'REF-001'] as $term) {
            $this->assertContains($this->cometa->id, $this->ids($term), $term);
        }
        foreach (['cañón', 'CANON', 'cañones', 'truenos'] as $term) {
            $this->assertContains($this->hulk->id, $this->ids($term), $term);
        }
        $this->assertNotContains($this->cometa->id, $this->ids('REF001'));
    }

    public function test_ambiguity_relevance_and_no_duplicates(): void
    {
        app(ProductSearchCatalog::class)->save($this->admin, $this->hulk->id, ['aliases' => ['Cebollita', 'Cebollita'], 'keywords' => [], 'family_ids' => []]);
        $named = $this->product('Cebollita', 'EXACT');
        $ids = $this->ids('Cebollita');
        $this->assertSame($named->id, $ids[0]);
        $this->assertCount(3, $ids);
        $this->assertSame(1, DB::table('inventory_product_aliases')->where('product_id', $this->hulk->id)->where('normalized', 'cebollita')->count());
    }

    public function test_scope_misses_and_no_business_mutations(): void
    {
        $before = $this->cometa->getAttributes();
        $this->cometa->forceFill(['active' => false])->save();
        $this->assertSame([], $this->ids('Cebollita'));
        $this->ids('zzdesconocido');
        $this->ids('ZZDESCONOCIDO');
        $this->assertDatabaseHas('product_search_misses', ['normalized' => 'zzdesconocido', 'search_count' => 2]);
        $this->assertEquals($before['sale_price'], $this->cometa->fresh()->sale_price);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('product_presentations', 0);
        $this->assertCount(2, Product::all());
    }

    public function test_admin_endpoints_and_access_denied(): void
    {
        $this->getJson('/api/products/'.$this->cometa->id.'/search-terms')->assertOk()->assertJsonPath('aliases.0', 'Cebollita');
        $this->getJson('/api/products/catalog?q=Cebollita')->assertOk()->assertJsonPath('data.0.id', $this->cometa->id);
        $this->getJson('/api/products?q=Cebollita')->assertOk()->assertJsonPath('data.0.id', $this->cometa->id);
        $this->getJson('/api/cashier/context?q=Cebollita')->assertOk()->assertJsonPath('data.products.data.0.id', $this->cometa->id);
        $role = Role::firstOrCreate(['name' => 'employee']);
        $other = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']);
        $this->actingAs($other, 'api')->getJson('/api/products/'.$this->cometa->id.'/search-terms')->assertForbidden();
        $this->actingAs($other, 'api')->postJson('/api/products/search/families', ['name' => 'No permitido', 'aliases' => [], 'active' => true])->assertForbidden();
    }

    public function test_multiple_families_alias_edits_and_deactivation_are_live(): void
    {
        $catalog = app(ProductSearchCatalog::class);
        $a = $catalog->family($this->admin, ['name' => 'Destellos', 'aliases' => ['Flashes'], 'active' => true]);
        $b = $catalog->family($this->admin, ['name' => 'Infantiles', 'aliases' => [], 'active' => true]);
        foreach ([$a, $b] as $f) {
            $catalog->assign($this->admin, ['product_ids' => [$this->cometa->id], 'family_id' => $f['id']]);
        }
        $this->assertContains($this->cometa->id, $this->ids('Flashes'));
        $this->assertContains($this->cometa->id, $this->ids('Infantiles'));
        $catalog->family($this->admin, ['name' => 'Destellos', 'aliases' => ['Flashes'], 'active' => false], $a['id']);
        $this->assertNotContains($this->cometa->id, $this->ids('Flashes'));
        $catalog->save($this->admin, $this->cometa->id, ['aliases' => ['Nombre nuevo'], 'keywords' => [], 'family_ids' => []]);
        $this->assertNotContains($this->cometa->id, $this->ids('Cebollita'));
        $this->assertContains($this->cometa->id, $this->ids('Nombre nuevo'));
        $this->assertDatabaseHas('inventory_product_aliases', ['normalized' => 'cebollita', 'active' => false]);
    }

    public function test_presentations_codes_and_barcode_are_deduplicated_and_identified(): void
    {
        $child = $this->product('Cometa · bolsa', 'REF-CHILD');
        $items = [];
        foreach ([$this->cometa, $child] as $p) {
            \App\Services\Inventory\InventoryData::insert('product_csv_variants', ['product_id' => $p->id, 'reference' => $p->sku, 'handle' => 'cometa', 'base_name' => 'Cometa', 'sold_by_weight' => false, 'options' => [['name' => 'Presentación', 'value' => $p->id === $child->id ? 'Bolsa especial' : 'Millar']], 'barcode' => 'BAR-'.$p->id, 'position' => $p->id]);
            $items[] = ['ref' => $p->sku, 'handle' => 'cometa', 'base_name' => 'Cometa', 'options' => [['name' => 'Presentación', 'value' => $p->id === $child->id ? 'Bolsa especial' : 'Millar']]];
        }
        app(\App\Services\Products\ProductCatalogGrouping::class)->attach($items, [$this->cometa->sku => $this->cometa->id, $child->sku => $child->id]);
        $pid = DB::table('product_presentations')->where('inventory_product_id', $child->id)->value('id');
        DB::table('product_presentations')->where('id', $pid)->update(['qr_code' => 'psr:cometa/bolsa']);
        foreach (['REF-CHILD', 'BAR-'.$child->id, 'psr:cometa/bolsa', 'Bolsa especial'] as $term) {
            $r = $this->getJson('/api/cashier/context?q='.urlencode($term))->assertOk()->assertJsonCount(1, 'data.products.data');
            $r->assertJsonPath('data.products.data.0.id', $this->cometa->id)->assertJsonPath('data.products.data.0.search_match.presentation_id', $pid);
        }
        DB::table('product_presentations')->where('id', $pid)->update(['qr_code' => '***']);
        $this->getJson('/api/cashier/context?q=%2A%2A%2A')->assertOk()->assertJsonCount(1, 'data.products.data')->assertJsonPath('data.products.data.0.search_match.exact_code', true);
        $this->getJson('/api/cashier/context?q=Cebollita')->assertOk()->assertJsonCount(1, 'data.products.data');
        $this->assertCount(2, app(ProductSearch::class)->apply(Product::whereIn('id', [$this->cometa->id, $child->id]), 'Cebollita')->get());
    }

    public function test_category_search_and_exact_identifiers_keep_their_order(): void
    {
        $category = \App\Services\Inventory\InventoryData::insert('categories', ['name' => 'Espectáculos', 'code' => 'SHOW']);
        $this->cometa->forceFill(['category_id' => $category])->save();
        $this->assertContains($this->cometa->id, $this->ids('espectaculos'));
        $this->product('REF-001', 'OTHER');
        $this->assertSame($this->cometa->id, $this->ids('REF-001')[0]);
        $this->assertNotContains($this->cometa->id, $this->ids('REF-01'));
        $this->assertNotContains($this->cometa->id, $this->ids('ref-001'));
    }

    public function test_csv_round_trip_is_idempotent_and_preserves_all_commercial_data(): void
    {
        $products = Product::all()->map->getAttributes()->all();
        $csv = $this->get('/api/products/search/export')->assertOk()->streamedContent();
        $audit = DB::table('inventory_audits')->count();
        for ($i = 0; $i < 2; $i++) {
            $this->post('/api/products/search/import', ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('terms.csv', $csv)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('imported_rows', 2);
        }
        $this->assertSame($products, Product::all()->map->getAttributes()->all());
        $this->assertDatabaseCount('inventory_product_aliases', 3);
        $this->assertDatabaseCount('product_family_product', 1);
        $this->assertSame($audit, DB::table('inventory_audits')->count());
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('product_presentations', 0);
    }

    public function test_invalid_csv_is_atomic_and_misses_require_manual_authorization(): void
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['product_id', 'sku', 'aliases', 'families', 'keywords'], ',', '"', '');
        fputcsv($f, [$this->cometa->id, $this->cometa->sku, '["New term"]', '[]', '[]'], ',', '"', '');
        fputcsv($f, [$this->hulk->id, 'WRONG', '[]', '[]', '[]'], ',', '"', '');
        rewind($f);
        $csv = stream_get_contents($f);
        fclose($f);
        $this->post('/api/products/search/import', ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('terms.csv', $csv)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseMissing('inventory_product_aliases', ['normalized' => 'new term']);
        $this->ids('Bolita nueva');
        $miss = DB::table('product_search_misses')->where('normalized', 'bolita nueva')->value('id');
        $this->getJson('/api/products/search/misses')->assertOk()->assertJsonPath('data.0.id', $miss);
        $this->postJson('/api/products/search/misses/'.$miss.'/resolve', ['target' => 'alias', 'product_id' => $this->cometa->id])->assertOk();
        $this->assertContains($this->cometa->id, $this->ids('Bolita nueva'));
        $this->assertDatabaseHas('product_search_misses', ['id' => $miss, 'review_status' => 'reviewed', 'reviewed_by' => $this->admin->id]);
    }

    public function test_scoped_projection_uses_bounded_queries_with_two_thousand_products(): void
    {
        $rows = [];
        for ($i = 0; $i < 2000; $i++) {
            $rows[] = ['name' => 'Producto de carga '.$i, 'description' => '', 'sku' => 'LOAD-'.$i, 'unit' => 'caja', 'product_role_id' => 1];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('products')->insert($chunk);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $start = hrtime(true);
        $matches = $this->ids('Cebollita');
        $elapsed = (hrtime(true) - $start) / 1e6;
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame([$this->cometa->id], $matches);
        $this->assertLessThan(20, $queries);
        file_put_contents('/tmp/psr-product-search-performance.json', json_encode(['products' => 2002, 'queries' => $queries, 'elapsed_ms' => round($elapsed, 2), 'database' => 'SQLite in-memory', 'note' => 'Controlled test, not production load'], JSON_PRETTY_PRINT));
    }

    public function test_the_configured_cannon_family_includes_all_four_business_examples(): void
    {
        $catalog = app(ProductSearchCatalog::class);
        $family = collect($catalog->families($this->admin))->firstWhere('name', 'Cañones');
        $ids = [$this->hulk->id];
        foreach (['Cañón R-15', 'Cañón mini garra', 'M-1000'] as $i => $name) {
            $ids[] = $this->product($name, 'CANON-'.$i)->id;
        }
        $catalog->assign($this->admin, ['product_ids' => $ids, 'family_id' => $family['id']]);
        $this->assertEqualsCanonicalizing($ids, $this->ids('cañones'));
    }

    public function test_legacy_presentation_aliases_remain_visible_and_audited_when_adopted(): void
    {
        $child = $this->product('Cometa bolsa', 'LEGACY');
        $child->forceFill(['catalog_parent_id' => $this->cometa->id])->save();
        $alias = DB::table('inventory_product_aliases')->insertGetId(['product_id' => $child->id, 'normalized' => 'nombre historico', 'alias' => 'Nombre histórico', 'kind' => 'alias', 'created_by' => $this->admin->id, 'active' => true]);
        $catalog = app(ProductSearchCatalog::class);
        $terms = $catalog->show($this->admin, $this->cometa->id);
        $this->assertContains('Nombre histórico', $terms['aliases']);
        $catalog->save($this->admin, $this->cometa->id, $terms);
        $this->assertDatabaseHas('inventory_product_aliases', ['id' => $alias, 'active' => false]);
        $this->assertDatabaseHas('inventory_product_aliases', ['product_id' => $this->cometa->id, 'normalized' => 'nombre historico', 'active' => true]);
        $this->assertDatabaseHas('inventory_audits', ['action' => 'product_search_terms_saved', 'entity_id' => $this->cometa->id]);
    }

    public function test_family_table_is_paginated_filterable_and_counts_related_products(): void
    {
        for ($i = 0; $i < 21; $i++) {
            app(ProductSearchCatalog::class)->family($this->admin, ['name' => 'Familia '.$i, 'aliases' => ['Alternativo '.$i], 'active' => true]);
        }
        $family = DB::table('product_families')->where('name', 'Cañones')->value('id');
        $this->getJson('/api/products/search/families?table=1')->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('total', 22);
        $this->getJson('/api/products/search/families?table=1&q=Cañones&active=1')->assertOk()->assertJsonPath('data.0.product_count', 1)->assertJsonPath('data.0.id', $family);
        $this->getJson('/api/products/search/families?table=1&active=0')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/products/search/families?table=1&q=Alternativo%2020')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_miss_review_retains_history_and_discard_never_creates_associations(): void
    {
        app(ProductSearch::class)->miss('Término parcial');
        $id = DB::table('product_search_misses')->value('id');
        $aliases = DB::table('inventory_product_aliases')->count();
        $this->postJson('/api/products/search/misses/'.$id.'/discard', ['reason' => 'Captura incompleta'])->assertOk();
        $this->assertDatabaseHas('product_search_misses', ['id' => $id, 'review_status' => 'discarded', 'reviewed_by' => $this->admin->id]);
        $this->assertSame($aliases, DB::table('inventory_product_aliases')->count());
        $this->getJson('/api/products/search/misses?status=pending')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/products/search/misses?status=discarded')->assertOk()->assertJsonPath('total', 1);
        $this->postJson('/api/products/search/misses/'.$id.'/resolve', ['target' => 'alias', 'product_id' => $this->cometa->id])->assertConflict();
        $this->assertDatabaseHas('inventory_audits', ['action' => 'product_search_miss_discarded']);
    }

    public function test_live_queries_do_not_record_fragments_and_explicit_queries_share_normalized_identity(): void
    {
        app(ProductSearch::class)->apply(Product::query(), 'parcial')->get();
        $this->getJson('/api/products/admin-table?q=zzpar')->assertOk();
        $this->getJson('/api/products/search/options?q=zzparc')->assertOk();
        $this->assertDatabaseCount('product_search_misses', 0);
        $this->getJson('/api/products/admin-table?q=zzparcial&record_miss=1')->assertOk();
        $this->getJson('/api/products/admin-table?q=ZZPARCIAL&record_miss=1')->assertOk();
        $this->assertDatabaseCount('product_search_misses', 1);
        $this->assertDatabaseHas('product_search_misses', ['normalized' => 'zzparcial', 'search_count' => 2, 'review_status' => 'pending']);
    }

    public function test_search_csv_preview_validates_without_writes_and_templates_have_no_business_rows(): void
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['product_id', 'sku', 'aliases', 'families', 'keywords'], ',', '"', '');
        fputcsv($f, [$this->cometa->id, $this->cometa->sku, '["Alias revisado"]', '["Familia nueva"]', '[]'], ',', '"', '');
        rewind($f);
        $csv = stream_get_contents($f);
        fclose($f);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('terms.csv', $csv);
        $this->post('/api/products/search/import', ['file' => $file, 'preview' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('row_count', 1)->assertJsonPath('preview', true);
        $this->assertDatabaseMissing('product_families', ['name' => 'Familia nueva']);
        $this->assertDatabaseMissing('inventory_product_aliases', ['alias' => 'Alias revisado']);
        $this->post('/api/products/search/import', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('imported_rows', 1);
        $this->assertDatabaseHas('inventory_product_aliases', ['alias' => 'Alias revisado']);
        $export = $this->get('/api/products/search/export?template=1')->assertOk()->streamedContent();
        $this->assertSame(1, substr_count(trim($export), "\n") + 1);
        $this->assertStringNotContainsString('REF-001', $export);
        $productTemplate = $this->get('/api/products/csv/export?template=1')->assertOk()->streamedContent();
        $this->assertSame(1, substr_count(trim($productTemplate), "\n") + 1);
    }

    public function test_new_review_table_and_transfer_endpoints_keep_management_authorization(): void
    {
        app(ProductSearch::class)->miss('sin asociación');
        $id = DB::table('product_search_misses')->value('id');
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.manage']);
        $this->getJson('/api/products/search/families?table=1')->assertForbidden();
        $this->getJson('/api/products/search/misses?status=all')->assertForbidden();
        $this->postJson('/api/products/search/misses/'.$id.'/discard', ['reason' => 'No permitido'])->assertForbidden();
        $this->get('/api/products/search/export?template=1')->assertForbidden();
        $this->get('/api/products/csv/export?template=1')->assertForbidden();
    }
}
