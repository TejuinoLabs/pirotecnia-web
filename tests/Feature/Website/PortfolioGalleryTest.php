<?php

namespace Tests\Feature\Website;

use App\Models\Event;
use App\Models\EventType;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Models\WebsiteMediaAsset;
use App\Models\WebsitePortfolioEvent;
use App\Services\Admin\AdminMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PortfolioGalleryTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private EventType $type;

    private array $image;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120009100']);
        $this->type = EventType::forceCreate(['name' => 'Bodas', 'description' => 'Celebración']);
        Storage::fake('local');
        $this->actingAs($this->actor);
        $this->image = app(AdminMediaService::class)->upload(UploadedFile::fake()->image('autorizada.jpg', 100, 80), 'image', $this->actor->id);
        auth()->forgetGuards();
    }

    private function publication(array $attributes = [], bool $photo = true, bool $video = false): WebsitePortfolioEvent
    {
        $post = WebsitePortfolioEvent::forceCreate(array_replace(['title' => 'Celebración autorizada', 'slug' => Str::random(16), 'description' => 'Descripción pública del espectáculo', 'status' => 'published', 'performed_on' => '2025-12-10', 'category' => 'Espectáculos', 'event_type_id' => $this->type->id, 'updated_by' => $this->actor->id], $attributes));
        if ($photo) {
            $post->media()->create(['admin_media_id' => $this->image['id'], 'alt' => 'Luz dorada sobre el escenario', 'is_cover' => true, 'is_public' => true]);
        }
        if ($video) {
            $post->media()->create(['video_url' => 'https://youtu.be/abcdefghijk', 'alt' => 'Espectáculo en video', 'is_public' => true]);
        }

        return $post;
    }

    public function test_photo_video_and_mixed_publications_are_indexable_and_filter_without_reloading(): void
    {
        $photo = $this->publication(['title' => 'Solo fotografía']);
        $video = $this->publication(['title' => 'Solo video'], false, true);
        $mixed = $this->publication(['title' => 'Foto y video'], true, true);
        $this->get('/galeria')->assertOk()->assertSee('Momentos que se convierten en recuerdos')->assertSee('Solo fotografía')->assertSee('Solo video')->assertSee('Foto y video')->assertSee('data-portfolio-open', false)->assertSee('media-video-hosts', false)->assertDontSee('<iframe', false)->assertDontSee('<video', false);
        $all = $this->getJson('/galeria')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(3, $all->json('total'));
        $photos = $this->getJson('/galeria?kind=photo')->assertOk()->assertJsonPath('total', 2);
        $this->assertStringNotContainsString('Solo video', $photos->json('html'));
        $videos = $this->getJson('/galeria?kind=video')->assertOk()->assertJsonPath('total', 2);
        $this->assertStringNotContainsString('Solo fotografía', $videos->json('html'));
        $this->getJson(route('organizer.portfolio', [$mixed, $mixed->slug]))->assertOk()->assertJsonPath('event.has_video', true)->assertJsonCount(2, 'event.media')->assertJsonPath('event.organizer_url', route('organizer.form', ['similar' => $mixed->id]));
        $this->assertNotSame($photo->id, $video->id);
    }

    public function test_dynamic_filters_combine_and_keep_their_parameters_on_pagination(): void
    {
        $other = EventType::forceCreate(['name' => 'Festividades', 'description' => 'Celebración']);
        EventType::forceCreate(['name' => 'Tipo sin publicaciones', 'description' => 'Privado']);
        for ($i = 0; $i < 13; $i++) {
            $this->publication(['featured' => true, 'category' => 'Dorado', 'title' => 'Dorado '.$i], true, true);
        }
        $this->publication(['title' => 'Otra fecha', 'event_type_id' => $other->id, 'performed_on' => '2024-01-01']);
        $url = '/galeria?'.http_build_query(['event_type_id' => $this->type->id, 'year' => 2025, 'category' => 'Dorado', 'featured' => 1, 'kind' => 'video']);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('total', 13);
        $this->assertStringContainsString('kind=video', $response->json('html'));
        $this->assertStringContainsString('year=2025', $response->json('html'));
        $this->getJson($url.'&page=2')->assertOk()->assertSee('Dorado');
        $this->get('/galeria')->assertOk()->assertSee('Festividades')->assertSee('Dorado')->assertDontSee('Tipo sin publicaciones');
        $this->getJson('/galeria?year=2024')->assertJsonPath('total', 1);
        $this->getJson('/galeria?featured=1')->assertJsonPath('total', 13);
        $this->getJson('/galeria?event_type_id='.$other->id)->assertJsonPath('total', 1);
    }

    public function test_empty_gallery_and_unmatched_filters_have_distinct_states(): void
    {
        $this->publication(['status' => 'draft', 'title' => 'Borrador confidencial']);
        $this->get('/galeria')->assertOk()->assertSee('Próximamente, más momentos espectaculares')->assertSee('Descubrir experiencias')->assertDontSee('data-portfolio-filters', false)->assertDontSee('Borrador confidencial');
        $this->publication();
        $this->get('/galeria?year=1901')->assertOk()->assertSee('No encontramos publicaciones con estos filtros')->assertSee('Limpiar filtros')->assertDontSee('Próximamente, más momentos espectaculares');
    }

    public function test_public_projection_and_direct_media_exclude_private_and_withdrawn_content(): void
    {
        $post = $this->publication();
        $private = $post->media()->create(['admin_media_id' => $this->image['id'], 'alt' => 'Fotografía confidencial', 'is_public' => false]);
        $hidden = $this->publication(['status' => 'hidden', 'title' => 'Publicación retirada']);
        $this->publication(['title' => 'Sin medios autorizados'])->media()->update(['is_public' => false]);
        $this->get('/galeria')->assertOk()->assertDontSee('Fotografía confidencial')->assertDontSee('Publicación retirada')->assertDontSee('Sin medios autorizados');
        $response = $this->getJson(route('organizer.portfolio', [$post, $post->slug]))->assertOk()->assertJsonCount(1, 'event.media');
        $this->assertArrayNotHasKey('event_id', $response->json('event'));
        $this->assertArrayNotHasKey('updated_by', $response->json('event'));
        $this->get(route('organizer.media', $private))->assertNotFound();
        $this->getJson(route('organizer.portfolio', [$hidden, $hidden->slug]))->assertNotFound();
        $post->update(['status' => 'hidden']);
        $this->getJson(route('organizer.portfolio', [$post, $post->slug]))->assertNotFound();
        $this->get('/organiza-tu-evento?similar='.$post->id)->assertNotFound();
    }

    public function test_uploaded_video_has_a_portfolio_authorization_boundary_and_supports_ranges(): void
    {
        $post = $this->publication();
        $asset = WebsiteMediaAsset::forceCreate(['id' => (string) Str::uuid(), 'origin_hash' => hash('sha256', 'gallery-video'), 'title' => 'Video autorizado', 'mime' => 'video/mp4', 'path' => 'website-media/qa.mp4', 'rights_confirmed_at' => now(), 'created_by' => $this->actor->id]);
        Storage::disk('local')->put($asset->path, 'synthetic-video-bytes');
        $media = $post->media()->create(['media_asset_id' => $asset->id, 'alt' => 'Video autorizado', 'is_public' => true]);
        $url = route('organizer.portfolio.video', $media);
        $this->getJson(route('organizer.portfolio', [$post, $post->slug]))->assertOk()->assertJsonPath('event.media.1.video.embed', $url);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->withHeader('Range', 'bytes=0-4')->get($url)->assertStatus(206);
        $this->flushHeaders();
        $media->update(['is_public' => false]);
        $this->get($url)->assertNotFound();
        $media->update(['is_public' => true]);
        $asset->update(['archived_at' => now()]);
        $this->get($url)->assertNotFound();
        $this->getJson(route('organizer.portfolio', [$post, $post->slug]))->assertJsonPath('event.media.1.video', null);
        $asset->update(['archived_at' => null, 'rights_confirmed_at' => null]);
        $this->get($url)->assertNotFound();
        $asset->update(['rights_confirmed_at' => now()]);
        $post->update(['status' => 'hidden']);
        $this->get($url)->assertNotFound();
    }

    public function test_gallery_reference_prefills_only_a_single_known_public_experience(): void
    {
        $package = Package::forceCreate(['name' => 'Composición privada', 'price' => '800.00']);
        $profile = WebsiteCommercialProfile::forceCreate(['package_id' => $package->id, 'name' => 'Experiencia publicada', 'slug' => 'experiencia-publicada', 'status' => 'published', 'updated_by' => $this->actor->id]);
        $event = Event::forceCreate(['package_id' => $package->id, 'date' => '2025-12-10', 'event_date' => '2025-12-10', 'phone' => '3120009101', 'client_name' => 'Cliente confidencial', 'event_address' => 'Domicilio confidencial']);
        $post = $this->publication(['event_id' => $event->id]);
        $this->get('/organiza-tu-evento?similar='.$post->id)->assertOk()->assertViewHas('similar', fn ($similar) => $similar['id'] === $post->id)->assertViewHas('selectedPackage', fn ($p) => $p['package_id'] === $package->id)->assertViewHas('prefill', fn ($p) => $p['event_type_id'] === $this->type->id && $p['experience'] === 'packages')->assertDontSee('Cliente confidencial')->assertDontSee('Domicilio confidencial');
        $profile->update(['status' => 'hidden']);
        $this->get('/organiza-tu-evento?similar='.$post->id)->assertOk()->assertViewHas('selectedPackage', null)->assertViewHas('prefill', fn ($p) => $p['experience'] === 'custom');
        $profile->update(['status' => 'published']);
        $second = Package::forceCreate(['name' => 'Otro paquete', 'price' => '900.00']);
        $event->packages()->attach($second->id, ['quantity' => 1, 'price' => '900.00']);
        $this->get('/organiza-tu-evento?similar='.$post->id)->assertOk()->assertViewHas('selectedPackage', null);
        $this->get('/organiza-tu-evento?similar='.$post->id.'&experience=budget')->assertOk()->assertViewHas('selectedPackage', null)->assertViewHas('prefill', fn ($p) => $p['experience'] === 'budget');
        $this->assertSame(0, DB::table('website_event_requests')->count());
    }

    public function test_inputs_are_validated_and_titles_are_escaped_in_html_and_structured_data(): void
    {
        foreach (['kind=script', 'year=2201', 'page=0', 'featured=maybe', 'event_type_id[]=1'] as $query) {
            $this->getJson('/galeria?'.$query)->assertUnprocessable();
        }
        $post = $this->publication(['title' => '</script><script>alert(1)</script>']);
        $this->get('/galeria')->assertOk()->assertDontSee('</script><script>alert(1)</script>', false);
        $this->get(route('organizer.portfolio', [$post, $post->slug]))->assertOk()->assertSee('ImageObject')->assertDontSee('</script><script>alert(1)</script>', false);
        $this->get(route('organizer.portfolio', [$post, 'old-slug']))->assertRedirect(route('organizer.portfolio', [$post, $post->slug]));
    }
}
