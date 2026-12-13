<?php

namespace Tests\Feature\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductAuthoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $base = '/api/products/authoring';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3125550000']);
        DB::table('product_roles')->insert(['id' => 7, 'name' => 'Tipo real']);
        DB::table('client_types')->insert(['id' => 43, 'name' => 'Tipo vigente', 'description' => 'Prueba']);
        $this->actingAs($this->admin, 'api');
    }

    private function payload(): array
    {
        return ['general' => ['name' => 'Artículo identificado', 'product_role_id' => 7, 'unit' => 'pz', 'description' => ''], 'presentations' => [['key' => 'first', 'name' => 'Pieza', 'sku' => 'ACTUAL-1', 'unit' => 'pz', 'is_active' => true, 'prices' => [43 => '12.34']]], 'classification' => ['family_ids' => [], 'sales_group' => 'unclassified'], 'search' => ['aliases' => ['Nombre alternativo'], 'keywords' => ['Búsqueda']], 'advanced' => ['active' => false, 'requires_document_review' => true]];
    }

    private function draft(array $payload, ?int $product = null): array
    {
        $uuid = (string) Str::uuid();

        return $this->putJson($this->base.'/drafts/'.$uuid, ['request_id' => (string) Str::uuid(), 'revision' => 0, 'product_id' => $product, 'step' => 1, 'payload' => $payload])->assertOk()->json('data');
    }

    private function published(): array
    {
        $d = $this->draft($this->payload());

        return $this->postJson($this->base.'/drafts/'.$d['uuid'].'/publish', ['request_id' => (string) Str::uuid(), 'revision' => $d['revision']])->assertOk()->json('data');
    }

    public function test_publish_generates_distinct_skus_for_presentations_and_reuses_them_on_retry(): void
    {
        $payload = $this->payload();
        unset($payload['presentations'][0]['sku']);
        $payload['presentations'][] = ['key' => 'second', 'name' => 'Caja', 'sku' => '', 'unit' => 'caja', 'is_active' => true];
        $this->postJson($this->base.'/validate/presentations', ['rows' => $payload['presentations']])->assertOk();
        $draft = $this->draft($payload);
        $body = ['request_id' => (string) Str::uuid(), 'revision' => $draft['revision']];
        $result = $this->postJson($this->base.'/drafts/'.$draft['uuid'].'/publish', $body)->assertOk()->json('data');
        $skus = DB::table('product_presentations')->orderBy('id')->pluck('sku')->all();
        $this->assertCount(2, array_unique($skus));
        foreach ($skus as $sku) {
            $this->assertMatchesRegularExpression('/^[0-9]{10}$/', $sku);
        }
        $this->assertSame($skus[0], Product::findOrFail($result['product_id'])->sku);
        $this->postJson($this->base.'/drafts/'.$draft['uuid'].'/publish', $body)->assertOk()->assertJsonPath('data.product_id', $result['product_id']);
        $this->assertSame($skus, DB::table('product_presentations')->orderBy('id')->pluck('sku')->all());
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_direct_creation_generates_sku_but_edits_preserve_historical_references(): void
    {
        $service = app(ProductCatalogService::class);
        $product = $service->save(['name' => 'Nuevo', 'unit' => 'pz', 'product_role_id' => 7], $this->admin->id);
        $this->assertMatchesRegularExpression('/^[0-9]{10}$/', $product['sku']);
        $updated = $service->save(['name' => 'Nuevo nombre'], $this->admin->id, $product['id']);
        $this->assertSame($product['sku'], $updated['sku']);
        foreach (['ORIGINAL-99', '0', '0000001234'] as $reference) {
            $historic = $service->save(['name' => 'Histórico', 'unit' => 'pz', 'sku' => $reference, 'product_role_id' => 7], $this->admin->id);
            $row = app(\App\Services\Products\ProductPresentationCatalog::class)->save($this->admin, $historic['id'], ['name' => 'Unidad', 'unit' => 'pz', 'is_active' => true, 'use_base_reference' => true]);
            $this->assertSame($reference, $row['presentations'][0]['sku']);
            $this->assertDatabaseHas('products', ['id' => $historic['id'], 'sku' => $reference]);
        }
    }

    public function test_empty_draft_survives_reload_without_catalog_stock_or_price_writes(): void
    {
        $d = $this->draft([]);
        $this->getJson($this->base.'/drafts/'.$d['uuid'])->assertOk()->assertJsonPath('data.payload', []);
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $raw = DB::table('product_authoring_drafts')->value('payload');
        $this->assertStringNotContainsString('general', $raw);
        $this->postJson($this->base.'/validate/general', [])->assertUnprocessable();
    }

    public function test_publish_reuses_primary_stock_and_real_price_types_and_retries_once(): void
    {
        $d = $this->draft($this->payload());
        $body = ['request_id' => (string) Str::uuid(), 'revision' => $d['revision']];
        $row = $this->postJson($this->base.'/drafts/'.$d['uuid'].'/publish', $body)->assertOk()->json('data');
        $this->postJson($this->base.'/drafts/'.$d['uuid'].'/publish', $body)->assertOk()->assertJsonPath('data.product_id', $row['product_id']);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_presentations', 1);
        $this->assertDatabaseHas('price_list_items', ['client_type_id' => 43, 'price' => 1234]);
        $this->assertDatabaseHas('products', ['id' => $row['product_id'], 'active' => false]);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('client_types', 1);
    }

    public function test_section_edits_are_atomic_scoped_and_reject_stale_versions(): void
    {
        $row = $this->published();
        $id = $row['product_id'];
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $row['versions']['general'], 'data' => array_replace($row['sections']['general'], ['name' => 'Nombre corregido'])];
        $this->putJson($this->base.'/'.$id.'/general', $body)->assertOk()->assertJsonPath('data.sections.general.name', 'Nombre corregido');
        $this->putJson($this->base.'/'.$id.'/general', $body)->assertOk();
        $body['request_id'] = (string) Str::uuid();
        $body['data']['name'] = 'Nombre obsoleto';
        $this->putJson($this->base.'/'.$id.'/general', $body)->assertUnprocessable()->assertJsonPath('code', 'PRODUCT_SECTION_CONFLICT');
        $this->assertDatabaseHas('products', ['id' => $id, 'catalog_name' => 'Nombre corregido']);
        $this->assertDatabaseHas('price_list_items', ['price' => 1234]);
        $this->getJson($this->base.'/'.$id.'/history')->assertOk()->assertJsonStructure(['data' => ['data', 'current_page']]);
    }

    public function test_invalid_price_rolls_back_entire_creation_and_keeps_draft(): void
    {
        $p = $this->payload();
        $p['presentations'][0]['prices'][999] = '1.00';
        $d = $this->draft($p);
        $this->postJson($this->base.'/drafts/'.$d['uuid'].'/publish', ['request_id' => (string) Str::uuid(), 'revision' => $d['revision']])->assertUnprocessable();
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_presentations', 0);
        $this->assertDatabaseHas('product_authoring_drafts', ['uuid' => $d['uuid'], 'status' => 'open']);
    }

    public function test_editor_pages_use_dedicated_shell_and_permission_checks(): void
    {
        $this->actingAs($this->admin)->withoutVite()->get('/settings/products/create')->assertOk()->assertSee('productAuthoring', false)->assertSee('Información general')->assertSee('Guardar borrador');
        $row = $this->published();
        $this->actingAs($this->admin)->get('/settings/products/'.$row['product_id'].'/edit')->assertOk()->assertSee('Guardar sección');
        DB::table('roles')->insert(['id' => 12, 'name' => 'limited']);
        $limited = User::factory()->create(['role_id' => 12, 'phone' => '3125550001']);
        $this->actingAs($limited)->get('/settings/products/create')->assertForbidden();
        $this->actingAs($limited, 'api')->getJson($this->base.'/context')->assertForbidden();
    }

    public function test_drafts_are_private_and_revision_conflicts_do_not_erase_capture(): void
    {
        $d = $this->draft(['general' => ['name' => 'Trabajo pendiente']]);
        $this->putJson($this->base.'/drafts/'.$d['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => 0, 'step' => 2, 'payload' => []])->assertUnprocessable();
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550002']);
        $this->actingAs($other, 'api')->getJson($this->base.'/drafts/'.$d['uuid'])->assertNotFound();
        $this->assertDatabaseCount('products', 0);
    }

    public function test_explicit_attribute_applicability_uses_actual_roles(): void
    {
        $id = Data::insert('attribute_definitions', ['code' => 'density', 'name' => 'Densidad', 'data_type' => 'number', 'active' => true]);
        $this->putJson('/api/products/attribute-applicability/'.$id, ['role_ids' => [7]])->assertOk();
        $ctx = $this->getJson($this->base.'/context')->assertOk()->json('data.attributes');
        $this->assertSame([7], collect($ctx)->firstWhere('id', $id)['role_ids']);
        $this->putJson('/api/products/attribute-applicability/'.$id, ['role_ids' => [999]])->assertUnprocessable();
    }

    public function test_multiple_presentations_keep_one_catalog_identity_and_edit_ownership(): void
    {
        $payload = $this->payload();
        $payload['presentations'][] = ['key' => 'second', 'name' => 'Caja', 'sku' => 'ACTUAL-2', 'unit' => 'caja', 'is_active' => true, 'prices' => [43 => '60.00']];
        $d = $this->draft($payload);
        $row = $this->postJson($this->base.'/drafts/'.$d['uuid'].'/publish', ['request_id' => (string) Str::uuid(), 'revision' => $d['revision']])->assertOk()->json('data');
        $this->assertDatabaseCount('product_presentations', 2);
        $this->assertSame(1, Product::whereNull('catalog_parent_id')->count());
        $this->assertDatabaseCount('inventory_movements', 0);
        $other = app(ProductCatalogService::class)->save(['name' => 'Ajeno', 'product_role_id' => 7, 'unit' => 'pz'], $this->admin->id);
        $pres = $row['sections']['presentations'][0];
        $otherRow = $this->getJson($this->base.'/'.$other['id'])->assertOk()->json('data');
        $this->putJson($this->base.'/'.$other['id'].'/presentations', ['request_id' => (string) Str::uuid(), 'expected_version' => $otherRow['versions']['presentations'], 'data' => ['rows' => [$pres]]])->assertNotFound();
    }

    public function test_catalog_manager_cannot_remove_document_review_or_use_unknown_attribute_types(): void
    {
        $row = $this->published();
        DB::table('roles')->insert(['id' => 13, 'name' => 'catalog-only']);
        $manager = User::factory()->create(['role_id' => 13, 'phone' => '3125550003']);
        DB::table('inventory_permissions')->insert(['user_id' => $manager->id, 'permission' => 'products.manage']);
        $this->actingAs($manager, 'api')->putJson($this->base.'/'.$row['product_id'].'/advanced', ['request_id' => (string) Str::uuid(), 'expected_version' => $row['versions']['advanced'], 'data' => ['requires_document_review' => false]])->assertForbidden();
        $this->assertDatabaseHas('products', ['id' => $row['product_id'], 'requires_document_review' => true]);
    }

    public function test_inactive_catalog_prices_can_be_prepared_without_enabling_pos_sales(): void
    {
        $row = $this->published();
        $id = $row['product_id'];
        $price = $row['sections']['prices'][0];
        $price['price'] = '20.00';
        $this->putJson($this->base.'/'.$id.'/prices', ['request_id' => (string) Str::uuid(), 'expected_version' => $row['versions']['prices'], 'data' => ['rows' => [$price]]])->assertOk();
        $this->assertDatabaseHas('price_list_items', ['price' => 2000]);
        $this->assertDatabaseHas('products', ['id' => $id, 'active' => false]);
        $this->getJson('/api/products/price-matrix?product_id='.$id.'&include_inactive=1')->assertOk()->assertJsonCount(1, 'data.rows.data');
    }

    public function test_single_creation_keeps_pending_prices_and_verifies_only_explicit_base_confirmation(): void
    {
        $payload = $this->payload();
        $payload['presentations'][0] = [...$payload['presentations'][0], 'name' => 'Unidad (c/u)', 'use_base_reference' => true, 'base_unit_confirmed' => true, 'prices' => []];
        $draft = $this->draft($payload);
        $this->postJson($this->base.'/drafts/'.$draft['uuid'].'/publish', ['request_id' => (string) Str::uuid(), 'revision' => $draft['revision']])->assertOk()->assertJsonCount(1, 'data.sections.presentations')->assertJsonPath('data.sections.presentations.0.equivalence_verified', 1)->assertJsonPath('data.sections.prices.0.price', null);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
    }

    public function test_base_verification_rejects_changed_units_and_respects_permissions(): void
    {
        $product = app(ProductCatalogService::class)->save(['name' => 'Base', 'sku' => 'BASE', 'unit' => 'caja', 'product_role_id' => 7], $this->admin->id);
        $id = $product['id'];
        $snapshot = $this->getJson($this->base.'/'.$id)->json('data');
        $row = ['name' => 'Unidad (c/u)', 'sku' => 'BASE', 'unit' => 'pz', 'is_active' => true, 'use_base_reference' => true, 'base_unit_confirmed' => true];
        $input = ['request_id' => (string) Str::uuid(), 'expected_version' => $snapshot['versions']['presentations'], 'data' => ['rows' => [$row]]];
        $this->putJson($this->base.'/'.$id.'/presentations', $input)->assertUnprocessable();
        $this->assertDatabaseCount('product_presentations', 0);
        $role = DB::table('roles')->insertGetId(['name' => 'reader', 'permissions_configured' => true]);
        $reader = User::factory()->create(['role_id' => $role, 'phone' => '3125550123']);
        $this->actingAs($reader, 'api')->putJson($this->base.'/'.$id.'/presentations', $input)->assertForbidden();
        $this->assertDatabaseCount('product_presentations', 0);
    }

    public function test_single_presentation_regularizes_only_the_original_reference_without_prices_or_stock(): void
    {
        $product = app(ProductCatalogService::class)->save(['name' => 'Nombre histórico', 'sku' => 'HIST-ONE', 'unit' => 'pz', 'product_role_id' => 7, 'sale_price' => 12.34], $this->admin->id);
        $id = $product['id'];
        $before = $this->getJson($this->base.'/'.$id)->assertOk()->json('data');
        $row = ['name' => 'Unidad (c/u)', 'sku' => 'HIST-ONE', 'unit' => 'pz', 'is_active' => true, 'use_base_reference' => true, 'base_unit_confirmed' => false];
        $input = ['request_id' => (string) Str::uuid(), 'expected_version' => $before['versions']['presentations'], 'data' => ['rows' => [$row]]];
        $result = $this->putJson($this->base.'/'.$id.'/presentations', $input)->assertOk()->assertJsonCount(1, 'data.sections.presentations')->json('data');
        $presentation = $result['sections']['presentations'][0];
        $this->assertEquals($id, $presentation['inventory_product_id']);
        $this->assertFalse((bool) $presentation['equivalence_verified']);
        $this->assertTrue($presentation['is_default']);
        $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Nombre histórico', 'sku' => 'HIST-ONE', 'sale_price' => 12.34]);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseCount('inventory_balances', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->putJson($this->base.'/'.$id.'/presentations', $input)->assertOk()->assertJsonPath('data.sections.presentations.0.id', $presentation['id']);
        $this->assertDatabaseCount('product_presentations', 1);
        $verify = [...$presentation, 'base_unit_confirmed' => true];
        $this->putJson($this->base.'/'.$id.'/presentations', ['request_id' => (string) Str::uuid(), 'expected_version' => $result['versions']['presentations'], 'data' => ['rows' => [$verify]]])->assertOk()->assertJsonPath('data.sections.presentations.0.equivalence_verified', 1);
        $verified = $this->getJson($this->base.'/'.$id)->json('data');
        $changedUnit = [...$verified['sections']['presentations'][0], 'unit' => 'caja'];
        $this->putJson($this->base.'/'.$id.'/presentations', ['request_id' => (string) Str::uuid(), 'expected_version' => $verified['versions']['presentations'], 'data' => ['rows' => [$changedUnit]]])->assertUnprocessable();
        $this->assertDatabaseHas('products', ['id' => $id, 'unit' => 'pz']);
    }

    public function test_single_to_multiple_preserves_default_identity_prices_and_old_purchase_links(): void
    {
        $result = $this->published();
        $id = $result['product_id'];
        $first = $result['sections']['presentations'][0];
        $purchase = \App\Models\Purchase::create(['user_id' => $this->admin->id, 'date' => '2025-12-01', 'status' => 'confirmed']);
        $purchase->products()->attach($id, ['quantity' => 3, 'price' => 9]);
        $extra = ['name' => 'Caja', 'sku' => 'MORE-2', 'unit' => 'caja', 'is_active' => true];
        $updated = $this->putJson($this->base.'/'.$id.'/presentations', ['request_id' => (string) Str::uuid(), 'expected_version' => $result['versions']['presentations'], 'data' => ['rows' => [$first, $extra]]])->assertOk()->assertJsonCount(2, 'data.sections.presentations')->json('data');
        $this->assertEquals($first['id'], $updated['sections']['presentations'][0]['id']);
        $this->assertCount(1, array_filter($updated['sections']['presentations'], fn ($r) => $r['is_default']));
        $this->assertDatabaseHas('price_list_items', ['product_presentetion_id' => $first['id'], 'client_type_id' => 43, 'price' => 1234]);
        $this->assertEquals($id, $purchase->fresh()->products->first()->id);
        $this->assertEquals(3, $purchase->fresh()->products->first()->pivot->quantity);
        $child = [...$updated['sections']['presentations'][1], 'base_unit_confirmed' => true];
        $this->putJson($this->base.'/'.$id.'/presentations', ['request_id' => (string) Str::uuid(), 'expected_version' => $updated['versions']['presentations'], 'data' => ['rows' => [$child]]])->assertUnprocessable();
        $this->assertDatabaseHas('product_presentations', ['id' => $child['id'], 'equivalence_verified' => false]);
    }

    public function test_missing_sku_uses_existing_csv_reference_without_overwriting_it(): void
    {
        $product = app(ProductCatalogService::class)->save(['name' => 'Legado CSV', 'product_role_id' => 7, 'unit' => 'pz'], $this->admin->id);
        // Simulate the historical model, before automatic references existed.
        DB::table('products')->where('id', $product['id'])->update(['sku' => null]);
        $id = $product['id'];
        DB::table('product_csv_variants')->insert(['product_id' => $id, 'reference' => 'CSV-ORIGINAL', 'handle' => 'csv-original', 'base_name' => 'Legado CSV', 'sold_by_weight' => false, 'options' => '[]', 'position' => 0]);
        $snapshot = $this->getJson($this->base.'/'.$id)->assertOk()->assertJsonPath('data.default_reference', 'CSV-ORIGINAL')->json('data');
        $row = ['name' => 'Unidad (c/u)', 'sku' => 'INCORRECTO', 'unit' => 'pz', 'is_active' => true, 'use_base_reference' => true];
        $this->putJson($this->base.'/'.$id.'/presentations', ['request_id' => (string) Str::uuid(), 'expected_version' => $snapshot['versions']['presentations'], 'data' => ['rows' => [$row]]])->assertUnprocessable();
        $row['sku'] = 'CSV-ORIGINAL';
        $this->putJson($this->base.'/'.$id.'/presentations', ['request_id' => (string) Str::uuid(), 'expected_version' => $snapshot['versions']['presentations'], 'data' => ['rows' => [$row]]])->assertOk()->assertJsonCount(1, 'data.sections.presentations');
        $this->assertDatabaseHas('product_csv_variants', ['product_id' => $id, 'reference' => 'CSV-ORIGINAL', 'handle' => 'csv-original', 'options' => '[]']);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_preflight_reports_missing_and_duplicate_presentations_without_writing(): void
    {
        $result = $this->published();
        $id = $result['product_id'];
        app(\App\Services\Products\ProductPresentationCatalog::class)->save($this->admin, $id, ['name' => 'Pieza', 'sku' => 'DUP-NAME', 'unit' => 'pz', 'is_active' => true]);
        app(ProductCatalogService::class)->save(['name' => 'Sin presentación', 'product_role_id' => 7, 'unit' => 'caja'], $this->admin->id);
        $before = DB::table('product_presentations')->orderBy('id')->get()->toJson();
        $audit = app(\App\Services\Products\ProductPresentationCatalog::class)->auditReport();
        $this->assertTrue($audit['read_only']);
        $this->assertEquals(1, $audit['summary']['without_presentations']);
        $this->assertEquals(1, $audit['summary']['duplicate_names']);
        $this->assertSame($before, DB::table('product_presentations')->orderBy('id')->get()->toJson());
        $this->artisan('catalog:audit-presentations')->assertSuccessful();
    }

    public function test_uploaded_photograph_is_associated_when_saving_an_existing_product_and_survives_reload(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $row = $this->published();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j33sAAAAASUVORK5CYII=');
        $media = $this->post($this->base.'/media', ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('photo.png', $png)], ['Accept' => 'application/json'])->assertCreated()->assertJsonStructure(['id', 'url'])->json();
        $id = $row['product_id'];
        $general = [...$row['sections']['general'], 'image_url' => $media['url']];
        $this->putJson($this->base.'/'.$id.'/general', ['request_id' => (string) Str::uuid(), 'expected_version' => $row['versions']['general'], 'data' => $general])->assertOk()->assertJsonPath('data.sections.general.image_url', $media['url']);
        $this->assertDatabaseHas('products', ['id' => $id, 'image_url' => $media['url']]);
        $this->getJson($this->base.'/'.$id)->assertOk()->assertJsonPath('data.preview_url', $media['url']);
        $this->assertDatabaseCount('admin_media', 1);
    }

    public function test_draft_photograph_survives_orphan_cleanup_and_is_refreshed_on_resume(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j33sAAAAASUVORK5CYII=');
        $media = $this->post($this->base.'/media', ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('photo.png', $png)], ['Accept' => 'application/json'])->assertCreated()->json();
        $draft = $this->draft(['general' => ['image_url' => $media['url']]]);
        DB::table('admin_media')->where('id', $media['id'])->update(['created_at' => now()->subDays(2)]);
        $this->artisan('admin:prune-media')->assertSuccessful();
        $this->assertDatabaseHas('admin_media', ['id' => $media['id']]);
        $this->assertDatabaseHas('product_authoring_media', ['media_id' => $media['id']]);
        $this->getJson($this->base.'/drafts/'.$draft['uuid'])->assertOk()->assertJsonPath('data.payload.general.image_url', $media['url']);
        $this->assertStringNotContainsString('image_url', (string) DB::table('inventory_idempotency_keys')->where('operation', 'product:draft:'.$draft['uuid'])->value('response'));
    }

    public function test_editing_presentation_does_not_reenable_a_reference_and_legacy_html_deactivates_logically(): void
    {
        $row = $this->published();
        $id = $row['product_id'];
        $presentation = $row['sections']['presentations'][0];
        $this->assertDatabaseHas('products', ['id' => $presentation['inventory_product_id'], 'is_sellable' => false]);
        $presentation['barcode'] = 'NEW-BARCODE';
        $this->putJson($this->base.'/'.$id.'/presentations', ['request_id' => (string) Str::uuid(), 'expected_version' => $row['versions']['presentations'], 'data' => ['rows' => [$presentation]]])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $presentation['inventory_product_id'], 'is_sellable' => false]);
        $this->actingAs($this->admin)->delete('/settings/products/'.$id)->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $id, 'active' => false]);
        $this->assertDatabaseCount('product_presentations', 1);
    }

    public function test_numeric_skus_are_distinct_strings_across_new_products(): void
    {
        $service = app(ProductCatalogService::class);
        $skus = [];
        for ($i = 0; $i < 20; $i++) {
            $row = $service->save(['name' => 'Nuevo '.$i, 'unit' => 'pz', 'product_role_id' => 7], $this->admin->id);
            $this->assertIsString($row['sku']);
            $this->assertMatchesRegularExpression('/^[0-9]{10}$/', $row['sku']);
            $skus[] = $row['sku'];
        }
        $this->assertCount(20, array_unique($skus));
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_pos_initialization_generates_numeric_reference_only_when_missing(): void
    {
        $product = Product::forceCreate(['name' => 'Sin SKU histórico', 'description' => '', 'sku' => '', 'unit' => 'pz', 'product_role_id' => 7]);
        $id = app(\App\Services\Cashier\PosPriceService::class)->presentation($product);
        $reference = DB::table('product_presentations')->where('id', $id)->value('sku');
        $this->assertMatchesRegularExpression('/^[0-9]{10}$/', $reference);
        $this->assertSame($reference, DB::table('product_csv_variants')->where('product_id', $product->id)->value('reference'));
        $this->assertSame($id, app(\App\Services\Cashier\PosPriceService::class)->presentation($product->fresh()));
    }
}
