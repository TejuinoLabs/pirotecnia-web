<?php

namespace Tests\Feature\Website;

use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteContent;
use App\Services\Website\PublicWebsiteService;
use App\Services\Website\WebsiteContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HomeExperienceTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120009110']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        Storage::fake('local');
    }

    private function publish(string $section, array $payload, ?UploadedFile $file = null): WebsiteContent
    {
        $this->actingAs($this->actor);
        $service = app(WebsiteContentService::class);
        $record = $service->save($this->actor, ['section' => $section, 'revision' => 0, 'title' => 'Contenido '.$section, 'body' => 'Texto institucional autorizado', 'payload' => $payload, 'action' => 'draft', 'publication_evidence' => 'Autorización sintética de QA'], $file);
        foreach (['approve', 'publish'] as $action) {
            $record = $service->save($this->actor, $record->only(['id', 'section', 'revision', 'title', 'body', 'payload', 'publication_evidence']) + ['action' => $action, 'rights_confirmed' => true]);
        }
        auth()->forgetGuards();

        return $record;
    }

    public function test_home_has_one_semantic_navigation_tree_and_keeps_institutional_content(): void
    {
        $this->publish('general', ['about_title' => 'Familia y compromiso', 'about_body' => 'Historia verificada', 'history' => 'Nuestra historia publicada', 'mission' => 'Misión registrada']);
        $this->publish('hero', ['hero_title' => 'Mensaje editorial autorizado', 'hero_subtitle' => 'Descripción revisada']);
        $response = $this->get('/')->assertOk()->assertSee('Detonando Emociones')->assertSee('Mensaje editorial autorizado')->assertSee('Nuestra historia publicada')->assertSee('Misión registrada')->assertSee('data-home-section="nosotros"', false)->assertSee('data-home-availability', false)->assertDontSee('data-portfolio-gallery', false)->assertDontSee('data-promotion-placement', false)->assertDontSee('Tu evento</span>', false);
        $this->assertSame(1, substr_count($response->getContent(), '<h1 '));
        $this->assertSame(1, substr_count($response->getContent(), 'aria-current='));
        $response->assertSeeInOrder(['id="inicio"', 'id="accesos"', 'id="servicios"', 'id="nosotros"', 'id="seguridad"', 'id="planea"', 'id="preguntas"', 'id="contacto"'], false);
    }

    public function test_approved_institutional_photo_can_be_managed_in_existing_general_editor(): void
    {
        $record = $this->publish('general', ['about_title' => 'Nosotros', 'about_body' => 'Descripción verificada', 'alt' => 'Fotografía institucional autorizada'], UploadedFile::fake()->image('equipo.jpg', 100, 80));
        $settings = app(PublicWebsiteService::class)->published()['settings'];
        $this->assertSame(route('website.media', ['content' => $record->id, 'v' => $record->published_version_id]), $settings['about_media_url']);
        $this->get('/')->assertOk()->assertSee('Fotografía institucional autorizada');
        $this->get($settings['about_media_url'])->assertOk();
        $this->actingAs($this->actor)->get('/settings/website?section=general')->assertOk()->assertSee('Fotografía institucional')->assertSee('name="media"', false)->assertDontSee('name="payload[video_url]"', false);
        $this->postJson('/settings/website', ['section' => 'general', 'revision' => 0, 'action' => 'draft', 'media' => UploadedFile::fake()->create('video.mp4', 1, 'video/mp4')])->assertUnprocessable()->assertJsonValidationErrors('media');
    }

    public function test_existing_cms_gallery_uses_shared_viewer_and_rechecks_publication(): void
    {
        $record = $this->publish('gallery', ['alt' => 'Fotografía revisada', 'category' => 'Celebración publicada'], UploadedFile::fake()->image('espectaculo.jpg', 120, 80));
        $this->get('/')->assertOk()->assertSee('data-portfolio-gallery', false)->assertSee('data-portfolio-open="contenido-'.$record->id.'"', false)->assertSee('Contenido gallery');
        $url = route('website.gallery-content', $record);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('event.id', 'contenido-'.$record->id)->assertJsonPath('event.organizer_url', route('organizer.form'))->assertHeader('Cache-Control', 'no-store, private');
        $this->assertArrayNotHasKey('publication_evidence', $response->json('event'));
        $this->assertArrayNotHasKey('media_path', $response->json('event'));
        $record->update(['published_version_id' => null]);
        $this->getJson($url)->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('data-portfolio-gallery', false);
        $this->get('/galeria')->assertOk()->assertSee('Próximamente, más momentos espectaculares');
    }

    public function test_home_deduplicates_benefits_without_changing_the_public_eligibility_service(): void
    {
        $this->mock(\App\Services\Promotions\PromotionEligibilityService::class, function ($mock) {
            $offer = ['id' => 1, 'title' => 'Beneficio vigente único', 'description' => 'Condiciones publicadas', 'image' => null, 'personalized' => true];
            $mock->shouldReceive('publicOffers')->with('banner')->once()->andReturn([$offer]);
            $mock->shouldReceive('publicOffers')->with('section')->once()->andReturn([$offer]);
        });
        $html = $this->get('/')->assertOk()->assertSee('Verifica tu correo')->assertSee('artículos y servicios no regulados')->getContent();
        $this->assertSame(1, substr_count($html, 'Promociones para ti'));
        $this->assertSame(1, substr_count($html, 'Beneficio vigente único'));
    }

    public function test_no_script_date_query_opens_the_selected_month_and_does_not_reserve(): void
    {
        $this->get('/disponibilidad?date=2028-08-12')->assertOk()->assertSee('2028-08');
        $this->getJson('/disponibilidad/datos?month=2028-08')->assertOk()->assertJsonStructure(['data' => ['2028-08-12' => ['date', 'state', 'label']]])->assertDontSee('client_name')->assertDontSee('event_id');
        $this->assertDatabaseCount('website_event_requests', 0);
        $this->assertDatabaseCount('events', 0);
        $this->getJson('/disponibilidad?date=invalid')->assertUnprocessable();
    }
}
