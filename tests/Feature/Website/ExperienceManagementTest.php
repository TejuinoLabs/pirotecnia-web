<?php

namespace Tests\Feature\Website;

use App\Models\EventType;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Website\Organizer\ExperienceEditorial;
use App\Services\Website\Organizer\PackageShowcase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExperienceManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Package $package;

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $role = Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550881']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin);
        $this->package = Package::forceCreate(['name' => 'Operación conservada', 'price' => '250.00', 'status' => 'active']);
        $this->type = EventType::forceCreate(['name' => 'Celebración real', 'description' => 'Categoría de prueba']);
    }

    private function body(array $replace = []): array
    {
        return array_replace(['revision' => 0, 'mode' => 'publish', 'name' => 'Una experiencia especial', 'slug' => 'experiencia-especial', 'summary' => 'Descripción comercial autorizada', 'description' => 'Detalle de la celebración', 'feature_lines' => "Destellos de color\nAtención personalizada", 'included_lines' => "Servicio acordado\nAcompañamiento", 'price_mode' => 'fixed', 'price' => '4100.00', 'duration' => '30 segundos', 'featured' => false, 'sort_order' => 0, 'event_type_ids' => [$this->type->id], 'rights_confirmed' => 1], $replace);
    }

    private function url(): string
    {
        return route('organizer.experiences.save', ['package' => $this->package->id]);
    }

    public function test_editor_publishes_without_photos_and_preserves_the_operational_package(): void
    {
        $other = EventType::forceCreate(['name' => 'Otra celebración', 'description' => 'Otra']);
        $this->post($this->url(), $this->body(['event_type_ids' => [$this->type->id, $other->id]]))->assertRedirect();
        $p = WebsiteCommercialProfile::where('package_id', $this->package->id)->firstOrFail();
        $this->assertSame('published', $p->status);
        $this->assertCount(2, $p->eventTypes);
        $this->assertSame(['Servicio acordado', 'Acompañamiento'], $p->experience_details['included']);
        $this->assertSame('Operación conservada', $this->package->fresh()->name);
        $this->assertEquals(250, $this->package->fresh()->price);
        $this->get('/paquetes')->assertOk()->assertSee('Una experiencia especial')->assertDontSee('$0.00');
        $slug = app(ExperienceEditorial::class)->categories()->firstWhere('id', $this->type->id)['slug'];
        $this->getJson('/paquetes?category='.$slug)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('active_type_id', $this->type->id);
        $this->get(route('organizer.package', ['profile' => $p->id, 'slug' => $p->slug]))->assertOk()->assertSee('Quiero esta experiencia')->assertSee('Servicio acordado')->assertSee('30 segundos');
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_saving_a_draft_does_not_change_public_content_and_private_preview_uses_it(): void
    {
        $this->post($this->url(), $this->body())->assertRedirect();
        $this->post($this->url(), $this->body(['revision' => 1, 'mode' => 'draft', 'name' => 'Cambio todavía privado', 'price' => '9000.00']))->assertRedirect();
        $p = WebsiteCommercialProfile::where('package_id', $this->package->id)->firstOrFail();
        $this->assertSame('Una experiencia especial', $p->name);
        $this->assertSame(410000, $p->price_cents);
        $this->get('/paquetes')->assertSee('Una experiencia especial')->assertDontSee('Cambio todavía privado');
        $this->get(route('organizer.experiences.preview', ['package' => $this->package->id]))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertSee('Cambio todavía privado');
        $this->post($this->url(), $this->body(['revision' => 1]))->assertConflict();
        auth()->forgetGuards();
        $this->get(route('organizer.experiences.preview', ['package' => $this->package->id]))->assertRedirect();
    }

    public function test_configuration_has_active_categories_and_a_private_replaceable_pdf(): void
    {
        $editorial = app(ExperienceEditorial::class);
        $config = collect($editorial->read())->except('pdf_path')->all() + ['revision' => 0];
        $config['categories'] = [$this->type->id => ['name' => 'Nombre público', 'slug' => 'nombre-publico', 'icon' => 'heart', 'active' => false, 'sort_order' => 1]];
        $editorial->save($this->admin, $config);
        $this->post($this->url(), $this->body())->assertRedirect();
        $this->get('/paquetes')->assertDontSee('Celebración real');
        $this->getJson('/paquetes?event_type_id='.$this->type->id)->assertUnprocessable();
        $this->get(route('organizer.experiences.pdf'))->assertNotFound();
        $this->assertSame('Celebración real', $this->type->fresh()->name);
        $config['revision'] = 1;
        $config['pdf_published'] = true;
        $pdf = UploadedFile::fake()->createWithContent('catalogo.pdf', "%PDF-1.4\nContenido de prueba");
        app(ExperienceEditorial::class)->save($this->admin, $config, $pdf);
        $path = app(ExperienceEditorial::class)->read()['pdf_path'];
        $this->get(route('organizer.experiences.pdf'))->assertOk()->assertDownload('Catalogo-Experiencias-San-Rafael.pdf');
        $config['revision'] = 2;
        app(ExperienceEditorial::class)->save($this->admin, $config, $pdf);
        $this->assertNotSame($path, app(ExperienceEditorial::class)->read()['pdf_path']);
        Storage::disk('local')->assertExists($path);
        $config['revision'] = 3;
        $config['pdf_published'] = false;
        app(ExperienceEditorial::class)->save($this->admin, $config);
        $this->get(route('organizer.experiences.pdf'))->assertNotFound();
    }

    public function test_hiding_and_archiving_are_private_and_revision_checked(): void
    {
        $this->post($this->url(), $this->body())->assertRedirect();
        $p = WebsiteCommercialProfile::firstOrFail();
        $route = route('organizer.experiences.state', ['profile' => $p->id]);
        $this->post($route, ['revision' => 0, 'status' => 'archived'])->assertConflict();
        $this->post($route, ['revision' => 1, 'status' => 'archived'])->assertRedirect();
        $this->get(route('organizer.package', ['profile' => $p->id, 'slug' => $p->slug]))->assertNotFound();
        $this->get('/sitemap.xml')->assertDontSee($p->slug);
        $this->assertDatabaseHas('packages', ['id' => $this->package->id]);
    }

    public function test_publication_price_media_and_configuration_permissions_are_enforced(): void
    {
        $role = Role::create(['name' => 'experience_editor', 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'website.packages.manage']);
        $editor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550882']);
        $this->actingAs($editor);
        $this->post($this->url(), $this->body(['mode' => 'draft']))->assertRedirect();
        $this->post($this->url(), $this->body(['revision' => 1]))->assertForbidden();
        $this->get(route('organizer.experiences.configuration'))->assertForbidden();
        $this->get('/paquetes')->assertDontSee('Una experiencia especial');
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'website.publish']);
        $this->post($this->url(), $this->body(['revision' => 1]))->assertForbidden();
        $this->assertDatabaseHas('website_commercial_profiles', ['status' => 'draft']);
    }

    public function test_admin_listing_filters_and_editor_pages_render_with_legacy_profiles(): void
    {
        $this->post($this->url(), $this->body())->assertRedirect();
        $this->get(route('organizer.experiences.index', ['category' => $this->type->id, 'status' => 'published', 'sort' => 'order']))->assertOk()->assertSee('Una experiencia especial');
        $this->get(route('organizer.experiences.edit', ['package' => $this->package->id]))->assertOk()->assertSee('Vinculación operativa')->assertSee('Guardar borrador');
        $this->get(route('organizer.experiences.configuration'))->assertOk()->assertSee('Catálogo comercial PDF');
        $this->get(route('organizer.experiences.index', ['media' => 'video']))->assertOk()->assertDontSee('Una experiencia especial');
    }

    public function test_configured_fallbacks_are_illustrative_and_unreferenced_assets_stay_private(): void
    {
        $asset = app(\App\Services\Website\WebsiteMediaLibrary::class)->save($this->admin, ['revision' => 0, 'title' => 'Respaldo QA', 'alt' => 'Imagen ilustrativa de prueba', 'rights_confirmed' => true, 'rights_evidence' => 'Generada para prueba'], UploadedFile::fake()->image('respaldo.jpg', 300, 200));
        $this->get(route('organizer.experiences.media', ['asset' => $asset->id]))->assertNotFound();
        $config = collect(app(ExperienceEditorial::class)->read())->except('pdf_path')->all() + ['revision' => 0];
        $config['fallback_asset_id'] = $asset->id;
        app(ExperienceEditorial::class)->save($this->admin, $config);
        $this->post($this->url(), $this->body())->assertRedirect();
        $dto = app(PackageShowcase::class)->project(WebsiteCommercialProfile::firstOrFail());
        $this->assertTrue($dto['cover']['illustrative']);
        $this->get($dto['cover']['image'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($dto['cover']['image'].'&full=1')->assertOk();
        $this->get('/paquetes')->assertSee('Imagen ilustrativa');
        $asset->update(['archived_at' => now()]);
        $this->assertNull(app(PackageShowcase::class)->project(WebsiteCommercialProfile::firstOrFail())['cover']);
    }

    public function test_invalid_media_and_legacy_editor_cannot_bypass_price_permissions(): void
    {
        $this->postJson($this->url(), $this->body(['video_url' => 'https://localhost/private']))->assertUnprocessable();
        $this->assertDatabaseCount('website_commercial_profiles', 0);
        $this->post($this->url(), $this->body())->assertRedirect();
        $role = Role::create(['name' => 'limited_commercial_editor', 'permissions_configured' => true]);
        foreach (['website.packages.manage', 'website.publish'] as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }
        $this->actingAs(User::factory()->create(['role_id' => $role->id, 'phone' => '3125550883']));
        $this->post(route('organizer.admin.profile.save', ['kind' => 'package', 'subject' => $this->package->id]), ['revision' => 1, 'name' => 'Cambio', 'summary' => 'Resumen', 'price' => '1.00', 'price_mode' => 'fixed', 'show_price' => true, 'featured' => false, 'sort_order' => 0, 'status' => 'published', 'rights_confirmed' => true])->assertForbidden();
        $this->assertSame(410000, WebsiteCommercialProfile::firstOrFail()->price_cents);
    }

    public function test_uploaded_video_can_be_selected_replaced_and_unpublished_without_deleting_original(): void
    {
        $ffmpeg = '/opt/homebrew/bin/ffmpeg';
        if (! is_executable($ffmpeg)) {
            $this->markTestSkipped('A local FFmpeg binary is required to create a genuine silent QA video.');
        }
        $path = Storage::disk('local')->path('qa-video.mp4');
        $process = new \Symfony\Component\Process\Process([$ffmpeg, '-v', 'error', '-f', 'lavfi', '-i', 'color=c=blue:s=64x64:r=10:d=0.3', '-an', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', $path]);
        $process->setTimeout(15)->mustRun();
        $asset = app(\App\Services\Website\WebsiteMediaLibrary::class)->save($this->admin, ['revision' => 0, 'title' => 'Video sintético', 'alt' => 'Video azul de prueba sin audio', 'rights_confirmed' => true, 'rights_evidence' => 'Creado para QA'], new UploadedFile($path, 'qa.mp4', 'video/mp4', null, true));
        $url = route('organizer.experiences.video', ['asset' => $asset->id]);
        $this->get($url)->assertNotFound();
        $this->post($this->url(), $this->body(['video_asset_ids' => [$asset->id]]))->assertRedirect();
        $p = WebsiteCommercialProfile::firstOrFail();
        $this->assertSame('file', app(PackageShowcase::class)->project($p)['video']['video']['provider']);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->assertNotEmpty(app(\App\Services\Website\WebsiteMediaLibrary::class)->uses($asset));
        $media = $p->media()->where('media_asset_id', $asset->id)->firstOrFail();
        $this->post($this->url(), $this->body(['revision' => 1, 'video_url' => 'https://youtu.be/abcdefghijk', 'media' => [['id' => $media->id, 'alt' => $media->alt, 'sort_order' => 0, 'is_cover' => false, 'remove' => true]]]))->assertRedirect();
        $this->get($url)->assertNotFound();
        Storage::disk('local')->assertExists($asset->path);
        $this->assertSame('youtube', app(PackageShowcase::class)->project($p->fresh())['video']['video']['provider']);
    }

    public function test_operational_link_can_change_only_for_a_draft_without_history(): void
    {
        $this->post($this->url(), $this->body(['mode' => 'draft']))->assertRedirect();
        $profile = WebsiteCommercialProfile::firstOrFail();
        $target = Package::forceCreate(['name' => 'Otro paquete operativo', 'price' => '50.00', 'status' => 'active']);
        $this->post(route('organizer.experiences.relink', ['package' => $this->package->id]), ['revision' => 1, 'package_id' => $target->id])->assertRedirect(route('organizer.experiences.edit', ['package' => $target->id]));
        $this->assertSame($target->id, $profile->fresh()->package_id);
        $this->assertDatabaseHas('packages', ['id' => $this->package->id]);
        $profile->update(['status' => 'published']);
        $this->postJson(route('organizer.experiences.relink', ['package' => $target->id]), ['revision' => 2, 'package_id' => $this->package->id])->assertUnprocessable();
        $this->assertSame($target->id, $profile->fresh()->package_id);
    }
}
