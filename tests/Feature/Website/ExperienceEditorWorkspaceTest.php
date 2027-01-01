<?php

namespace Tests\Feature\Website;

use App\Models\Event;
use App\Models\EventType;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Packages\PackageEditions;
use App\Services\Website\Organizer\ExperienceManager;
use App\Services\Website\Organizer\PackageShowcase;
use App\Services\Website\WebsiteMediaLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExperienceEditorWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Package $package;

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $role = Role::create(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120009120']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor);
        $this->package = Package::forceCreate(['name' => 'Paquete QA', 'price' => '1000.00', 'status' => 'active']);
        $this->type = EventType::forceCreate(['name' => 'Celebración QA', 'description' => 'Contenido sintético']);
    }

    private function body(array $replace = []): array
    {
        return array_replace(['revision' => 0, 'mode' => 'publish', 'name' => 'Experiencia QA', 'slug' => 'experiencia-qa', 'summary' => 'Resumen autorizado', 'description' => 'Descripción pública', 'price' => '1000.00', 'price_mode' => 'fixed', 'featured' => false, 'sort_order' => 0, 'feature_lines' => "Primera\nSegunda", 'included_lines' => 'Servicio', 'event_type_ids' => [$this->type->id], 'rights_confirmed' => true], $replace);
    }

    private function url(string $name = 'save'): string
    {
        return route('organizer.experiences.'.$name, ['package' => $this->package->id]);
    }

    private function profile(): WebsiteCommercialProfile
    {
        return WebsiteCommercialProfile::where('package_id', $this->package->id)->firstOrFail();
    }

    private function asset(string $name = 'Foto QA')
    {
        return app(WebsiteMediaLibrary::class)->save($this->actor, ['revision' => 0, 'title' => $name, 'alt' => $name, 'rights_confirmed' => true, 'rights_evidence' => 'Creación sintética para pruebas'], UploadedFile::fake()->image(Str::random(8).'.png', 100, 80));
    }

    private function editor(array $permissions): User
    {
        $role = Role::create(['name' => 'editor-'.Str::random(8), 'permissions_configured' => true]);
        foreach ($permissions as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }

        return User::factory()->create(['role_id' => $role->id, 'phone' => '3120009121']);
    }

    public function test_publication_authorization_is_translated_and_still_required_on_both_editor_boundaries(): void
    {
        $response = $this->postJson($this->url(), $this->body(['rights_confirmed' => false]))->assertUnprocessable()->assertJsonValidationErrors('rights_confirmed');
        $this->assertStringContainsString('derechos de imagen', $response->json('errors.rights_confirmed.0'));
        $this->assertStringNotContainsString('validation.', $response->getContent());
        $this->assertDatabaseCount('website_commercial_profiles', 0);
        $this->postJson(route('organizer.admin.profile.save', ['kind' => 'package', 'subject' => $this->package->id]), ['revision' => 0, 'name' => 'Nombre', 'summary' => 'Resumen', 'status' => 'published', 'show_price' => false, 'featured' => false, 'sort_order' => 0])->assertUnprocessable()->assertJsonValidationErrors('rights_confirmed')->assertDontSee('validation.accepted_if');
        $this->postJson($this->url(), $this->body(['mode' => 'draft', 'rights_confirmed' => null]))->assertOk()->assertJsonPath('draft', true);
    }

    public function test_live_preview_is_read_only_uses_pending_fields_and_masks_prices_even_in_frozen_options(): void
    {
        $this->postJson($this->url(), $this->body())->assertOk();
        $profile = $this->profile();
        $profile->update(['package_projection' => ['package_kind' => 'configurable', 'package_version_id' => null, 'options' => [['key' => 'opcion', 'name' => 'Opción', 'price_delta_cents' => 12345, 'kind' => 'extra', 'group' => null, 'description' => 'Detalle', 'required' => false]]]]);
        $response = $this->postJson($this->url('preview.live'), $this->body(['revision' => 1, 'mode' => 'draft', 'name' => 'Solo en vista previa', 'price_mode' => 'hidden', 'price' => '76543.21', 'feature_lines' => "Segunda\nPrimera", 'event_type_ids' => []]))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $projected = app(\App\Services\Website\Organizer\ExperienceEditorState::class)->preview($profile, $this->body(['mode' => 'draft', 'price_mode' => 'hidden', 'price' => '76543.21']));
        $this->assertNull($projected['options'][0]['price_delta_cents']);
        $this->assertSame(12345, $profile->fresh()->package_projection['options'][0]['price_delta_cents']);
        $html = $response->json('html');
        $this->assertStringContainsString('Solo en vista previa', $html);
        $this->assertStringContainsString('Consulta los detalles con nuestro equipo', $html);
        $this->assertStringNotContainsString('76543', $html);
        $this->assertStringNotContainsString('$123.45', $html);
        $this->assertSame('Experiencia QA', $profile->fresh()->name);
        $this->assertNull($profile->fresh()->experience_draft);
        $this->assertSame(1, $profile->fresh()->revision);
        $this->postJson($this->url(), $this->body(['revision' => 1, 'mode' => 'draft', 'price_mode' => 'hidden', 'price' => '76543.21', 'event_type_ids' => []]))->assertOk();
        $this->get($this->url('edit').'?editor_tab=media')->assertOk()->assertViewHas('editorState', fn ($s) => $s['values']['event_type_ids'] === [] && $s['values']['price'] === '76543.21');
        $this->postJson($this->url(), $this->body(['revision' => 2, 'price_mode' => 'hidden', 'price' => '76543.21']))->assertOk();
        $p = $this->profile()->fresh();
        $this->assertSame(7654321, $p->price_cents);
        $this->assertNull(app(PackageShowcase::class)->project($p)['price_cents']);
        $this->get('/paquetes')->assertDontSee('76543');
    }

    public function test_cover_primary_video_order_and_visibility_publish_from_draft_without_duplicating_shared_files(): void
    {
        $a = $this->asset('Foto A');
        $b = $this->asset('Foto B');
        $this->postJson($this->url(), $this->body())->assertOk();
        $p = $this->profile();
        $import = $p->media()->create(['title' => 'Enlace importado conservado', 'video_url' => 'https://photos.app.goo.gl/abcdefghijklm', 'provider' => 'external', 'alt' => 'Referencia importada', 'sort_order' => 80, 'is_public' => true]);
        $input = $this->body(['revision' => 1, 'mode' => 'draft', 'media_asset_ids' => [$a->id, $b->id], 'additional_videos' => "https://youtu.be/abcdefghijk\nhttps://vimeo.com/12345678", 'media_order' => ['image:'.$a->id, 'media:'.$import->id, 'image:'.$b->id, 'link:0', 'link:1'], 'cover_key' => 'image:'.$b->id, 'primary_video' => 'link:1', 'pending_media' => [['key' => 'image:'.$a->id, 'alt' => 'Foto privada al publicar', 'description' => '', 'is_public' => false], ['key' => 'image:'.$b->id, 'alt' => 'Portada elegida', 'description' => 'Detalle público', 'is_public' => true]]]);
        $this->postJson($this->url(), $input)->assertOk();
        $this->assertSame(1, $p->media()->count());
        $this->assertDatabaseCount('admin_media', 0);
        $this->get($this->url('preview').'?embedded=1')->assertOk()->assertSee('Portada elegida')->assertDontSee('Foto privada al publicar');
        $input['mode'] = 'publish';
        $input['revision'] = 2;
        $this->postJson($this->url(), $input)->assertOk()->assertJsonPath('draft', false);
        $p = $p->fresh();
        $this->assertSame(5, $p->media()->count());
        $this->assertSame(1, $p->media()->where('is_cover', true)->count());
        $dto = app(PackageShowcase::class)->project($p);
        $this->assertSame('Portada elegida', $dto['cover']['alt']);
        $this->assertSame('vimeo', $dto['video']['video']['provider']);
        $this->assertStringNotContainsString('Foto privada al publicar', json_encode($dto));
        $this->assertDatabaseHas('website_commercial_media', ['id' => $import->id, 'title' => 'Enlace importado conservado']);
        $this->assertDatabaseCount('admin_media', 2);
        $this->assertTrue(Storage::disk('local')->exists($a->path));
        $this->get($this->url('edit'))->assertViewHas('editorState', fn ($state) => collect($state['resources'])->contains('asset_id', $b->id));
        $image = $p->media()->where('is_cover', true)->first();
        $other = Package::forceCreate(['name' => 'Otro paquete', 'price' => '1000.00', 'status' => 'active']);
        app(ExperienceManager::class)->save($this->actor, $other->id, $this->body(['media_asset_ids' => [$b->id]]));
        $this->postJson($this->url(), $this->body(['revision' => 3, 'media' => [['id' => $image->id, 'alt' => $image->alt, 'description' => $image->description, 'is_cover' => true, 'is_public' => true, 'sort_order' => $image->sort_order, 'remove' => true]]]))->assertOk();
        $this->assertTrue(Storage::disk('local')->exists($b->path));
        $this->assertDatabaseHas('website_commercial_media', ['profile_id' => WebsiteCommercialProfile::where('package_id', $other->id)->value('id'), 'admin_media_id' => $image->admin_media_id]);
    }

    public function test_private_preview_requires_authentication_and_editor_permission(): void
    {
        $this->postJson($this->url(), $this->body())->assertOk();
        auth()->logout();
        $this->postJson($this->url('preview.live'), $this->body(['mode' => 'draft']))->assertUnauthorized();
        $this->actingAs($this->editor([]));
        $this->postJson($this->url('preview.live'), $this->body(['mode' => 'draft']))->assertForbidden();
        $this->assertNull($this->profile()->experience_draft);
    }

    public function test_existing_file_video_preview_requires_available_file_and_current_rights(): void
    {
        $asset = $this->asset('Archivo de video sintético');
        $asset->update(['mime' => 'video/mp4']);
        $this->postJson($this->url(), $this->body(['video_asset_ids' => [$asset->id]]))->assertOk();
        $state = app(\App\Services\Website\Organizer\ExperienceEditorState::class);
        $p = $this->profile();
        $this->assertSame('file', $state->read($p)['resources'][0]['video']['provider']);
        $this->get($this->url('edit'))->assertOk();
        $asset->update(['rights_confirmed_at' => null]);
        $this->assertNull($state->read($p->fresh())['resources'][0]['video']);
        $asset->update(['rights_confirmed_at' => now()]);
        Storage::disk('local')->delete($asset->path);
        $this->assertNull($state->read($p->fresh())['resources'][0]['video']);
    }

    public function test_foreign_resources_revoked_rights_and_incorrect_asset_formats_are_rejected_atomically(): void
    {
        $a = $this->asset();
        $this->postJson($this->url(), $this->body())->assertOk();
        $p = $this->profile();
        $this->postJson($this->url(), $this->body(['revision' => 1, 'mode' => 'draft', 'cover_key' => 'media:999999']))->assertUnprocessable()->assertJsonValidationErrors('cover_key');
        $this->postJson($this->url(), $this->body(['revision' => 1, 'mode' => 'draft', 'media' => [['id' => 999999, 'alt' => 'Ajeno', 'is_cover' => false, 'sort_order' => 0]]]))->assertUnprocessable()->assertJsonValidationErrors('media');
        $a->update(['rights_confirmed_at' => null]);
        $this->postJson($this->url(), $this->body(['revision' => 1, 'mode' => 'draft', 'media_asset_ids' => [$a->id]]))->assertUnprocessable()->assertJsonValidationErrors('media_asset_ids');
        $this->postJson($this->url(), $this->body(['revision' => 1, 'mode' => 'draft', 'video_asset_ids' => [$a->id]]))->assertUnprocessable()->assertJsonValidationErrors('video_asset_ids');
        $this->assertSame(1, $p->fresh()->revision);
        $this->assertDatabaseCount('website_commercial_media', 0);
        $this->assertTrue(Storage::disk('local')->exists($a->path));
    }

    public function test_editor_without_publication_or_media_permissions_can_edit_text_but_not_publish_or_stage_assets(): void
    {
        $asset = $this->asset();
        $this->postJson($this->url(), $this->body(['media_asset_ids' => [$asset->id]]))->assertOk();
        $p = $this->profile();
        $p->media()->update(['sort_order' => 100]);
        $reader = $this->editor(['website.packages.manage']);
        $this->actingAs($reader);
        $this->get($this->url('edit'))->assertOk()->assertDontSee('data-editor-upload', false)->assertDontSee('value="publish"', false)->assertSee('Guardar cambios');
        $this->postJson($this->url(), $this->body(['revision' => 1, 'mode' => 'draft', 'name' => 'Edición sin publicar']))->assertOk();
        $this->assertSame(100, $p->media()->first()->sort_order);
        $this->assertSame('Experiencia QA', $p->fresh()->name);
        $this->postJson($this->url(), $this->body(['revision' => 2]))->assertForbidden();
        $this->postJson($this->url('preview.live'), $this->body(['revision' => 2, 'mode' => 'draft', 'media_asset_ids' => [$asset->id]]))->assertForbidden();
        $this->postJson($this->url(), $this->body(['revision' => 2, 'mode' => 'draft', 'media_asset_ids' => [$asset->id]]))->assertForbidden();
        $this->assertSame(2, $p->fresh()->revision);
    }

    public function test_noop_publication_keeps_version_and_changed_publication_preserves_existing_contract(): void
    {
        $editions = app(PackageEditions::class);
        $created = $editions->save($this->actor, null, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => ['kind' => 'custom', 'commercial' => ['name' => 'Experiencia QA', 'summary' => 'Resumen autorizado', 'description' => 'Descripción pública', 'price' => '1000.00', 'price_mode' => 'fixed', 'public_visible' => false, 'sort_order' => 0], 'requirements' => [], 'options' => [], 'internal_notes' => 'INFORMACIÓN OPERATIVA PRIVADA']]);
        $id = $created['package']['id'];
        $editions->publish($this->actor, $id, ['request_id' => (string) Str::uuid(), 'expected_revision' => 1], false);
        $this->package = Package::findOrFail($id);
        $asset = $this->asset();
        $this->postJson($this->url(), $this->body(['media_asset_ids' => [$asset->id]]))->assertOk();
        $p = $this->profile();
        $version = $this->package->fresh()->currentVersion;
        $snapshot = $version->content;
        $event = Event::forceCreate(['date' => '2027-01-01', 'event_date' => '2027-02-01', 'client_name' => 'Cliente sintético', 'phone' => '3120009122', 'event_address' => 'Recinto sintético']);
        DB::table('event_package')->insert(['event_id' => $event->id, 'package_id' => $id, 'quantity' => 1, 'price' => '1000.00', 'package_version_id' => $version->id, 'contract_snapshot' => json_encode(['name' => 'Acuerdo conservado', 'price_cents' => 100000])]);
        $contract = DB::table('event_package')->where('event_id', $event->id)->first();
        $media = $p->media()->first();
        $same = $this->body(['revision' => 1, 'media' => [['id' => $media->id, 'alt' => $media->alt, 'description' => $media->description, 'is_cover' => true, 'is_public' => true, 'sort_order' => $media->sort_order]], 'media_order' => ['media:'.$media->id], 'cover_key' => 'media:'.$media->id]);
        $count = PackageVersion::where('package_id', $id)->count();
        $this->postJson($this->url(), $same)->assertOk();
        $this->assertSame($count, PackageVersion::where('package_id', $id)->count());
        $this->postJson($this->url(), array_replace($same, ['revision' => 2, 'description' => 'Descripción comercial actualizada']))->assertOk();
        $this->assertSame($count + 1, PackageVersion::where('package_id', $id)->count());
        $this->assertSame($snapshot, $version->fresh()->content);
        $this->assertEquals($contract, DB::table('event_package')->where('event_id', $event->id)->first());
        $this->postJson($this->url(), array_replace($same, ['revision' => 2]))->assertConflict();
        $this->assertSame($count + 1, PackageVersion::where('package_id', $id)->count());
        $this->get('/paquetes')->assertDontSee('INFORMACIÓN OPERATIVA PRIVADA');
    }

    public function test_old_package_editor_path_uses_the_same_workspace_and_withdrawal_keeps_pending_draft(): void
    {
        $this->postJson($this->url(), $this->body())->assertOk();
        $p = $this->profile();
        $this->get(route('organizer.admin.profile', ['kind' => 'package', 'subject' => $this->package->id]))->assertOk()->assertSee('role="tablist"', false)->assertSee('Información comercial')->assertSee('data-editor-resource-dialog', false);
        $this->postJson($this->url(), $this->body(['revision' => 1, 'mode' => 'draft', 'summary' => 'Resumen pendiente']))->assertOk();
        $this->post(route('organizer.experiences.state', ['profile' => $p->id]), ['revision' => 2, 'status' => 'hidden'])->assertRedirect();
        $this->assertSame('Resumen pendiente', $p->fresh()->experience_draft['summary']);
        $this->get('/paquetes')->assertDontSee('Experiencia QA');
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
