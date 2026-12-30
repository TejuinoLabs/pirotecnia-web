<?php

namespace Tests\Feature\Website;

use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteContent;
use App\Models\WebsiteMediaAsset;
use App\Services\Website\PublicWebsiteService;
use App\Services\Website\WebsiteContentService;
use App\Services\Website\WebsiteMediaLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsiteManagerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550000']);
        Storage::fake('local');
        $this->actingAs($this->admin);
    }

    private function body(array $extra = []): array
    {
        return array_replace(['request_id' => (string) Str::uuid(), 'section' => 'faqs', 'revision' => 0, 'title' => 'Pregunta de prueba', 'body' => 'Respuesta segura', 'payload' => [], 'action' => 'draft'], $extra);
    }

    private function content(string $section = 'faqs'): WebsiteContent
    {
        return app(WebsiteContentService::class)->save($this->admin, ['section' => $section, 'revision' => 0, 'action' => 'draft', 'title' => 'Contenido de prueba', 'body' => 'Descripción autorizada', 'payload' => []]);
    }

    private function asset(): WebsiteMediaAsset
    {
        return app(WebsiteMediaLibrary::class)->save($this->admin, ['upload_id' => (string) Str::uuid(), 'revision' => 0, 'title' => 'Fotografía autorizada', 'alt' => 'Recurso de prueba', 'rights_evidence' => 'Autorización sintética para pruebas', 'rights_confirmed' => true], UploadedFile::fake()->image('imagen.jpg', 80, 60));
    }

    private function operation(WebsiteContent $c, string $action, array $extra = []): WebsiteContent
    {
        return app(WebsiteContentService::class)->save($this->admin, array_replace($c->fresh()->only(['id', 'revision', 'section', 'title', 'body', 'payload', 'publication_evidence']), ['action' => $action, 'rights_confirmed' => true], $extra));
    }

    public function test_overview_has_real_counts_activity_navigation_and_no_empty_editor(): void
    {
        $this->content();
        $r = $this->get('/settings/website')->assertOk()->assertSee('Mi sitio web')->assertSee('Actividad reciente')->assertSee('Contenido de prueba')->assertSee('Contenido web')->assertSee('Legalidad y confianza')->assertDontSee('id="website-editor"', false);
        $this->assertDatabaseCount('website_contents', 1);
        $this->assertDatabaseCount('website_revisions', 1);
        foreach (['hero', 'gallery', 'services', 'hours'] as $section) {
            $r->assertSee(route('settings.website.index', ['section' => $section]), false);
        }
    }

    public function test_collections_open_editor_only_after_explicit_create_or_edit(): void
    {
        $this->get('/settings/website?section=gallery')->assertOk()->assertSee('Agregar fotografías o videos')->assertDontSee('id="website-editor"', false);
        $this->get('/settings/website?section=gallery&new=1')->assertOk()->assertSee('id="website-editor"', false)->assertSee('Elegir de la biblioteca');
        $c = $this->content();
        $this->get('/settings/website?section=faqs')->assertOk()->assertSee('data-wm-inline', false)->assertSee('Editar pregunta y respuesta aquí');
        $this->get('/settings/website?section=faqs&edit='.$c->id)->assertOk()->assertSee('id="website-editor"', false);
    }

    public function test_all_specialized_editors_render_and_do_not_show_irrelevant_generic_fields(): void
    {
        foreach (array_keys(PublicWebsiteService::SECTIONS) as $section) {
            $this->get('/settings/website?section='.$section.'&new=1')->assertOk()->assertDontSee('@include(', false);
        }
        $this->get('/settings/website?section=social&new=1')->assertOk()->assertSee('Plataforma')->assertDontSee('name="body"', false);
        $this->get('/settings/website?section=hero')->assertOk()->assertSee('Vista previa en vivo')->assertSee('aria-label="Tableta"', false)->assertSee('Opciones avanzadas')->assertSee('name="payload[publish_at]"', false)->assertDontSee('name="title"', false);
        $this->get('/settings/website?section=general')->assertOk()->assertSee('Agregar valor')->assertSee('Reutilizar información corporativa verificada', false);
    }

    public function test_ajax_draft_recovery_is_idempotent_and_changed_payload_conflicts(): void
    {
        $body = $this->body();
        $first = $this->postJson('/settings/website', $body)->assertOk();
        $id = $first->json('data.id');
        $this->postJson('/settings/website', $body)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.revision', 1);
        $this->postJson('/settings/website', array_replace($body, ['title' => 'Otro contenido']))->assertConflict();
        $this->assertDatabaseCount('website_contents', 1);
        $this->assertDatabaseCount('website_revisions', 1);
        $this->assertDatabaseCount('website_manager_submissions', 1);
    }

    public function test_approval_and_publication_stay_separate_and_draft_edits_preserve_public_snapshot(): void
    {
        $body = $this->body();
        $this->postJson('/settings/website', $body)->assertOk();
        $c = WebsiteContent::first();
        $body = array_replace($body, ['request_id' => (string) Str::uuid(), 'id' => $c->id, 'revision' => 1, 'action' => 'publish']);
        $this->postJson('/settings/website', $body)->assertUnprocessable()->assertJsonValidationErrors('action');
        $body['action'] = 'approve';
        $approved = $this->postJson('/settings/website', $body)->assertOk()->assertJsonPath('data.approved', true)->assertJsonPath('data.live', false);
        $body = array_replace($body, ['request_id' => (string) Str::uuid(), 'revision' => $approved->json('data.revision'), 'action' => 'publish']);
        $published = $this->postJson('/settings/website', $body)->assertOk()->assertJsonPath('data.live', true);
        $this->postJson('/settings/website', array_replace($body, ['request_id' => (string) Str::uuid(), 'revision' => $published->json('data.revision'), 'action' => 'draft', 'title' => 'Cambio local']))->assertOk()->assertJsonPath('data.approved', false);
        $this->assertSame('Pregunta de prueba', app(PublicWebsiteService::class)->published()['entries']['faqs'][0]['title']);
    }

    public function test_private_local_preview_uses_real_landing_and_does_not_save_or_publish(): void
    {
        $this->get('/settings/website/visual-preview?section=hero')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Cache-Control', 'no-store, private')->assertSee('id="hero-heading"', false)->assertSee('website-preview', false);
        $this->assertDatabaseCount('website_contents', 0);
        $this->assertDatabaseCount('website_revisions', 0);
        auth()->forgetGuards();
        $this->get('/settings/website/visual-preview?section=hero')->assertRedirect('/login');
    }

    public function test_library_upload_retry_reuses_file_and_metadata_requires_explicit_rights(): void
    {
        $file = UploadedFile::fake()->image('foto.png', 80, 60);
        $body = ['upload_id' => (string) Str::uuid(), 'revision' => 0, 'title' => 'Imagen de prueba', 'alt' => 'Descripción accesible', 'rights_evidence' => 'Autorización de prueba', 'rights_confirmed' => true, 'file' => $file];
        $first = $this->postJson('/settings/website/library', $body)->assertCreated();
        $this->postJson('/settings/website/library', $body)->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertDatabaseCount('website_media_assets', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->postJson('/settings/website/library', array_replace($body, ['upload_id' => (string) Str::uuid(), 'rights_confirmed' => false]))->assertUnprocessable()->assertJsonValidationErrors('rights_confirmed');
    }

    public function test_library_reuse_does_not_copy_file_or_bypass_new_publication_rights(): void
    {
        $asset = $this->asset();
        $files = Storage::disk('local')->allFiles();
        $body = $this->body(['section' => 'hero', 'title' => null, 'body' => null, 'payload' => ['hero_title' => 'Portada de prueba', 'hero_subtitle' => 'Texto de apoyo', 'alt' => $asset->alt], 'media_asset_id' => $asset->id, 'publication_evidence' => $asset->rights_evidence]);
        $r = $this->postJson('/settings/website', $body)->assertOk();
        $content = WebsiteContent::findOrFail($r->json('data.id'));
        $this->assertSame($asset->path, $content->media_path);
        $this->assertSame($files, Storage::disk('local')->allFiles());
        $this->get('/sitio/medios/'.$content->id)->assertNotFound();
        $this->postJson('/settings/website', array_replace($body, ['request_id' => (string) Str::uuid(), 'id' => $content->id, 'revision' => 1, 'action' => 'approve', 'media_asset_id' => null]))->assertUnprocessable()->assertJsonValidationErrors('rights_confirmed');
    }

    public function test_used_and_historical_media_cannot_be_archived_or_physically_removed(): void
    {
        $asset = $this->asset();
        $body = $this->body(['section' => 'gallery', 'media_asset_id' => $asset->id, 'payload' => ['alt' => $asset->alt], 'publication_evidence' => $asset->rights_evidence]);
        $this->postJson('/settings/website', $body)->assertOk();
        $c = WebsiteContent::first();
        $this->postJson('/settings/website/library/'.$asset->id.'/archive', ['revision' => 1])->assertConflict();
        $this->operation($c, 'draft', ['remove_media' => true]);
        $this->assertNull($c->fresh()->media_path);
        $this->postJson('/settings/website/library/'.$asset->id.'/archive', ['revision' => 1])->assertConflict();
        $this->assertTrue(Storage::disk('local')->exists($asset->path));
        $this->getJson('/settings/website/library/'.$asset->id)->assertOk()->assertJsonCount(1, 'uses');
    }

    public function test_media_library_is_private_and_filterable_and_discovery_does_not_confirm_rights(): void
    {
        $c = $this->content('gallery');
        $file = UploadedFile::fake()->image('actual.jpg', 30, 20);
        $c = app(WebsiteContentService::class)->save($this->admin, $c->only(['id', 'revision', 'section', 'title', 'body', 'payload']) + ['action' => 'draft'], $file);
        $this->post('/settings/website/library/discover')->assertRedirect();
        $a = WebsiteMediaAsset::firstOrFail();
        $this->assertNull($a->rights_confirmed_at);
        $this->assertSame($c->media_path, $a->path);
        $this->getJson('/settings/website/library?kind=image&q=Contenido')->assertOk()->assertJsonPath('data.total', 1);
        $this->get(route('settings.website.library.file', $a))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        auth()->forgetGuards();
        $this->get(route('settings.website.library.file', $a))->assertRedirect('/login');
    }

    public function test_normalized_external_video_is_published_only_after_the_original_workflow(): void
    {
        $body = $this->body(['section' => 'gallery', 'payload' => ['video_url' => 'https://youtu.be/abcdefghijk', 'alt' => 'Video de prueba'], 'publication_evidence' => 'Autorización sintética']);
        $this->postJson('/settings/website', array_replace($body, ['payload' => ['video_url' => 'https://youtube.com.evil.test/watch?v=abcdefghijk']]))->assertUnprocessable();
        $this->postJson('/settings/website', $body)->assertOk();
        $c = WebsiteContent::firstOrFail();
        $this->assertSame([], app(PublicWebsiteService::class)->published()['entries']['gallery']);
        $this->operation($this->operation($c, 'approve'), 'publish');
        $this->get('/')->assertOk()->assertSee('https://www.youtube-nocookie.com/embed/abcdefghijk')->assertSee('data-website-video-play', false)->assertDontSee('<iframe', false);
    }

    public function test_reorder_is_versioned_draft_only_and_rolls_back_on_stale_revision(): void
    {
        $a = $this->operation($this->operation($this->content(), 'approve'), 'publish');
        $b = $this->content();
        $this->postJson('/settings/website/reorder', ['section' => 'faqs', 'items' => [['id' => $b->id, 'revision' => $b->revision], ['id' => $a->id, 'revision' => $a->revision]]])->assertOk();
        $this->assertSame('draft', $a->fresh()->status);
        $this->assertNotNull($a->fresh()->published_version_id);
        $this->assertSame(10, (int) $a->fresh()->payload['sort_order']);
        $versions = DB::table('website_revisions')->count();
        $this->postJson('/settings/website/reorder', ['section' => 'faqs', 'items' => [['id' => $a->id, 'revision' => $a->fresh()->revision], ['id' => $b->id, 'revision' => 1]]])->assertConflict();
        $this->assertDatabaseCount('website_revisions', $versions);
    }

    public function test_closed_day_schedule_requires_no_fictitious_opening_times_and_preserves_special_rules(): void
    {
        $c = app(WebsiteContentService::class)->save($this->admin, ['section' => 'hours', 'revision' => 0, 'action' => 'draft', 'title' => 'Domingo cerrado', 'payload' => ['days' => '7', 'closed' => '1']]);
        $this->operation($this->operation($c, 'approve'), 'publish');
        $this->get('/')->assertOk()->assertSee('Domingo cerrado')->assertSee('Cerrado');
        $this->get('/settings/website?section=hours')->assertOk()->assertSee('Semana publicada')->assertSee('Domingo');
    }

    public function test_complete_week_uses_distinct_days_without_changing_legacy_special_priority(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 30));
        $week = [];
        for ($day = 1; $day <= 7; $day++) {
            $week[$day] = ['closed' => $day === 7, 'opens' => '09:00', 'closes' => $day === 6 ? '13:00' : '18:00'];
        }
        $legacy = app(WebsiteContentService::class)->save($this->admin, ['section' => 'hours', 'revision' => 0, 'action' => 'draft', 'title' => 'Horario anterior', 'payload' => ['days' => '1,2,3,4,5,6', 'opens' => '08:00', 'closes' => '17:00']]);
        $this->operation($this->operation($legacy, 'approve'), 'publish');
        $body = $this->body(['section' => 'hours', 'title' => 'Semana habitual', 'payload' => ['week' => json_encode($week)]]);
        $r = $this->postJson('/settings/website', $body)->assertOk();
        $c = WebsiteContent::findOrFail($r->json('data.id'));
        $this->assertCount(1, app(PublicWebsiteService::class)->published()['entries']['hours']);
        $this->operation($this->operation($c, 'approve'), 'publish');
        $rows = collect(app(PublicWebsiteService::class)->published()['entries']['hours']);
        $this->assertCount(7, $rows);
        $this->assertSame('13:00', $rows->firstWhere('days', '6')['closes']);
        $this->assertSame('1', $rows->firstWhere('days', '7')['closed']);
        $this->assertFalse($rows->contains('title', 'Horario anterior'));
        $special = app(WebsiteContentService::class)->save($this->admin, ['section' => 'hours', 'revision' => 0, 'action' => 'draft', 'title' => 'Horario temporal', 'payload' => ['days' => '3', 'opens' => '10:00', 'closes' => '12:00', 'start_date' => '2026-12-30', 'end_date' => '2026-12-30']]);
        $this->operation($this->operation($special, 'approve'), 'publish');
        $rows = collect(app(PublicWebsiteService::class)->published()['entries']['hours']);
        $this->assertSame('Horario temporal', $rows->firstWhere('days', '3')['title']);
        $this->assertCount(7, $rows);
        $this->get('/')->assertOk()->assertSee('Horario temporal')->assertSee('Cerrado');
        $this->postJson('/settings/website', array_replace($body, ['request_id' => (string) Str::uuid(), 'payload' => ['week' => '{invalid']]))->assertUnprocessable()->assertJsonValidationErrors('payload.week');
        $week[1]['closes'] = '08:00';
        $this->postJson('/settings/website', array_replace($body, ['request_id' => (string) Str::uuid(), 'payload' => ['week' => json_encode($week)]]))->assertUnprocessable()->assertJsonValidationErrors('payload.week');
    }

    public function test_commercial_profile_reuses_private_library_image_without_copying_it(): void
    {
        $asset = $this->asset();
        $files = Storage::disk('local')->allFiles();
        $package = \App\Models\Package::create(['name' => 'Paquete existente', 'price' => '1200.00']);
        $profile = app(\App\Services\Website\Organizer\CommercialContent::class)->saveProfile($this->admin, 'package', $package->id, ['revision' => 0, 'name' => 'Nombre público', 'summary' => 'Resumen autorizado', 'show_price' => false, 'featured' => false, 'sort_order' => 0, 'status' => 'draft', 'media_asset_ids' => [$asset->id]]);
        $this->assertCount(1, $profile->media);
        $this->assertSame($files, Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('admin_media', ['id' => $profile->media->first()->admin_media_id, 'path' => $asset->path]);
        $this->get(route('organizer.admin.media', ['media' => $profile->media->first()->id]))->assertOk();
        $this->get(route('organizer.media', ['media' => $profile->media->first()->id]))->assertNotFound();
        $this->postJson('/settings/website/library/'.$asset->id.'/archive', ['revision' => 1])->assertConflict();
        $this->assertSame(1200.0, $package->fresh()->price);
    }

    public function test_unauthorized_roles_cannot_view_preview_media_save_reorder_or_publish(): void
    {
        $role = Role::create(['name' => 'sin-gestor', 'active' => true, 'permissions_configured' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550011']);
        $this->actingAs($user);
        foreach (['/settings/website', '/settings/website?section=hero', '/settings/website/visual-preview?section=hero', '/settings/website/library'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->postJson('/settings/website', $this->body())->assertForbidden();
        $this->postJson('/settings/website/reorder', ['section' => 'faqs', 'items' => []])->assertForbidden();
        $this->assertDatabaseCount('website_contents', 0);
    }

    public function test_commercial_and_media_permissions_do_not_grant_cms_publication(): void
    {
        $role = Role::create(['name' => 'editor-comercial', 'active' => true, 'permissions_configured' => true]);
        foreach (['website.products.manage', 'website.media.manage'] as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'phone' => '3125550044']));
        $this->get('/settings/website/products')->assertOk()->assertDontSee('href="'.route('settings.website.visual-preview', ['section' => 'hero']).'"', false);
        $this->get('/settings/website/library')->assertOk();
        $this->get('/settings/website')->assertForbidden();
        $this->postJson('/settings/website', $this->body(['action' => 'publish']))->assertForbidden();
    }

    public function test_ordering_requires_complete_collection_and_uses_numeric_positions(): void
    {
        $items = [];
        for ($i = 1; $i <= 13; $i++) {
            $record = WebsiteContent::create(['section' => 'faqs', 'revision' => 1, 'status' => 'draft', 'title' => 'Pregunta '.$i, 'updated_by' => $this->admin->id, 'body' => 'Respuesta', 'payload' => ['sort_order' => (string) (($i - 1) * 10)]]);
            $items[] = ['id' => $record->id, 'revision' => 1];
        }
        $this->get('/settings/website?section=faqs')->assertOk()->assertSee('Ordenar colección completa')->assertDontSee('Pregunta 13');
        $this->get('/settings/website?section=faqs&ordering=1')->assertOk()->assertSeeInOrder(['Pregunta 2', 'Pregunta 3', 'Pregunta 11', 'Pregunta 13']);
        $this->postJson('/settings/website/reorder', ['section' => 'faqs', 'items' => array_slice($items, 0, 12)])->assertUnprocessable();
        $this->assertDatabaseCount('website_revisions', 0);
        $this->postJson('/settings/website/reorder', ['section' => 'faqs', 'items' => array_reverse($items)])->assertOk();
        $this->assertSame(0, (int) WebsiteContent::findOrFail($items[12]['id'])->payload['sort_order']);
    }
}
