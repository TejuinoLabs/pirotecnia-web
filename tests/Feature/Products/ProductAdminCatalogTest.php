<?php

namespace Tests\Feature\Products;

use App\Models\User;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Products\ProductAdminCatalog;
use App\Services\Products\ProductBarcode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductAdminCatalogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $base = '/api/products/admin-table';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3125550000']);
        DB::table('product_roles')->insert(['id' => 7, 'name' => 'Tipo real']);
        DB::table('client_types')->insert(['id' => 43, 'name' => 'Tipo vigente', 'description' => 'Prueba']);
        $this->actingAs($this->admin, 'api');
    }

    private function product(string $name = 'Producto histórico', array $extra = []): int
    {
        return app(ProductCatalogService::class)->save($extra + ['name' => $name, 'product_role_id' => 7, 'unit' => 'pz', 'sku' => 'REF-'.Str::random(8)], $this->admin->id)['id'];
    }

    private function presentation(int $product, string $sku = 'ABC-123'): int
    {
        return DB::table('product_presentations')->insertGetId(['product_id' => $product, 'inventory_product_id' => $product, 'name' => 'Pieza', 'sku' => $sku, 'barcode' => '', 'price' => 0, 'cost' => null, 'multiplier_to_base' => 1, 'is_active' => true, 'inventory_mode' => 'independent', 'equivalence_verified' => false]);
    }

    public function test_product_details_expose_logical_removal_and_preserve_presentations_and_prices(): void
    {
        $id = $this->product('Producto para retirar');
        $presentation = $this->presentation($id);
        $type = DB::table('client_types')->value('id');
        app(\App\Services\Products\PresentationPriceMatrix::class)->save($this->admin, ['request_id' => (string) Str::uuid(), 'rows' => [['presentation_id' => $presentation, 'client_type_id' => $type, 'price' => '12.34', 'expected_price' => null]]]);
        $prices = DB::table('price_list_items')->get()->toJson();
        $presentations = DB::table('product_presentations')->get()->toJson();
        $this->actingAs($this->admin)->get('/settings/products/'.$id.'/edit')->assertOk()->assertSee('Eliminar producto');
        $this->get('/settings/products/'.$id)->assertOk()->assertSee('Eliminar producto');
        $this->actingAs($this->admin, 'api')->putJson('/api/products/catalog/'.$id, ['active' => false])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $id, 'active' => false]);
        $this->assertSame($prices, DB::table('price_list_items')->get()->toJson());
        $this->assertSame($presentations, DB::table('product_presentations')->get()->toJson());
        $this->putJson('/api/products/catalog/'.$id, ['active' => false])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $id, 'active' => false]);
    }

    public function test_product_removal_rechecks_permission_and_pending_returns(): void
    {
        $id = $this->product('Con devolución pendiente');
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.manage']);
        $this->putJson('/api/products/catalog/'.$id, ['active' => false])->assertForbidden();
        DB::table('user_permission_denials')->where('user_id', $this->admin->id)->delete();
        $draft = DB::table('inventory_capture_drafts')->insertGetId(['user_id' => $this->admin->id, 'request_id' => (string) Str::uuid(), 'conversation' => '[]']);
        DB::table('inventory_capture_custodies')->insert(['draft_id' => $draft, 'product_id' => $id, 'responsible_id' => $this->admin->id, 'quantity' => 1, 'returned_quantity' => 0]);
        $this->putJson('/api/products/catalog/'.$id, ['active' => false])->assertUnprocessable()->assertJsonPath('message', 'El artículo tiene entregas pendientes de devolución.');
        $this->assertDatabaseHas('products', ['id' => $id, 'active' => true]);
        $this->assertDatabaseCount('inventory_capture_custodies', 1);
    }

    private function versions(): array
    {
        return collect($this->getJson($this->base)->assertOk()->json('data'))->pluck('version', 'id')->all();
    }

    private function bulk(string $action, array $ids, array $extra = []): array
    {
        return $extra + ['request_id' => (string) Str::uuid(), 'action' => $action, 'product_ids' => $ids, 'versions' => $this->versions()];
    }

    public function test_projection_filters_sort_and_pagination_preserve_historical_values(): void
    {
        $category = DB::table('categories')->insertGetId(['name' => 'Categoría vigente', 'code' => 'CAT1']);
        $first = $this->product('Nombre histórico excesivamente largo con datos importados', ['category_id' => $category]);
        for ($i = 0; $i < 16; $i++) {
            $this->product('Otro '.$i, ['active' => false]);
        }
        $before = DB::table('products')->orderBy('id')->get()->toJson();
        $this->getJson($this->base.'?per_page=15&sort=name&direction=asc')->assertOk()->assertJsonPath('total', 17)->assertJsonCount(15, 'data');
        $this->getJson($this->base.'?category_id='.$category.'&active=1')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $first)->assertJsonPath('data.0.category_name', 'Categoría vigente');
        $this->getJson($this->base.'?q=importados')->assertOk()->assertJsonPath('total', 1);
        $aliasId = DB::table('products')->where('name', 'Otro 0')->value('id');
        app(\App\Services\Products\ProductSearchCatalog::class)->save($this->admin, $aliasId, ['aliases' => ['Otro'], 'keywords' => [], 'family_ids' => []]);
        $this->getJson($this->base.'?q=Otro&sort=name&direction=desc')->assertOk()->assertJsonPath('data.0.name', 'Otro 9');
        $this->getJson($this->base.'?sort=name%3Bdelete')->assertUnprocessable();
        $this->assertSame($before, DB::table('products')->orderBy('id')->get()->toJson());
    }

    public function test_prices_distinguish_zero_partial_and_complete_using_actual_types(): void
    {
        $id = $this->product();
        $pres = $this->presentation($id);
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.price_state', 'unconfigured');
        $list = DB::table('price_lists')->insertGetId(['name' => 'Lista vigente', 'description' => 'Prueba', 'default_markup_percent' => 0, 'currency' => 'MXN', 'is_active' => true]);
        DB::table('price_list_items')->insert(['price_list_id' => $list, 'product_presentetion_id' => $pres, 'client_type_id' => 43, 'price' => 0, 'currency' => 'MXN']);
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.zero_prices', 1)->assertJsonPath('data.0.price_state', 'unconfigured');
        DB::table('price_list_items')->update(['price' => 1200]);
        $this->getJson($this->base.'?price_state=complete')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.price_state', 'complete');
        DB::table('client_types')->insert(['id' => 44, 'name' => 'Segundo tipo', 'description' => 'Prueba']);
        $this->getJson($this->base.'?price_state=partial')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.price_state', 'partial');
    }

    public function test_inventory_zero_unknown_and_not_applicable_are_distinct(): void
    {
        $id = $this->product();
        $location = DB::table('inventory_locations')->insertGetId(['name' => 'Almacén', 'code' => 'WH1', 'type' => 'warehouse', 'active' => true, 'inventory_area' => 'polvorin']);
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.inventory.0.registration', 'unknown');
        DB::table('inventory_balances')->insert(['product_id' => $id, 'location_id' => $location, 'quantity' => 0]);
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.inventory.0.registration', 'registered')->assertJsonPath('data.0.inventory.0.physical', 0);
        DB::table('products')->where('id', $id)->update(['tracks_inventory' => false]);
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.inventory.0.registration', 'not_tracked');
    }

    public function test_bulk_category_family_and_activation_are_atomic_audited_and_idempotent(): void
    {
        $ids = [$this->product('Primero'), $this->product('Segundo')];
        $category = DB::table('categories')->insertGetId(['name' => 'Nueva categoría', 'code' => 'CAT2']);
        $family = DB::table('product_families')->insertGetId(['name' => 'Familia real', 'normalized' => 'familia real', 'aliases' => '[]', 'active' => true, 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id]);
        $body = $this->bulk('category', $ids, ['category_id' => $category]);
        $this->postJson($this->base.'/bulk', $body)->assertOk()->assertJsonPath('data.updated', 2);
        $audits = DB::table('inventory_audits')->count();
        $this->postJson($this->base.'/bulk', $body)->assertOk();
        $this->assertSame($audits, DB::table('inventory_audits')->count());
        $this->postJson($this->base.'/bulk', $this->bulk('family', $ids, ['family_ids' => [$family]]))->assertOk();
        $this->assertDatabaseCount('product_family_product', 2);
        $this->getJson($this->base.'?family_id='.$family)->assertOk()->assertJsonPath('total', 2);
        $this->postJson($this->base.'/bulk', $this->bulk('deactivate', $ids))->assertOk();
        $this->assertDatabaseHas('products', ['id' => $ids[0], 'active' => false]);
        $this->postJson($this->base.'/bulk', $this->bulk('activate', $ids))->assertOk();
        $this->assertDatabaseHas('products', ['id' => $ids[1], 'active' => true]);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_stale_bulk_selection_is_rejected_before_any_write(): void
    {
        $id = $this->product();
        $body = $this->bulk('deactivate', [$id]);
        DB::table('products')->where('id', $id)->update(['category_id' => DB::table('categories')->insertGetId(['name' => 'Cambio ajeno', 'code' => 'CAT3'])]);
        $this->postJson($this->base.'/bulk', $body)->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $id, 'active' => true]);
        $this->postJson($this->base.'/bulk', $this->bulk('category', [$id], ['category_id' => null]))->assertOk();
    }

    public function test_bulk_domain_guard_rolls_back_other_selected_products(): void
    {
        $ids = [$this->product('Permitido'), $this->product('Con custodia')];
        // A real domain guard is also used by individual edits.
        $draft = DB::table('inventory_capture_drafts')->insertGetId(['user_id' => $this->admin->id, 'request_id' => (string) Str::uuid(), 'conversation' => '[]']);
        DB::table('inventory_capture_custodies')->insert(['draft_id' => $draft, 'product_id' => $ids[1], 'responsible_id' => $this->admin->id, 'quantity' => 1, 'returned_quantity' => 0]);
        $this->postJson($this->base.'/bulk', $this->bulk('deactivate', $ids))->assertUnprocessable();
        foreach ($ids as $id) {
            $this->assertDatabaseHas('products', ['id' => $id, 'active' => true]);
        }
    }

    public function test_selection_export_and_labels_do_not_change_codes_or_create_references(): void
    {
        $id = $this->product('=Nombre histórico');
        $this->presentation($id, 'ABC-123');
        $before = DB::table('products')->get()->toJson();
        $csv = $this->post($this->base.'/export', ['product_ids' => [$id]], ['Accept' => 'text/csv'])->assertOk()->assertDownload('productos-seleccionados.csv');
        $this->assertStringContainsString("'=Nombre histórico", $csv->streamedContent());
        $this->post($this->base.'/labels', ['product_ids' => [$id]])->assertOk()->assertSee('ABC-123')->assertSee('<svg', false);
        $this->assertSame($before, DB::table('products')->get()->toJson());
        $this->assertDatabaseCount('product_csv_variants', 0);
    }

    public function test_revoked_permissions_apply_to_reads_and_every_bulk_output(): void
    {
        $id = $this->product();
        $body = $this->bulk('deactivate', [$id]);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.manage']);
        foreach (['bulk', 'export', 'labels'] as $route) {
            $this->postJson($this->base.'/'.$route, $route === 'bulk' ? $body : ['product_ids' => [$id]])->assertForbidden();
        }
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'prices.view']);
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.price_state', 'restricted');
        $this->getJson($this->base.'?sort=prices')->assertForbidden();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'inventory.view']);
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.inventory', null);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.view']);
        $this->getJson($this->base)->assertForbidden();
        $this->getJson($this->base.'/options')->assertForbidden();
    }

    public function test_list_queries_do_not_grow_per_product_including_private_photos(): void
    {
        $photo = function ($product) {
            $id = (string) Str::uuid();
            DB::table('admin_media')->insert(['id' => $id, 'created_by' => $this->admin->id, 'kind' => 'image', 'mime_type' => 'image/png', 'size' => 10, 'path' => 'tests/'.$id.'.png']);
            DB::table('products')->where('id', $product)->update(['image_url' => 'https://example.test/admin/media/'.$id]);
        };
        $photo($this->product());
        $service = app(ProductAdminCatalog::class);
        $service->page($this->admin, []);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service->page($this->admin, []);
        $small = count(DB::getQueryLog());
        for ($i = 0; $i < 12; $i++) {
            $photo($this->product('Producto '.$i));
        }
        DB::flushQueryLog();
        $service->page($this->admin, []);
        $large = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($small + 2, $large, 'List projection must use batch queries, including media.');
    }

    public function test_physical_children_are_not_selected_as_another_commercial_product(): void
    {
        $root = $this->product('Producto principal');
        $child = $this->product('Referencia física');
        DB::table('products')->where('id', $child)->update(['catalog_parent_id' => $root]);
        $this->getJson($this->base)->assertOk()->assertJsonPath('total', 1)->assertJsonCount(2, 'data.0.inventory');
        $this->postJson($this->base.'/bulk', ['request_id' => (string) Str::uuid(), 'action' => 'deactivate', 'product_ids' => [$child], 'versions' => [$child => str_repeat('a', 64)]])->assertUnprocessable();
        $this->postJson($this->base.'/labels', ['product_ids' => [$child]])->assertUnprocessable();
    }

    public function test_barcode_preserves_exact_value_and_rejects_unsupported_codes(): void
    {
        $barcode = app(ProductBarcode::class);
        $this->assertStringContainsString('viewBox="0 0 67 50"', $barcode->svg('A'));
        $this->assertNull($barcode->svg('abc'));
        $this->assertNull($barcode->svg('<script>'));
        $this->assertNull($barcode->svg(''));
    }

    public function test_bulk_family_removal_only_removes_explicit_links_and_preserves_other_families(): void
    {
        $id = $this->product();
        $catalog = app(\App\Services\Products\ProductSearchCatalog::class);
        $first = $catalog->family($this->admin, ['name' => 'Primera', 'aliases' => [], 'active' => true]);
        $other = $catalog->family($this->admin, ['name' => 'Otra', 'aliases' => [], 'active' => true]);
        foreach ([$first, $other] as $family) {
            $catalog->assign($this->admin, ['product_ids' => [$id], 'family_id' => $family['id']]);
        }
        $payload = $this->bulk('family_remove', [$id], ['family_ids' => [$first['id']]]);
        $this->postJson($this->base.'/bulk', $payload)->assertOk()->assertJsonPath('data.updated', 1);
        $this->postJson($this->base.'/bulk', $payload)->assertOk();
        $this->assertDatabaseMissing('product_family_product', ['product_id' => $id, 'family_id' => $first['id']]);
        $this->assertDatabaseHas('product_family_product', ['product_id' => $id, 'family_id' => $other['id']]);
        $this->assertDatabaseHas('product_families', ['id' => $first['id']]);
    }

    public function test_summary_uses_the_same_canonical_scope_as_table_and_state_filters(): void
    {
        $first = $this->product('Activo uno');
        $this->product('Activo dos');
        $this->product('Inactivo', ['active' => false]);
        $reference = $this->product('Referencia física');
        DB::table('products')->where('id', $reference)->update(['catalog_parent_id' => $first]);
        $this->getJson($this->base.'/options')->assertOk()->assertJsonPath('data.summary.total', 3)->assertJsonPath('data.summary.active', 2)->assertJsonPath('data.summary.inactive', 1);
        $this->getJson($this->base)->assertOk()->assertJsonPath('total', 3);
        $this->getJson($this->base.'?active=1')->assertOk()->assertJsonPath('total', 2);
        $this->getJson($this->base.'?active=0')->assertOk()->assertJsonPath('total', 1);
        $this->getJson($this->base.'?active=0&q=Inactivo')->assertOk()->assertJsonPath('total', 1);
        $this->getJson($this->base.'/options')->assertOk()->assertJsonPath('data.summary.total', 3);
    }

    public function test_bulk_sales_group_updates_only_selection_and_preserves_families_category_and_values(): void
    {
        $category = DB::table('categories')->insertGetId(['name' => 'Legada', 'code' => 'LEG']);
        $ids = [$this->product('Uno', ['category_id' => $category]), $this->product('Dos')];
        $other = $this->product('Fuera de selección');
        $catalog = app(\App\Services\Products\ProductSearchCatalog::class);
        $family = $catalog->family($this->admin, ['name' => 'Familia vigente', 'aliases' => [], 'active' => true]);
        $catalog->assign($this->admin, ['product_ids' => $ids, 'family_id' => $family['id']]);
        $before = DB::table('products')->whereIn('id', $ids)->get(['id', 'name', 'sku', 'category_id', 'sale_price'])->toJson();
        $payload = $this->bulk('sales_group', $ids, ['sales_group' => 'event']);
        $this->postJson($this->base.'/bulk', $payload)->assertOk()->assertJsonPath('data.updated', 2);
        $this->postJson($this->base.'/bulk', $payload)->assertOk();
        foreach ($ids as $id) {
            $this->assertDatabaseHas('products', ['id' => $id, 'sales_group' => 'event']);
            $this->assertDatabaseHas('product_family_product', ['product_id' => $id, 'family_id' => $family['id']]);
        }
        $this->assertDatabaseHas('products', ['id' => $other, 'sales_group' => 'unclassified']);
        $this->assertSame($before, DB::table('products')->whereIn('id', $ids)->get(['id', 'name', 'sku', 'category_id', 'sale_price'])->toJson());
        $this->getJson($this->base.'?sales_group=event')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.sales_group', 'event');
        $this->assertDatabaseHas('inventory_audits', ['action' => 'product_updated']);
    }

    public function test_bulk_sales_group_rejects_invalid_stale_or_unauthorized_changes(): void
    {
        $id = $this->product();
        $this->postJson($this->base.'/bulk', $this->bulk('sales_group', [$id], ['sales_group' => 'inventado']))->assertUnprocessable();
        $this->postJson($this->base.'/bulk', $this->bulk('sales_group', [$id]))->assertUnprocessable();
        $payload = $this->bulk('sales_group', [$id], ['sales_group' => 'event']);
        DB::table('products')->where('id', $id)->update(['sales_group' => 'toy']);
        $this->postJson($this->base.'/bulk', $payload)->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $id, 'sales_group' => 'toy']);
        $payload = $this->bulk('sales_group', [$id], ['sales_group' => 'unclassified']);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.manage']);
        $this->postJson($this->base.'/bulk', $payload)->assertForbidden();
    }

    public function test_bulk_publication_is_independent_from_product_activation_and_is_idempotent(): void
    {
        $ids = [$this->product('Primero'), $this->product('Segundo')];
        $before = DB::table('products')->orderBy('id')->get()->toJson();
        $body = $this->bulk('publish', $ids, ['authorization_reference' => 'Revisión informativa de temporada', 'publication_confirmed' => true]);
        $this->postJson($this->base.'/bulk', $body)->assertOk()->assertJsonPath('data.updated', 2);
        $audits = DB::table('inventory_audits')->count();
        $this->postJson($this->base.'/bulk', $body)->assertOk();
        $this->assertSame($audits, DB::table('inventory_audits')->count());
        $this->assertSame($before, DB::table('products')->orderBy('id')->get()->toJson());
        foreach ($ids as $id) {
            $this->assertDatabaseHas('public_catalog_entries', ['product_id' => $id, 'publication_state' => 'published', 'active' => true, 'non_regulated_offering' => false, 'image_approved' => false]);
        }
        $this->postJson($this->base.'/bulk', $this->bulk('unpublish', $ids, ['authorization_reference' => 'Retiro informativo de temporada', 'publication_confirmed' => true]))->assertOk();
        $this->assertSame($before, DB::table('products')->orderBy('id')->get()->toJson());
        $this->assertDatabaseHas('public_catalog_entries', ['product_id' => $ids[0], 'publication_state' => 'unpublished']);
        $this->postJson($this->base.'/bulk', $this->bulk('deactivate', $ids))->assertOk();
        $this->postJson($this->base.'/bulk', $this->bulk('activate', $ids))->assertOk();
        $this->assertDatabaseHas('public_catalog_entries', ['product_id' => $ids[0], 'publication_state' => 'unpublished']);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_publication_requires_review_and_settings_permission_and_rolls_back_ineligible_selection(): void
    {
        $ids = [$this->product('Elegible'), $this->product('Inactivo', ['active' => false])];
        $this->postJson($this->base.'/bulk', $this->bulk('publish', [$ids[0]]))->assertUnprocessable()->assertJsonValidationErrors(['authorization_reference', 'publication_confirmed']);
        $body = $this->bulk('publish', $ids, ['authorization_reference' => 'Revisión administrativa', 'publication_confirmed' => true]);
        $this->postJson($this->base.'/bulk', $body)->assertUnprocessable();
        $this->assertDatabaseCount('public_catalog_entries', 0);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'settings.manage']);
        $this->postJson($this->base.'/bulk', $body)->assertForbidden();
        $this->postJson($this->base.'/bulk', $this->bulk('deactivate', [$ids[0]]))->assertOk();
        $this->assertDatabaseCount('public_catalog_entries', 0);
    }

    public function test_publication_preserves_existing_approvals_dates_and_detects_stale_selection(): void
    {
        $id = $this->product();
        app(\App\Services\PublicCatalog\PublicCatalogService::class)->approveProduct($this->admin, $id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'public_description' => 'Descripción previamente revisada', 'visible_from' => now()->subDay()->toDateTimeString(), 'visible_until' => now()->addDay()->toDateTimeString(), 'authorization_reference' => 'Autorización previa documentada']);
        $old = DB::table('public_catalog_entries')->where('product_id', $id)->first();
        $body = $this->bulk('unpublish', [$id], ['authorization_reference' => 'Retiro de la publicación', 'publication_confirmed' => true]);
        DB::table('public_catalog_entries')->where('product_id', $id)->update(['public_description' => 'Descripción revisada en otra sesión']);
        $this->postJson($this->base.'/bulk', $body)->assertConflict();
        $this->postJson($this->base.'/bulk', $this->bulk('unpublish', [$id], ['authorization_reference' => 'Retiro de la publicación', 'publication_confirmed' => true]))->assertOk();
        $row = DB::table('public_catalog_entries')->where('product_id', $id)->first();
        foreach (['image_approved', 'approved_image_url', 'visible_from', 'visible_until', 'non_regulated_offering'] as $field) {
            $this->assertEquals($old->$field, $row->$field);
        }
        $this->assertSame('Descripción revisada en otra sesión', $row->public_description);
        $this->assertDatabaseHas('products', ['id' => $id, 'active' => true]);
        $this->assertDatabaseHas('inventory_audits', ['action' => 'public_product_publication_changed', 'entity_id' => $id]);
    }

    public function test_products_page_exposes_effective_publication_permission_and_honors_revocation(): void
    {
        $this->actingAs($this->admin, 'web');
        $configuration = function ($response): array {
            $this->assertSame(1, preg_match('~<script[^>]*id="inventory-config"[^>]*>(.*?)</script>~s', $response->getContent(), $matches));

            return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        };
        $response = $this->get('/settings/products')->assertOk();
        $permissions = $configuration($response)['permissions'];
        $this->assertContains('products.manage', $permissions);
        $this->assertContains('settings.manage', $permissions, 'The real page must send the publication permission to the selection toolbar.');
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'settings.manage']);
        $response = $this->get('/settings/products')->assertOk();
        $permissions = $configuration($response)['permissions'];
        $this->assertContains('products.manage', $permissions);
        $this->assertNotContains('settings.manage', $permissions, 'Do not expose publication actions after an effective denial.');
    }

    private function stockLocation(string $code, string $type = 'warehouse', bool $active = true): int
    {
        return DB::table('inventory_locations')->insertGetId(['name' => $code, 'code' => $code, 'type' => $type, 'active' => $active]);
    }

    public function test_positive_stock_filter_includes_fractional_child_stock_and_uses_net_physical_balances(): void
    {
        $one = $this->stockLocation('STOCK-1');
        $two = $this->stockLocation('STOCK-2');
        $inactive = $this->stockLocation('INACTIVE', active: false);
        $stand = $this->stockLocation('STAND', 'stand');
        $positive = $this->product('Con saldo');
        $zero = $this->product('Cero');
        $unknown = $this->product('Sin registro');
        $negative = $this->product('Saldo negativo');
        $netNegative = $this->product('Saldo neto negativo');
        $untracked = $this->product('Sin control', ['tracks_inventory' => false]);
        $outside = $this->product('Fuera de almacenes activos');
        $root = $this->product('Con referencia física');
        $child = $this->product('Referencia con decimales');
        DB::table('products')->where('id', $child)->update(['catalog_parent_id' => $root]);
        foreach ([[$positive, $one, 2], [$zero, $one, 0], [$negative, $one, -1], [$untracked, $one, 10], [$outside, $inactive, 10], [$outside, $stand, 10], [$child, $two, 0.125], [$netNegative, $one, 1], [$netNegative, $two, -2]] as [$id, $location, $quantity]) {
            DB::table('inventory_balances')->insert(['product_id' => $id, 'location_id' => $location, 'quantity' => $quantity]);
        }
        $before = DB::table('inventory_balances')->orderBy('id')->get()->toJson();
        $result = $this->getJson($this->base.'?stock_state=positive')->assertOk()->assertJsonPath('total', 2)->json('data');
        $this->assertEqualsCanonicalizing([$positive, $root], array_column($result, 'id'));
        $this->getJson($this->base.'?stock_state=positive&q=referencia')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $root);
        $this->getJson($this->base)->assertOk()->assertJsonPath('total', 8);
        $this->assertSame($before, DB::table('inventory_balances')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_positive_stock_filter_applies_before_pagination_and_rejects_unknown_values(): void
    {
        $location = $this->stockLocation('PAGINATED');
        for ($i = 0; $i < 17; $i++) {
            $id = $this->product('Con stock '.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
            DB::table('inventory_balances')->insert(['product_id' => $id, 'location_id' => $location, 'quantity' => 1]);
        }
        $this->product('A sin existencias');
        $first = $this->getJson($this->base.'?stock_state=positive&per_page=15')->assertOk()->assertJsonPath('total', 17)->assertJsonCount(15, 'data')->json('data');
        $last = $this->getJson($this->base.'?stock_state=positive&per_page=15&page=2')->assertOk()->assertJsonPath('total', 17)->assertJsonCount(2, 'data')->json('data');
        $this->assertCount(17, array_unique(array_column(array_merge($first, $last), 'id')));
        $this->getJson($this->base.'?stock_state=invalid')->assertUnprocessable()->assertJsonValidationErrors('stock_state');
    }

    public function test_stock_filter_respects_warehouse_scope_and_requires_inventory_read_permission(): void
    {
        $allowed = $this->stockLocation('ALLOWED');
        $other = $this->stockLocation('OTHER');
        $visible = $this->product('Visible');
        $hidden = $this->product('Otro almacén');
        DB::table('inventory_balances')->insert([['product_id' => $visible, 'location_id' => $allowed, 'quantity' => 1], ['product_id' => $hidden, 'location_id' => $other, 'quantity' => 5]]);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $role = DB::table('roles')->where('name', 'warehouse_manager')->value('id');
        DB::table('roles')->where('id', $role)->update(['permissions_configured' => true]);
        foreach (['products.view', 'inventory.view'] as $permission) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission' => $permission]);
        }
        $actor = User::factory()->create(['role_id' => $role, 'phone' => '3125550301']);
        DB::table('authorization_scopes')->insert(['user_id' => $actor->id, 'kind' => 'warehouse', 'resource_id' => $allowed]);
        $this->actingAs($actor, 'api');
        $page = app(ProductAdminCatalog::class)->page($actor, ['stock_state' => 'positive'])->toArray();
        $this->assertSame(1, $page['total']);
        $this->assertSame($visible, $page['data'][0]['id']);
        $this->actingAs($this->admin, 'api');
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'inventory.view']);
        $this->getJson($this->base.'?stock_state=positive')->assertForbidden();
        $this->getJson($this->base)->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.inventory', null);
    }
}
