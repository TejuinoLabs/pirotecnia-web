<?php

namespace Tests\Feature\Products;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Products\ProductContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductContentTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Product $product;

    private string $base = '/api/products/authoring';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Role::create(['id' => 1, 'name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => 1, 'phone' => '3125550011']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Producto físico', 'catalog_name' => 'Nombre comercial', 'sku' => 'MEDIA-1', 'description' => 'Descripción interna', 'unit' => 'pz', 'product_role_id' => 1, 'active' => true, 'is_sellable' => true, 'requires_document_review' => false])->save();
        $this->actingAs($this->actor, 'api');
    }

    private function photo(bool $cover = true): array
    {
        $file = $this->post($this->base.'/media', ['file' => UploadedFile::fake()->image('producto.png', 120, 80)], ['Accept' => 'application/json'])->assertCreated()->json();

        return ['admin_media_id' => $file['id'], 'video_url' => null, 'presentation_id' => null, 'title' => 'Fotografía', 'description' => '', 'alt' => 'Vista del producto', 'is_cover' => $cover, 'is_public' => false, 'rights_confirmed' => false];
    }

    private function save(string $section, array $data)
    {
        $current = $this->getJson($this->base.'/'.$this->product->id)->assertOk()->json('data');

        return $this->putJson($this->base.'/'.$this->product->id.'/'.$section, ['request_id' => (string) Str::uuid(), 'expected_version' => $current['versions'][$section], 'data' => $data]);
    }

    public function test_photos_are_associated_reordered_and_selected_as_the_shared_primary_without_changing_inventory(): void
    {
        $one = $this->photo();
        $two = $this->photo(false);
        $saved = $this->save('multimedia', ['items' => [$one, $two], 'presentations' => []])->assertOk()->json('data.sections.multimedia');
        $this->assertStringContainsString($one['admin_media_id'], $this->product->fresh()->image_url);
        $saved['items'] = array_reverse($saved['items']);
        $saved['items'][0]['is_cover'] = true;
        $saved['items'][1]['is_cover'] = false;
        $this->save('multimedia', $saved)->assertOk();
        $this->assertStringContainsString($two['admin_media_id'], $this->product->fresh()->image_url);
        $this->assertSame([$two['admin_media_id'], $one['admin_media_id']], DB::table('website_commercial_media')->orderBy('sort_order')->pluck('admin_media_id')->all());
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'name' => 'Producto físico', 'catalog_name' => 'Nombre comercial']);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_multiple_videos_accept_only_normalized_providers_and_reject_script_urls_atomically(): void
    {
        $video = fn ($url) => ['video_url' => $url, 'admin_media_id' => null, 'title' => 'Demostración', 'alt' => '', 'is_cover' => false, 'is_public' => false, 'rights_confirmed' => false];
        $this->save('multimedia', ['items' => [$video('https://youtu.be/abcdefghijk'), $video('https://vimeo.com/12345678')], 'presentations' => []])->assertOk();
        $this->assertDatabaseHas('website_commercial_media', ['provider' => 'youtube', 'video_url' => 'https://www.youtube.com/watch?v=abcdefghijk']);
        $this->assertDatabaseHas('website_commercial_media', ['provider' => 'vimeo']);
        $this->save('multimedia', ['items' => [$video('javascript:alert(1)')], 'presentations' => []])->assertUnprocessable();
        $this->assertDatabaseCount('website_commercial_media', 2);
    }

    public function test_presentations_inherit_content_and_can_override_it_without_duplicating_the_files(): void
    {
        $id = DB::table('product_presentations')->insertGetId(['product_id' => $this->product->id, 'inventory_product_id' => $this->product->id, 'name' => 'Caja', 'sku' => 'MEDIA-BOX', 'barcode' => '', 'price' => '0', 'multiplier_to_base' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->save('commercial', ['summary' => 'Descripción compartida', 'description' => 'Detalle general', 'status' => 'draft'])->assertOk();
        $one = $this->photo();
        $this->save('multimedia', ['items' => [$one], 'presentations' => []])->assertOk();
        $inherited = app(ProductContentService::class)->detail($this->actor, $this->product->id, $id);
        $this->assertTrue($inherited['inherited_media']);
        $this->assertSame('Detalle general', $inherited['commercial']['description']);
        $two = $this->photo();
        $two['presentation_id'] = $id;
        $this->save('multimedia', ['items' => [$one, $two], 'presentations' => [['id' => $id, 'summary' => '', 'description' => 'Detalle de caja']]])->assertOk();
        $own = app(ProductContentService::class)->detail($this->actor, $this->product->id, $id);
        $this->assertFalse($own['inherited_media']);
        $this->assertSame('Detalle de caja', $own['commercial']['description']);
        $this->assertCount(1, $own['media']);
        $this->assertDatabaseCount('admin_media', 2);
    }

    public function test_deleting_associations_and_pruning_never_delete_shared_library_files(): void
    {
        $one = $this->photo();
        $this->save('multimedia', ['items' => [$one], 'presentations' => []])->assertOk();
        $file = DB::table('admin_media')->where('id', $one['admin_media_id'])->first();
        DB::table('admin_media')->where('id', $file->id)->update(['created_at' => now()->subDays(2)]);
        $this->save('multimedia', ['items' => [], 'presentations' => []])->assertOk();
        app(\App\Services\Admin\AdminMediaService::class)->prune();
        Storage::disk('local')->assertExists($file->path);
        $this->assertDatabaseHas('admin_media', ['id' => $file->id]);
    }

    public function test_publication_requires_independent_permission_explicit_rights_and_a_public_photo(): void
    {
        $this->save('commercial', ['summary' => 'Ficha autorizada', 'status' => 'published', 'rights_confirmed' => true])->assertUnprocessable();
        $one = $this->photo();
        $one['is_public'] = true;
        $one['rights_confirmed'] = true;
        $this->save('multimedia', ['items' => [$one], 'presentations' => []])->assertOk();
        $this->save('commercial', ['summary' => 'Ficha autorizada', 'status' => 'published', 'rights_confirmed' => true])->assertOk();
        $role = Role::create(['name' => 'product-content-editor', 'permissions_configured' => true]);
        foreach (['products.manage', 'products.view', 'inventory.view'] as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }
        $editor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550022']);
        $this->actingAs($editor, 'api');
        $this->save('commercial', ['summary' => 'No autorizado', 'status' => 'published', 'rights_confirmed' => true])->assertForbidden();
        $this->assertDatabaseHas('website_commercial_profiles', ['product_id' => $this->product->id, 'summary' => 'Ficha autorizada']);
    }

    private function authorizeCatalog(): void
    {
        $catalog = app(\App\Services\PublicCatalog\PublicCatalogService::class);
        $catalog->configure($this->actor, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => false, 'authorization_reference' => 'Autorización sintética', 'distance_method' => 'radius', 'minimum_fee' => '0.00', 'ranges' => []]);
        $catalog->approveProduct($this->actor, $this->product->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Autorización sintética']);
    }

    public function test_public_detail_requires_catalog_approval_filters_private_media_and_revokes_direct_image_access(): void
    {
        $one = $this->photo();
        $one['is_public'] = true;
        $one['rights_confirmed'] = true;
        $private = $this->photo(false);
        $private['description'] = 'Archivo privado de revisión';
        $this->save('multimedia', ['items' => [$one, $private], 'presentations' => []])->assertOk();
        $this->save('commercial', ['summary' => 'Resumen público', 'description' => 'Detalle para clientes', 'visual_features' => 'Aspecto dorado', 'status' => 'draft'])->assertOk();
        $profile = \App\Models\WebsiteCommercialProfile::firstOrFail();
        $url = route('organizer.product', ['profile' => $profile->id, 'slug' => $profile->slug]);
        $this->get($url)->assertNotFound();
        $this->save('commercial', ['summary' => 'Resumen público', 'description' => 'Detalle para clientes', 'visual_features' => 'Aspecto dorado', 'status' => 'published', 'rights_confirmed' => true])->assertOk();
        $this->get($url)->assertNotFound();
        $this->authorizeCatalog();
        $this->get($url)->assertOk()->assertSee('Detalle para clientes')->assertSee('Aspecto dorado')->assertDontSee('Descripción interna')->assertDontSee('Archivo privado de revisión');
        $media = $profile->media()->orderBy('sort_order')->get();
        $this->get(route('organizer.media', ['media' => $media[0]->id]))->assertOk();
        $this->get(route('organizer.media', ['media' => $media[1]->id]))->assertNotFound();
        $profile->update(['status' => 'hidden']);
        $this->get($url)->assertNotFound();
        $this->get(route('organizer.media', ['media' => $media[0]->id]))->assertNotFound();
    }

    public function test_upload_retries_are_idempotent_and_stale_section_saves_do_not_overwrite_new_content(): void
    {
        $uuid = (string) Str::uuid();
        $file = UploadedFile::fake()->image('misma.png', 40, 40);
        $one = $this->post($this->base.'/media', ['file' => $file, 'upload_id' => $uuid], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $two = $this->post($this->base.'/media', ['file' => $file, 'upload_id' => $uuid], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->assertSame($one, $two);
        $this->assertDatabaseCount('admin_media', 1);
        $old = $this->getJson($this->base.'/'.$this->product->id)->json('data.versions.commercial');
        $this->save('commercial', ['summary' => 'Versión vigente', 'status' => 'draft'])->assertOk();
        $this->putJson($this->base.'/'.$this->product->id.'/commercial', ['request_id' => (string) Str::uuid(), 'expected_version' => $old, 'data' => ['summary' => 'Obsoleta', 'status' => 'draft']])->assertUnprocessable();
        $this->assertDatabaseHas('website_commercial_profiles', ['summary' => 'Versión vigente']);
    }

    public function test_foreign_associations_and_presentations_cannot_be_attached_to_another_product(): void
    {
        $one = $this->photo();
        $rows = $this->save('multimedia', ['items' => [$one], 'presentations' => []])->assertOk()->json('data.sections.multimedia.items');
        $original = $this->product;
        $this->product = $original->replicate();
        $this->product->sku = 'OTHER';
        $this->product->save();
        $this->save('multimedia', ['items' => $rows, 'presentations' => []])->assertNotFound();
        $one['presentation_id'] = 999999;
        $this->save('multimedia', ['items' => [$one], 'presentations' => []])->assertUnprocessable();
        $this->assertDatabaseCount('website_commercial_media', 1);
    }

    public function test_api_adds_content_only_to_detail_and_keeps_existing_fields_and_compact_lists(): void
    {
        $one = $this->photo();
        $this->save('multimedia', ['items' => [$one], 'presentations' => []])->assertOk();
        $this->save('commercial', ['summary' => 'Ficha API', 'status' => 'draft'])->assertOk();
        $this->getJson('/api/products/'.$this->product->id)->assertOk()->assertJsonPath('name', 'Producto físico')->assertJsonPath('content.commercial.summary', 'Ficha API')->assertJsonCount(1, 'content.media')->assertJsonPath('content.media.0.image', url('/api/products/authoring/content-media/'.DB::table('website_commercial_media')->value('id')));
        $list = $this->getJson('/api/products')->assertOk()->json('data.0');
        $this->assertArrayHasKey('image_url', $list);
        $this->assertArrayHasKey('thumbnail_url', $list);
        $this->assertArrayNotHasKey('content', $list);
        $this->assertArrayNotHasKey('media', $list);
        $role = Role::create(['name' => 'sin-contenido', 'permissions_configured' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550033']);
        $this->actingAs($user, 'api')->getJson('/api/products/authoring/content-media/'.DB::table('website_commercial_media')->value('id'))->assertForbidden();
        $this->getJson($this->base.'/library')->assertForbidden();
    }

    public function test_package_reuses_product_file_and_legacy_form_preserves_new_product_videos(): void
    {
        $one = $this->photo();
        $video = ['video_url' => 'https://vimeo.com/12345678', 'title' => '', 'alt' => '', 'is_cover' => false, 'is_public' => false, 'rights_confirmed' => false];
        $this->save('multimedia', ['items' => [$one, $video], 'presentations' => []])->assertOk();
        $package = \App\Models\Package::create(['name' => 'Paquete interno', 'price' => '45.00']);
        $payload = ['revision' => 0, 'name' => 'Experiencia', 'summary' => 'Descripción', 'status' => 'draft', 'show_price' => false, 'featured' => false, 'sort_order' => 0];
        $service = app(\App\Services\Website\Organizer\CommercialContent::class);
        $packageProfile = $service->saveProfile($this->actor, 'package', $package->id, $payload + ['media_asset_ids' => [\App\Models\WebsiteMediaAsset::firstOrFail()->id]]);
        $this->assertSame($one['admin_media_id'], $packageProfile->media()->firstOrFail()->admin_media_id);
        $profile = \App\Models\WebsiteCommercialProfile::where('product_id', $this->product->id)->firstOrFail();
        $service->saveProfile($this->actor, 'product', $this->product->id, array_replace($payload, ['revision' => $profile->revision, 'video_url' => null]));
        $this->assertSame(1, $profile->media()->whereNotNull('video_url')->count());
        $this->assertDatabaseCount('admin_media', 1);
    }

    public function test_organizer_product_references_are_authorized_visual_preferences_without_operational_quantities(): void
    {
        $this->authorizeCatalog();
        $one = $this->photo();
        $one['is_public'] = true;
        $one['rights_confirmed'] = true;
        $this->save('multimedia', ['items' => [$one], 'presentations' => []])->assertOk();
        $this->save('commercial', ['summary' => 'Referencia estética', 'status' => 'published', 'rights_confirmed' => true])->assertOk();
        $profile = \App\Models\WebsiteCommercialProfile::firstOrFail();
        $type = new \App\Models\EventType;
        $type->forceFill(['name' => 'Boda', 'description' => 'Boda'])->save();
        $input = ['event_type_id' => $type->id, 'experience' => 'custom', 'preferred_contact' => 'whatsapp', 'product_reference_ids' => [$profile->id]];
        $v = app(\App\Services\Website\Organizer\OrganizerInput::class)->validate($input);
        $snapshot = app(\App\Services\Website\Organizer\OrganizerPresentation::class)->snapshot($v);
        $this->assertSame('product', $snapshot['references'][0]['kind']);
        $this->assertArrayNotHasKey('quantity', $snapshot['references'][0]);
        $this->assertArrayNotHasKey('product_id', $snapshot['references'][0]);
        $options = app(\App\Services\Website\Organizer\OrganizerPresentation::class)->options(['kind' => 'products']);
        $this->assertCount(1, $options['items']);
        $this->assertArrayNotHasKey('price', $options['items'][0]);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('productables', 0);
        $profile->update(['status' => 'hidden']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Services\Website\Organizer\OrganizerInput::class)->validate($input);
    }

    public function test_legacy_primary_photo_remains_readable_without_creating_a_commercial_profile(): void
    {
        $photo = $this->photo();
        $this->product->forceFill(['image_url' => url('/admin/media/'.$photo['admin_media_id'])])->save();
        $content = app(ProductContentService::class)->detail($this->actor, $this->product->id);
        $this->assertCount(1, $content['media']);
        $this->assertDatabaseCount('website_commercial_profiles', 0);
        $this->get('/api/products/authoring/primary-image/'.$this->product->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($this->actor, 'web')->get('/settings/products/'.$this->product->id)->assertOk()->assertSee('Ficha comercial y multimedia')->assertSee('Información administrativa y operativa');
        $this->assertDatabaseCount('admin_media', 1);
    }

    public function test_inactive_presentations_do_not_publish_images_and_preview_escapes_commercial_text(): void
    {
        $id = DB::table('product_presentations')->insertGetId(['product_id' => $this->product->id, 'inventory_product_id' => $this->product->id, 'name' => 'Presentación retirada', 'sku' => 'RETIRED', 'barcode' => '', 'multiplier_to_base' => 1, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        $photo = $this->photo();
        $photo['is_public'] = true;
        $photo['rights_confirmed'] = true;
        $specific = $this->photo();
        $specific['is_public'] = true;
        $specific['rights_confirmed'] = true;
        $specific['presentation_id'] = $id;
        $this->save('multimedia', ['items' => [$photo, $specific], 'presentations' => []])->assertOk();
        $unsafe = '<script>alert("unsafe-content-marker")</script>';
        $this->save('commercial', ['summary' => 'Información comercial', 'description' => $unsafe, 'status' => 'draft'])->assertOk();
        $profile = \App\Models\WebsiteCommercialProfile::firstOrFail();
        $this->actingAs($this->actor, 'web')->get(route('organizer.admin.profile.preview', ['profile' => $profile->id]))->assertOk()->assertSee($unsafe)->assertDontSee($unsafe, false)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->save('commercial', ['summary' => 'Información comercial', 'status' => 'published', 'rights_confirmed' => true])->assertOk();
        $this->authorizeCatalog();
        $retired = $profile->media()->whereNotNull('presentation_id')->firstOrFail();
        $this->get(route('organizer.media', ['media' => $retired->id]))->assertNotFound();
        $url = route('organizer.product', ['profile' => $profile->id, 'slug' => $profile->slug]);
        $this->get($url)->assertOk()->assertDontSee('Presentación retirada');
        $this->get($url.'?presentation_id='.$id)->assertNotFound();
    }

    public function test_visual_reference_listing_does_not_add_queries_per_product(): void
    {
        $this->authorizeCatalog();
        $photo = $this->photo();
        $photo['is_public'] = true;
        $photo['rights_confirmed'] = true;
        $this->save('multimedia', ['items' => [$photo], 'presentations' => []])->assertOk();
        $this->save('commercial', ['summary' => 'Referencia', 'status' => 'published', 'rights_confirmed' => true])->assertOk();
        $service = app(\App\Services\Website\Organizer\OrganizerPresentation::class);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service->options(['kind' => 'products']);
        $one = count(DB::getQueryLog());
        DB::disableQueryLog();
        $profile = \App\Models\WebsiteCommercialProfile::firstOrFail();
        for ($i = 0; $i < 4; $i++) {
            $product = $this->product->replicate();
            $product->sku = 'QUERY-'.$i;
            $product->save();
            app(\App\Services\PublicCatalog\PublicCatalogService::class)->approveProduct($this->actor, $product->id, ['active' => true, 'publication_state' => 'published', 'image_approved' => false, 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Autorización sintética']);
            $copy = $profile->replicate();
            $copy->product_id = $product->id;
            $copy->save();
            $media = $profile->media()->firstOrFail()->replicate();
            $media->profile_id = $copy->id;
            $media->save();
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $options = $service->options(['kind' => 'products']);
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(5, $options['items']);
        $this->assertLessThanOrEqual($one + 1, $many);
        $this->assertLessThanOrEqual(15, $many);
    }

    public function test_saving_media_preserves_an_independently_captured_commercial_section_version(): void
    {
        $current = $this->getJson($this->base.'/'.$this->product->id)->assertOk()->json('data');
        $photo = $this->photo();
        $this->save('multimedia', ['items' => [$photo], 'presentations' => []])->assertOk();
        $this->putJson($this->base.'/'.$this->product->id.'/commercial', ['request_id' => (string) Str::uuid(), 'expected_version' => $current['versions']['commercial'], 'data' => ['summary' => 'Texto capturado antes de subir fotografías', 'status' => 'draft']])->assertOk();
        $this->assertDatabaseHas('website_commercial_profiles', ['summary' => 'Texto capturado antes de subir fotografías']);
        $this->assertDatabaseCount('website_commercial_media', 1);
    }

    public function test_physical_reference_api_inherits_primary_and_uses_its_own_presentation_content_when_available(): void
    {
        $child = $this->product->replicate();
        $child->sku = 'PHYSICAL';
        $child->catalog_parent_id = $this->product->id;
        $child->save();
        $id = DB::table('product_presentations')->insertGetId(['product_id' => $this->product->id, 'inventory_product_id' => $child->id, 'name' => 'Caja física', 'sku' => 'PHYSICAL', 'barcode' => '', 'multiplier_to_base' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $general = $this->photo();
        $this->save('multimedia', ['items' => [$general], 'presentations' => []])->assertOk();
        $list = $this->getJson('/api/products')->assertOk()->json('data');
        $reference = collect($list)->firstWhere('id', $child->id);
        $this->assertSame(url('/api/products/authoring/primary-image/'.$child->id), $reference['thumbnail_url']);
        $this->get($reference['thumbnail_url'])->assertOk();
        $specific = $this->photo();
        $specific['presentation_id'] = $id;
        $this->save('multimedia', ['items' => [$general, $specific], 'presentations' => [['id' => $id, 'summary' => 'Resumen de caja', 'description' => '']]])->assertOk();
        $content = $this->getJson('/api/products/'.$child->id)->assertOk()->json('content');
        $this->assertFalse($content['inherited_media']);
        $this->assertSame('Resumen de caja', $content['commercial']['summary']);
        $this->assertSame($specific['admin_media_id'], $content['media'][0]['admin_media_id']);
        $this->assertStringContainsString($specific['admin_media_id'], $child->fresh()->image_url);
        $this->assertStringContainsString($general['admin_media_id'], $this->product->fresh()->image_url);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_landing_catalog_has_product_and_inline_video_actions_only_for_public_general_videos(): void
    {
        DB::table('client_types')->insert(['name' => 'Público', 'description' => 'Prueba']);
        DB::table('product_presentations')->insert(['product_id' => $this->product->id, 'inventory_product_id' => $this->product->id, 'name' => 'Pieza', 'sku' => 'MEDIA-PUBLIC', 'barcode' => '', 'multiplier_to_base' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $photo = $this->photo();
        $photo['is_public'] = true;
        $photo['rights_confirmed'] = true;
        $video = ['video_url' => 'https://vimeo.com/12345678', 'title' => 'Demostración del producto', 'alt' => '', 'is_cover' => false, 'is_public' => true, 'rights_confirmed' => true];
        $private = array_replace($video, ['video_url' => 'https://youtu.be/abcdefghijk', 'title' => 'Video interno', 'is_public' => false]);
        $this->save('multimedia', ['items' => [$photo, $private, $video], 'presentations' => []])->assertOk();
        $this->save('commercial', ['summary' => 'Resumen publicado', 'status' => 'published', 'rights_confirmed' => true])->assertOk();
        $this->authorizeCatalog();
        $this->get('/catalogo')->assertOk()->assertSee('Ver producto')->assertSee('Ver video')->assertSee('data-product-video="https://player.vimeo.com/video/12345678"', false)->assertDontSee('Video interno')->assertDontSee('<iframe', false);
        $card = $this->getJson('/catalogo/datos')->assertOk()->json('data.products.data.0');
        $this->assertSame('vimeo', $card['public_video']['provider']);
        $this->assertSame('Demostración del producto', $card['public_video']['title']);
        $this->assertArrayNotHasKey('media', $card);
        $profile = \App\Models\WebsiteCommercialProfile::firstOrFail();
        $profile->media()->where('provider', 'vimeo')->update(['is_public' => false]);
        $this->get('/catalogo')->assertOk()->assertSee('Ver producto')->assertDontSee('data-product-video=', false);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.public_video', null);
        $profile->update(['status' => 'hidden']);
        $this->get('/catalogo')->assertOk()->assertDontSee('shop-product__detail"', false)->assertDontSee('data-product-video=', false);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_public_catalog_does_not_offer_a_revoked_video_provider_or_a_presentation_only_video_as_general(): void
    {
        DB::table('client_types')->insert(['name' => 'Público', 'description' => 'Prueba']);
        $presentation = DB::table('product_presentations')->insertGetId(['product_id' => $this->product->id, 'inventory_product_id' => $this->product->id, 'name' => 'Caja', 'sku' => 'MEDIA-ONLY-BOX', 'barcode' => '', 'multiplier_to_base' => 1, 'is_active' => true]);
        $photo = $this->photo();
        $photo['is_public'] = true;
        $photo['rights_confirmed'] = true;
        $video = ['video_url' => 'https://vimeo.com/12345678', 'title' => 'Video solo de caja', 'presentation_id' => $presentation, 'alt' => '', 'is_cover' => false, 'is_public' => true, 'rights_confirmed' => true];
        $this->save('multimedia', ['items' => [$photo, $video], 'presentations' => []])->assertOk();
        $this->save('commercial', ['summary' => 'Resumen', 'status' => 'published', 'rights_confirmed' => true])->assertOk();
        $this->authorizeCatalog();
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.public_video', null);
        \App\Models\WebsiteCommercialMedia::whereNotNull('video_url')->update(['presentation_id' => null, 'video_url' => 'javascript:alert(1)']);
        $this->get('/catalogo')->assertOk()->assertDontSee('data-product-video=', false)->assertDontSee('javascript:', false);
    }
}
