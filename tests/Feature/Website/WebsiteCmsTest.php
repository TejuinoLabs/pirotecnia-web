<?php

namespace Tests\Feature\Website;

use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteContent;
use App\Services\Website\PublicWebsiteService;
use App\Services\Website\WebsiteContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WebsiteCmsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000000']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        Storage::fake('local');
    }

    private function data(array $changes = []): array
    {
        return array_replace(['section' => 'faqs', 'revision' => 0, 'title' => '¿Cómo consultar una fecha?', 'body' => 'Consulta las condiciones directamente.', 'payload' => [], 'action' => 'draft', 'publication_evidence' => null], $changes);
    }

    private function operation(WebsiteContent $content, string $action, array $changes = []): WebsiteContent
    {
        return app(WebsiteContentService::class)->save($this->admin, array_replace($content->fresh()->only(['id', 'revision', 'section', 'title', 'body', 'payload', 'publication_evidence']), ['action' => $action, 'rights_confirmed' => true], $changes));
    }

    private function publish(WebsiteContent $content): WebsiteContent
    {
        return $this->operation($this->operation($content, 'approve'), 'publish');
    }

    public function test_incomplete_draft_needs_neither_approval_nor_evidence(): void
    {
        $c = app(WebsiteContentService::class)->save($this->admin, $this->data(['title' => null, 'body' => null]));
        $this->assertSame('draft', $c->status);
        $this->assertNull($c->approved_by);
        $this->assertCount(1, $c->versions);
        $this->assertSame([], app(PublicWebsiteService::class)->published()['entries']['faqs']);
        $this->assertDatabaseHas('inventory_audits', ['action' => 'website.draft', 'entity_id' => $c->id]);
    }

    public function test_validation_names_each_required_field_and_section_without_cross_section_rules(): void
    {
        $this->actingAs($this->admin)->postJson('/settings/website', $this->data(['section' => 'hero', 'title' => null, 'body' => null, 'action' => 'approve']))
            ->assertUnprocessable()->assertJsonValidationErrors(['payload.hero_title', 'payload.hero_subtitle'])
            ->assertJsonMissingValidationErrors(['title', 'body', 'publication_evidence']);
        $r = $this->postJson('/settings/website', $this->data(['section' => 'hero', 'action' => 'approve']))->json('errors');
        $this->assertStringContainsString('Portada · Mensaje principal', $r['payload.hero_title'][0]);
        $this->assertStringContainsString('Portada · Texto de apoyo', $r['payload.hero_subtitle'][0]);
        $this->postJson('/settings/website', $this->data(['section' => 'hero', 'action' => 'approve', 'payload' => ['hero_title' => 'Mensaje revisado', 'hero_subtitle' => 'Texto confirmado']]))->assertRedirect();
        $this->assertSame('approved', WebsiteContent::firstOrFail()->status);
        $this->operation(WebsiteContent::firstOrFail(), 'publish');
        $this->get('/')->assertOk()->assertSee('Mensaje revisado');
    }

    public function test_error_summary_links_inline_errors_and_does_not_bleed_to_another_section(): void
    {
        $this->actingAs($this->admin)->from('/settings/website?section=hero')->post('/settings/website', $this->data(['section' => 'hero', 'action' => 'approve']))->assertSessionHasErrors(['payload.hero_title', 'payload.hero_subtitle']);
        $this->get('/settings/website?section=hero')->assertOk()->assertSee('href="#website-hero-title"', false)->assertSee('id="website-hero-title-error"', false)->assertSee('aria-invalid="true"', false);
        $this->get('/settings/website?section=contact')->assertOk()->assertDontSee('Portada · Mensaje principal:');
    }

    public function test_draft_edit_does_not_change_public_text_and_previous_approval_is_invalidated(): void
    {
        $c = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data()));
        $published = $c->published_version_id;
        $c = $this->operation($c, 'draft', ['title' => 'Pregunta nueva']);
        $this->assertSame($published, $c->published_version_id);
        $this->assertSame('¿Cómo consultar una fecha?', app(PublicWebsiteService::class)->published()['entries']['faqs'][0]['title']);
        $this->assertNull($c->approved_by);
        $this->assertFalse($c->publication_confirmed);
        $this->expectException(ValidationException::class);
        $this->operation($c, 'publish');
    }

    public function test_explicit_approval_uses_server_identity_dates_and_publication_is_separate(): void
    {
        $c = app(WebsiteContentService::class)->save($this->admin, $this->data(['action' => 'approve', 'approved_by' => 999, 'approved_at' => '2000-01-01', 'updated_by' => 999, 'status' => 'published', 'publication_confirmed' => true]));
        $this->assertSame($this->admin->id, $c->approved_by);
        $this->assertTrue($c->approved_at->isToday());
        $this->assertNull($c->published_version_id);
        $this->assertSame([], app(PublicWebsiteService::class)->published()['entries']['faqs']);
        $c = $this->operation($c, 'publish');
        $this->assertNotNull($c->published_version_id);
        $this->assertNotNull($c->published_at);
        $this->assertSame($this->admin->id, $c->updated_by);
    }

    public function test_unapproved_material_change_cannot_be_published_even_with_forged_confirmation(): void
    {
        $c = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data()));
        $this->actingAs($this->admin)->postJson('/settings/website', array_replace($c->only(['id', 'revision', 'section', 'title', 'body', 'payload']), ['action' => 'publish', 'title' => 'Cambio no aprobado', 'publication_confirmed' => true, 'approved_by' => $this->admin->id]))->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->assertSame('¿Cómo consultar una fecha?', app(PublicWebsiteService::class)->published()['entries']['faqs'][0]['title']);
    }

    public function test_media_evidence_and_fresh_consent_required_and_public_media_remains_old_during_draft(): void
    {
        $service = app(WebsiteContentService::class);
        $c = $service->save($this->admin, $this->data(['section' => 'gallery', 'payload' => ['alt' => 'Fotografía autorizada'], 'publication_evidence' => 'Referencia de consentimiento y autoría']), UploadedFile::fake()->image('primera.jpg'));
        $this->get(route('website.media', $c))->assertNotFound();
        $this->actingAs($this->admin)->postJson('/settings/website', array_replace($c->only(['id', 'revision', 'section', 'title', 'body', 'payload', 'publication_evidence']), ['action' => 'approve', 'rights_confirmed' => false]))->assertUnprocessable()->assertJsonValidationErrors('rights_confirmed');
        $c = $this->publish($c);
        $this->get(route('website.media', $c).'?v[]=bad')->assertNotFound();
        $path = $c->media_path;
        $published = $c->published_version_id;
        $data = array_replace($c->only(['id', 'revision', 'section', 'title', 'body', 'payload', 'publication_evidence']), ['action' => 'draft']);
        $c = $service->save($this->admin, $data, UploadedFile::fake()->image('segunda.jpg'));
        $this->assertNotSame($path, $c->media_path);
        $response = $this->get(route('website.media', ['content' => $c, 'v' => $published]))->assertOk();
        $this->assertSame(Storage::disk('local')->path($path), $response->baseResponse->getFile()->getPathname());
        $this->actingAs($this->admin)->get(route('settings.website.media', $c))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNull($c->approved_by);
        $c = $this->publish($c);
        $this->get(route('website.media', ['content' => $c, 'v' => $published]))->assertNotFound();
        $this->get(route('website.media', ['content' => $c, 'v' => $c->published_version_id]))->assertOk();
    }

    public function test_protected_content_reports_evidence_without_forcing_routine_faq_to_retype_identity(): void
    {
        $this->actingAs($this->admin)->postJson('/settings/website', $this->data(['section' => 'testimonials', 'action' => 'approve', 'payload' => ['author' => 'Persona autorizada'], 'rights_confirmed' => true]))->assertUnprocessable()->assertJsonValidationErrors('publication_evidence');
        $c = app(WebsiteContentService::class)->save($this->admin, $this->data(['action' => 'approve']));
        $this->assertTrue(app(WebsiteContentService::class)->isApproved($c));
        $this->assertNull($c->publication_evidence);
    }

    public function test_restore_creates_a_new_draft_preserves_publication_and_does_not_reuse_approval(): void
    {
        $c = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data()));
        $version = $c->published_version_id;
        $c = $this->operation($c, 'draft', ['title' => 'Segunda versión']);
        $c = $this->publish($c);
        $latest = $c->published_version_id;
        $c = $this->operation($c, 'restore', ['restore_version' => $version]);
        $this->assertSame('¿Cómo consultar una fecha?', $c->title);
        $this->assertSame($latest, $c->published_version_id);
        $this->assertSame('Segunda versión', app(PublicWebsiteService::class)->published()['entries']['faqs'][0]['title']);
        $this->assertNull($c->approved_by);
        $this->assertSame('restore', $c->versions()->latest('number')->first()->action);
        $this->actingAs($this->admin)->get(route('settings.website.preview', ['content' => $c, 'version' => $version]))->assertOk()->assertSee('¿Cómo consultar una fecha?');
        $other = app(WebsiteContentService::class)->save($this->admin, $this->data());
        $this->get(route('settings.website.preview', ['content' => $other, 'version' => $version]))->assertNotFound();
        $this->expectException(ValidationException::class);
        $this->operation($other, 'restore', ['restore_version' => $version]);
    }

    public function test_explicit_unpublish_removes_publication_but_preserves_versions_and_draft(): void
    {
        $c = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data()));
        $c = $this->operation($c, 'unpublish');
        $this->assertNull($c->published_version_id);
        $this->assertSame('¿Cómo consultar una fecha?', $c->title);
        $this->assertCount(4, $c->versions);
        $this->assertSame([], app(PublicWebsiteService::class)->published()['entries']['faqs']);
    }

    public function test_optimistic_revision_and_immutable_section_protect_all_transitions(): void
    {
        $c = app(WebsiteContentService::class)->save($this->admin, $this->data());
        $c = $this->operation($c, 'review');
        foreach ([['revision' => 1], ['section' => 'events']] as $change) {
            $this->actingAs($this->admin)->postJson('/settings/website', array_replace($c->only(['id', 'revision', 'section', 'title', 'body', 'payload']), ['action' => 'approve'], $change))->assertUnprocessable()->assertJsonValidationErrors('revision');
        }
        $this->assertSame('review', $c->fresh()->status);
    }

    public function test_authorization_applies_to_edit_approve_publish_restore_unpublish_and_previews(): void
    {
        $c = app(WebsiteContentService::class)->save($this->admin, $this->data());
        $this->get('/settings/website')->assertRedirect('/login');
        $role = Role::firstOrCreate(['name' => 'sin-acceso']);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']);
        $this->actingAs($user)->get('/settings/website')->assertForbidden();
        foreach (WebsiteContentService::ACTIONS as $action) {
            $this->post('/settings/website', array_replace($c->only(['id', 'revision', 'section']), ['action' => $action]))->assertForbidden();
        }
        $this->get(route('settings.website.preview', $c))->assertForbidden();
        $this->get(route('settings.website.media', $c))->assertForbidden();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(WebsiteContentService::class)->save($user, $this->data());
    }

    public function test_private_preview_works_for_incomplete_draft_without_exposing_internal_evidence(): void
    {
        $c = app(WebsiteContentService::class)->save($this->admin, $this->data(['title' => null, 'body' => null, 'publication_evidence' => 'REFERENCIA INTERNA']));
        $this->actingAs($this->admin)->get(route('settings.website.preview', $c))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Cache-Control', 'no-store, private')->assertDontSee('REFERENCIA INTERNA');
        $this->get('/')->assertOk()->assertDontSee('REFERENCIA INTERNA');
    }

    public function test_preview_uses_landing_layout_with_only_selected_draft_and_keeps_publication(): void
    {
        $service = app(WebsiteContentService::class);
        $content = $this->publish($service->save($this->admin, $this->data(['section' => 'general', 'payload' => ['about_title' => 'Nosotros publicados', 'about_body' => 'Presentación publicada', 'history' => 'Historia publicada']])));
        $published = $content->published_version_id;
        $content = $this->operation($content, 'draft', ['payload' => ['about_title' => 'Nosotros en revisión', 'about_body' => 'Presentación revisada', 'history' => 'Historia revisada', 'mission' => 'Misión revisada'], 'publication_evidence' => 'FUENTE PRIVADA']);
        $service->save($this->admin, $this->data(['section' => 'hero', 'payload' => ['hero_title' => 'OTRO BORRADOR PRIVADO']]));
        $versions = $content->versions()->count();
        $this->actingAs($this->admin)->get(route('settings.website.preview', $content))
            ->assertOk()->assertViewIs('landing-page')->assertSee('class="web-shell web-editorial-grid"', false)
            ->assertSee('Nosotros en revisión')->assertSee('Historia revisada')->assertSee('Misión revisada')
            ->assertDontSee('Historia publicada')->assertDontSee('OTRO BORRADOR PRIVADO')->assertDontSee('FUENTE PRIVADA')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertSame($versions, $content->versions()->count());
        $this->assertSame($published, $content->fresh()->published_version_id);
        $this->get('/')->assertOk()->assertSee('Historia publicada')->assertDontSee('Historia revisada')->assertDontSee('Vista previa privada');
    }

    public function test_all_sections_support_private_preview_of_incomplete_drafts(): void
    {
        foreach (array_keys(PublicWebsiteService::SECTIONS) as $section) {
            $content = app(WebsiteContentService::class)->save($this->admin, $this->data(['section' => $section, 'title' => null, 'body' => null]));
            $this->actingAs($this->admin)->get(route('settings.website.preview', $content))->assertOk()->assertSee('Vista previa privada');
            $this->assertNull($content->fresh()->published_version_id);
        }
    }

    public function test_preview_media_uses_authorized_endpoint_without_publishing_the_file(): void
    {
        $content = app(WebsiteContentService::class)->save($this->admin, $this->data(['section' => 'hero', 'payload' => ['hero_title' => 'Portada privada', 'hero_subtitle' => 'Texto privado', 'alt' => 'Imagen privada']]), UploadedFile::fake()->image('portada.png'));
        $this->actingAs($this->admin)->get(route('settings.website.preview', $content))->assertOk()
            ->assertSee(route('settings.website.media', $content), false)->assertDontSee(route('website.media', $content), false);
        $this->get(route('settings.website.media', $content))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('website.media', $content))->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('Portada privada');
    }

    public function test_navigation_can_save_incomplete_draft_and_go_to_next_section_without_publishing(): void
    {
        $this->actingAs($this->admin)->post('/settings/website', $this->data(['title' => 'Texto capturado', 'body' => null, 'return_section' => 'hero']))->assertRedirect(route('settings.website.index', ['section' => 'hero']));
        $this->assertDatabaseHas('website_contents', ['title' => 'Texto capturado', 'status' => 'draft']);
        $this->assertSame([], app(PublicWebsiteService::class)->published()['entries']['faqs']);
    }

    public function test_admin_history_and_field_validation_do_not_remove_upload_safety(): void
    {
        $this->actingAs($this->admin)->get('/settings/website')->assertOk()->assertSee('Sitio web público');
        $c = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data()));
        $this->get('/settings/website?section=faqs&edit='.$c->id)->assertOk()->assertSee('Historial de revisiones')->assertSee('Publicación');
        $this->postJson('/settings/website', $this->data(['section' => 'social', 'payload' => ['url' => 'javascript:alert(1)']]))->assertUnprocessable()->assertJsonValidationErrors('payload.url');
        $this->postJson('/settings/website', $this->data(['section' => 'contact', 'payload' => ['contact_phone' => '5000-0000-demo']]))->assertUnprocessable()->assertJsonValidationErrors('payload.contact_phone');
        $this->postJson('/settings/website', $this->data(['section' => 'gallery', 'media' => UploadedFile::fake()->create('imagen.svg', 1, 'image/svg+xml')]))->assertUnprocessable()->assertJsonValidationErrors('media');
        $this->postJson('/settings/website', $this->data(['section' => 'hero', 'payload' => ['about_body' => 'Campo de otra sección']]))->assertUnprocessable()->assertJsonValidationErrors('payload');
    }

    public function test_failed_approval_cleans_new_upload_and_keeps_previous_publication(): void
    {
        $c = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data(['section' => 'gallery', 'payload' => ['alt' => 'Imagen autorizada'], 'publication_evidence' => 'Derechos de prueba']), UploadedFile::fake()->image('a.png')));
        $before = Storage::disk('local')->allFiles('website-media');
        $live = $c->published_version_id;
        $data = array_replace($c->only(['id', 'revision', 'section', 'title', 'body', 'payload', 'publication_evidence']), ['action' => 'approve', 'payload' => [], 'rights_confirmed' => true]);
        $this->actingAs($this->admin)->postJson('/settings/website', $data + ['media' => UploadedFile::fake()->image('b.png')])->assertUnprocessable()->assertJsonValidationErrors('payload.alt');
        $this->assertSame($before, Storage::disk('local')->allFiles('website-media'));
        $this->assertSame($live, $c->fresh()->published_version_id);
    }

    public function test_responsive_media_derivatives_stay_available_during_draft_and_are_revoked_on_explicit_unpublish(): void
    {
        $this->actingAs($this->admin)->post('/settings/website', $this->data(['section' => 'gallery', 'action' => 'approve', 'payload' => ['alt' => 'Fotografía autorizada'], 'publication_evidence' => 'Referencia de derechos', 'rights_confirmed' => true, 'media' => UploadedFile::fake()->image('foto.jpg', 3000, 1500)]))->assertRedirect();
        $c = $this->operation(WebsiteContent::firstOrFail(), 'publish');
        $this->assertSame(2400, $c->media_width);
        $this->assertSame(1200, $c->media_height);
        $entry = app(PublicWebsiteService::class)->published()['entries']['gallery'][0];
        foreach (['640w', '1280w', '2400w'] as $width) {
            $this->assertStringContainsString($width, $entry['media_srcset']);
        }
        $r = $this->get(route('website.media', ['content' => $c, 'w' => 640]))->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertSame(640, getimagesize($r->baseResponse->getFile()->getPathname())[0]);
        $this->get(route('website.media', ['content' => $c, 'w' => 1280]))->assertOk();
        $this->get(route('website.media', ['content' => $c, 'w' => '../archivo']))->assertNotFound();
        $this->get(route('website.media', ['content' => $c, 'w' => 999]))->assertNotFound();
        $c = $this->operation($c, 'draft');
        $this->get(route('website.media', ['content' => $c, 'w' => 640]))->assertOk();
        $this->operation($c, 'unpublish');
        $this->get(route('website.media', ['content' => $c, 'w' => 640]))->assertNotFound();
    }

    public function test_singletons_and_published_legal_identifiers_remain_unique(): void
    {
        $service = app(WebsiteContentService::class);
        $service->save($this->admin, $this->data(['section' => 'hero']));
        $this->actingAs($this->admin)->postJson('/settings/website', $this->data(['section' => 'hero']))->assertUnprocessable()->assertJsonValidationErrors('section');
        $data = $this->data(['section' => 'legal', 'payload' => ['slug' => 'privacy_policy'], 'publication_evidence' => 'Documento autorizado']);
        $this->publish($service->save($this->admin, $data));
        $second = $this->operation($service->save($this->admin, $data), 'approve');
        $this->expectException(ValidationException::class);
        $this->operation($second, 'publish');
    }

    public function test_public_projection_never_serializes_audit_evidence_or_approval_identity(): void
    {
        $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data()));
        $entry = app(PublicWebsiteService::class)->published()['entries']['faqs'][0];
        foreach (['approved_by', 'approved_at', 'updated_by', 'publication_evidence', 'snapshot', 'media_path', 'approval_fingerprint'] as $key) {
            $this->assertArrayNotHasKey($key, $entry);
        }
        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_preview_without_changes_is_read_only_and_preview_with_changes_keeps_old_publication(): void
    {
        $content = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data()));
        $number = $content->revision;
        $content = $this->operation($content, 'preview');
        $this->assertSame($number, $content->revision);
        $this->assertTrue(app(WebsiteContentService::class)->isApproved($content));
        $content = $this->operation($content, 'preview', ['title' => 'Cambios para vista previa']);
        $this->assertSame($number + 1, $content->revision);
        $this->assertNull($content->approved_by);
        $this->assertSame('¿Cómo consultar una fecha?', app(PublicWebsiteService::class)->published()['entries']['faqs'][0]['title']);
    }

    public function test_withdrawing_contact_does_not_resurrect_the_default_phone(): void
    {
        $content = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data(['section' => 'contact', 'payload' => ['contact_phone' => '529999999999']])));
        $this->operation($content, 'unpublish');
        $this->assertArrayNotHasKey('contact_phone', app(PublicWebsiteService::class)->published()['settings']);
        $this->operation($content->fresh(), 'draft');
        $this->assertArrayNotHasKey('contact_phone', app(PublicWebsiteService::class)->published()['settings']);
    }

    public function test_camera_orientation_is_applied_before_exif_is_removed_by_webp_conversion(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('El entorno no incluye lectura EXIF.');
        }
        $jpeg = UploadedFile::fake()->image('camara.jpg', 30, 60)->get();
        $exif = "Exif\0\0".'II'.pack('v', 42).pack('V', 8).pack('v', 1).pack('v', 0x0112).pack('v', 3).pack('V', 1).pack('v', 6)."\0\0".pack('V', 0);
        $path = tempnam(sys_get_temp_dir(), 'website-exif-');
        try {
            file_put_contents($path, substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));
            $this->assertSame(6, exif_read_data($path)['Orientation']);
            $image = new UploadedFile($path, 'camara.jpg', 'image/jpeg', null, true);
            $record = app(WebsiteContentService::class)->save($this->admin, $this->data(['section' => 'gallery']), $image);
            $this->assertSame(60, $record->media_width);
            $this->assertSame(30, $record->media_height);
            $this->assertSame('image/webp', getimagesize(Storage::disk('local')->path($record->media_path))['mime']);
        } finally {
            @unlink($path);
        }
    }

    public function test_scheduled_publication_preserves_current_snapshot_and_honors_expiry(): void
    {
        $content = $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data()));
        $previous = $content->published_version_id;
        $content = $this->operation($content, 'draft', ['title' => 'Pregunta programada', 'payload' => ['publish_at' => now('America/Mexico_City')->addHours(2)->toDateTimeString(), 'publish_until' => now('America/Mexico_City')->addHours(4)->toDateTimeString()]]);
        $content = $this->publish($content);
        $this->assertSame($previous, $content->fresh()->published_version_id);
        $this->assertDatabaseCount('website_publication_schedules', 1);
        $this->assertSame(0, app(\App\Services\Website\WebsiteScheduledPublication::class)->run());
        $this->travel(3)->hours();
        $this->assertSame(1, app(\App\Services\Website\WebsiteScheduledPublication::class)->run());
        $this->assertSame('Pregunta programada', app(PublicWebsiteService::class)->published()['entries']['faqs'][0]['title']);
        $this->travel(2)->hours();
        $this->assertSame([], app(PublicWebsiteService::class)->published()['entries']['faqs']);
    }

    public function test_ga4_requires_reviewed_privacy_valid_id_and_disabled_enhanced_measurement(): void
    {
        $settings = app(\App\Services\Website\WebsiteSettings::class);
        $data = \App\Services\Website\WebsiteSettings::DEFAULTS;
        $data['ga4_measurement_id'] = 'G-ABCDEF1234';
        $data['analytics_privacy_approved'] = true;
        $settings->save($this->admin, $data + ['revision' => 0]);
        $this->assertNull($settings->ga4());
        $this->publish(app(WebsiteContentService::class)->save($this->admin, $this->data(['section' => 'legal', 'title' => 'Aviso de privacidad', 'body' => 'Aviso revisado para la prueba', 'publication_evidence' => 'Fuente y revisión administrativa', 'payload' => ['slug' => 'privacy_policy']])));
        $data['analytics_enhanced_measurement_disabled'] = true;
        $settings->save($this->admin, $data + ['revision' => 1]);
        $this->assertSame('G-ABCDEF1234', $settings->ga4());
        $this->get('/?email=privado@example.test&reference=EVT-1')->assertOk()->assertSee('data-public-analytics', false)->assertDontSee('privado@example.test')->assertDontSee('reference=EVT-1')->assertSee('data-location="'.rtrim(config('public-website.canonical_url'), '/').'/'.'"', false);
        $this->withHeader('DNT', '1')->get('/')->assertOk()->assertDontSee('data-public-analytics', false);
        $this->withHeader('DNT', '0')->actingAs($this->admin)->get('/mi-cuenta')->assertOk()->assertDontSee('data-public-analytics', false);
    }
}
