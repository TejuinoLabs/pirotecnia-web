<?php

namespace Tests\Feature\Website;

use App\Models\EventType;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Website\Organizer\CommercialContent;
use App\Services\Website\Organizer\OrganizerConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PackageShowcaseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'admin')->value('id'), 'phone' => '3125550012']);
        $this->type = EventType::forceCreate(['name' => 'Celebración administrable', 'description' => 'Tipo de prueba']);
        Storage::fake('local');
        $this->actingAs($this->admin);
    }

    private function body(array $extra = []): array
    {
        return array_replace(['revision' => 0, 'name' => 'Experiencia autorizada', 'summary' => 'Descripción comercial pública', 'description' => 'Descripción completa autorizada', 'features' => ['Servicio comercial publicado'], 'price' => '1250.50', 'show_price' => true, 'featured' => false, 'sort_order' => 0, 'status' => 'published', 'rights_confirmed' => true, 'event_type_ids' => [$this->type->id]], $extra);
    }

    private function profile(array $extra = []): WebsiteCommercialProfile
    {
        $package = Package::create(['name' => 'Nombre operativo reservado', 'price' => '9876.54']);

        return app(CommercialContent::class)->saveProfile($this->admin, 'package', $package->id, $this->body($extra), [UploadedFile::fake()->image('imagen.jpg', 50, 40)]);
    }

    public function test_public_listing_filters_dynamic_types_and_never_projects_operational_information(): void
    {
        $a = $this->profile();
        $other = EventType::forceCreate(['name' => 'Otro tipo del catálogo', 'description' => 'Prueba']);
        $b = $this->profile(['name' => 'Otra experiencia', 'event_type_ids' => [$other->id]]);
        $this->profile(['name' => 'Borrador privado', 'status' => 'draft']);
        $r = $this->get('/paquetes')->assertOk()->assertSee('Un espectáculo para cada celebración')->assertSee('Celebración administrable')->assertSee('Otra experiencia')->assertDontSee('Borrador privado')->assertDontSee('Nombre operativo reservado')->assertDontSee('9876.54');
        $this->getJson('/paquetes?event_type_id='.$this->type->id)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $a->id)->assertDontSee('9876.54')->assertDontSee('product_cost');
        $this->getJson('/paquetes')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/paquetes?event_type_id=999999')->assertUnprocessable();
    }

    public function test_empty_state_has_personalized_cta_and_no_unusable_filters_or_comparison(): void
    {
        $this->profile(['status' => 'draft']);
        $this->get('/paquetes')->assertOk()->assertSee('Hagamos realidad tu celebración')->assertSee('Solicitar propuesta personalizada')->assertDontSee('data-experience-filters', false)->assertDontSee('name="compare[]"', false)->assertDontSee('No hay paquetes publicados')->assertDontSee('Selecciona hasta tres');
    }

    public function test_filtered_empty_is_distinct_from_global_empty_and_retains_category(): void
    {
        $this->profile();
        $other = EventType::forceCreate(['name' => 'Tipo sin resultados', 'description' => 'Prueba']);
        $r = $this->get('/paquetes?event_type_id='.$other->id)->assertOk()->assertSee('Diseñemos una experiencia para tu evento')->assertSee('Explorar todos los paquetes')->assertDontSee('Hagamos realidad tu celebración');
        $this->getJson('/paquetes?event_type_id='.$other->id)->assertOk()->assertJsonPath('total', 0)->assertJsonPath('has_packages', true);
    }

    public function test_public_prices_support_explicit_modes_and_never_emit_zero_or_hidden_values(): void
    {
        foreach (['fixed', 'from', 'quote', 'hidden'] as $mode) {
            $p = $this->profile(['price_mode' => $mode]);
            $r = $this->getJson('/paquetes?compare[]='.$p->id)->assertOk();
            $data = collect($r->json('items'))->firstWhere('id', $p->id);
            $this->assertSame($mode, $data['price']['mode']);
            if (in_array($mode, ['fixed', 'from'])) {
                $this->assertSame(125050, $data['price_cents']);
                $this->assertSame(($mode === 'from' ? 'Desde ' : '').'$1250.50 MXN', $data['price']['label']);
            } else {
                $this->assertNull($data['price_cents']);
                $this->assertNull($data['price']['amount_cents']);
            }
        }
        $p = $this->profile(['price' => '0.00']);
        $response = $this->get(route('organizer.package', ['profile' => $p, 'slug' => $p->slug]))->assertOk()->assertDontSee('$0.00');
        $this->assertSame('quote', app(CommercialContent::class)->publicProfile($p)['price']['mode']);
    }

    public function test_comparison_validates_limit_and_drops_withdrawn_or_non_package_profiles(): void
    {
        $profiles = collect(range(1, 4))->map(fn ($i) => $this->profile(['name' => 'Experiencia '.$i]));
        $query = http_build_query(['compare' => $profiles->take(3)->pluck('id')->all()]);
        $this->get('/paquetes?'.$query)->assertOk()->assertSee('Compara tus experiencias')->assertSee('Características y servicios incluidos', false);
        $this->getJson('/paquetes?'.http_build_query(['compare' => $profiles->pluck('id')->all()]))->assertUnprocessable();
        $this->getJson('/paquetes?compare[]='.$profiles[0]->id.'&compare[]='.$profiles[0]->id)->assertUnprocessable();
        $profiles[1]->update(['status' => 'hidden']);
        $this->getJson('/paquetes?'.$query)->assertOk()->assertJsonCount(2, 'comparison')->assertJsonPath('unavailable_count', 1)->assertDontSee('Experiencia 2');
    }

    public function test_detail_has_seo_related_photos_video_and_preserves_operational_package_selection(): void
    {
        $p = $this->profile(['video_url' => 'https://youtu.be/abcdefghijk', 'commercial_terms' => 'Condición pública autorizada']);
        $p = app(CommercialContent::class)->saveProfile($this->admin, 'package', $p->package_id, $this->body(['revision' => 1, 'video_url' => 'https://youtu.be/abcdefghijk', 'commercial_terms' => 'Condición pública autorizada']), [UploadedFile::fake()->image('galeria.jpg', 60, 40)]);
        $other = $this->profile(['name' => 'Experiencia relacionada']);
        $hidden = $this->profile(['name' => 'Experiencia no publicada', 'status' => 'draft']);
        $r = $this->get(route('organizer.package', ['profile' => $p, 'slug' => $p->slug]))->assertOk()->assertSee('Condición pública autorizada')->assertSee('Conoce más de la experiencia')->assertSee('data-org-lightbox', false)->assertSee('Experiencia relacionada')->assertSee('Celebración administrable')->assertSee('og:image', false)->assertSee('schema.org')->assertSee('data-experience-video', false)->assertDontSee('<iframe', false)->assertDontSee('Experiencia no publicada');
        $r->assertSee(route('organizer.form', ['package' => $p->package_id]), false)->assertSee('Personalizar mi evento');
        $this->get('/organiza-tu-evento?package='.$p->package_id)->assertOk()->assertSee('name="organizer[package_id]" value="'.$p->package_id.'"', false);
        $this->get('/organiza-tu-evento?experience=custom&event_type_id='.$this->type->id)->assertOk()->assertSee('value="custom" required checked', false);
        $this->get('/paquetes/'.$p->id.'/nombre-anterior')->assertStatus(301)->assertRedirect(route('organizer.package', ['profile' => $p, 'slug' => $p->slug]));
        $this->get('/sitemap.xml')->assertOk()->assertSee('/paquetes/'.$p->id.'/'.$p->slug)->assertDontSee('/paquetes/'.$hidden->id.'/'.$hidden->slug);
    }

    public function test_withdrawal_revokes_detail_media_and_header_without_exposing_draft_names(): void
    {
        $p = $this->profile();
        $media = $p->media->first();
        $this->get(route('organizer.media', ['media' => $media]))->assertOk()->assertHeader('Cache-Control', 'no-cache, public');
        $p->update(['status' => 'hidden']);
        $this->get(route('organizer.package', ['profile' => $p, 'slug' => $p->slug]))->assertNotFound()->assertSee('Sigamos imaginando tu celebración')->assertDontSee('Experiencia autorizada')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get(route('organizer.media', ['media' => $media]))->assertNotFound();
        $this->get('/organiza-tu-evento?package='.$p->package_id)->assertNotFound();
    }

    public function test_admin_controls_price_mode_and_conditions_without_changing_operational_package(): void
    {
        $p = $this->profile();
        $this->actingAs($this->admin)->get(route('organizer.admin.profile', ['kind' => 'package', 'subject' => $p->package_id]))->assertOk()->assertSee('Modalidad del precio público')->assertSee('Condiciones comerciales públicas');
        $body = $this->body(['revision' => 1, 'price_mode' => 'fixed', 'commercial_terms' => 'Condición revisada', 'feature_lines' => 'Servicio autorizado']);
        unset($body['show_price']);
        $this->post(route('organizer.admin.profile.save', ['kind' => 'package', 'subject' => $p->package_id]), $body)->assertRedirect();
        $this->assertSame('fixed', $p->fresh()->price_mode);
        $this->assertSame('Condición revisada', $p->fresh()->commercial_terms);
        $this->assertSame('9876.54', (string) $p->package->price);
        $this->postJson(route('organizer.admin.profile.save', ['kind' => 'package', 'subject' => $p->package_id]), array_replace($body, ['revision' => 2, 'price' => '0']))->assertUnprocessable()->assertJsonValidationErrors('price');
        $role = Role::create(['name' => 'editor-sin-publicar', 'active' => true, 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'website.packages.manage']);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550013']);
        $this->actingAs($user)->postJson(route('organizer.admin.profile.save', ['kind' => 'package', 'subject' => $p->package_id]), array_replace($body, ['revision' => 2]))->assertForbidden();
        $this->assertSame(2, $p->fresh()->revision);
    }

    public function test_header_uses_only_published_approved_media_and_can_be_configured_from_panel(): void
    {
        $p = $this->profile();
        $this->actingAs($this->admin)->get(route('organizer.admin.index', ['tab' => 'configuration']))->assertOk()->assertSee('Portada de paquetes y experiencias')->assertSee($p->name);
        $this->assertSame($p->media->first()->id, (int) basename(app(\App\Services\Website\Organizer\PackageShowcase::class)->header()['image']));
        $other = $this->profile(['name' => 'Portada elegida']);
        $configuration = app(OrganizerConfiguration::class)->read();
        $configuration['revision'] = app(\App\Services\Website\WebsiteSettings::class)->read()['revision'];
        $configuration['packages_header_profile_id'] = $other->id;
        app(OrganizerConfiguration::class)->save($this->admin, $configuration);
        $this->assertSame($other->media->first()->id, (int) basename(app(\App\Services\Website\Organizer\PackageShowcase::class)->header()['image']));
        $other->update(['status' => 'hidden']);
        $this->assertNull(app(\App\Services\Website\Organizer\PackageShowcase::class)->header()['image']);
    }

    public function test_listing_query_count_does_not_grow_per_package(): void
    {
        $this->profile(['video_url' => 'https://youtu.be/abcdefghijk']);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->getJson('/paquetes')->assertOk();
        $one = $queries;
        for ($i = 0; $i < 12; $i++) {
            $this->profile(['name' => 'Experiencia '.$i, 'video_url' => 'https://youtu.be/abcdefghijk']);
        }
        $queries = 0;
        $this->getJson('/paquetes')->assertOk()->assertJsonPath('total', 13);
        $this->assertLessThanOrEqual($one + 3, $queries, 'La consulta no debe cargar relaciones una vez por paquete.');
        $page = $this->getJson('/paquetes?page=2')->assertOk()->assertJsonCount(1, 'items');
        $this->assertStringContainsString('Páginas de experiencias', $page->json('html'));
        $this->assertStringContainsString('Anterior', $page->json('html'));
    }
}
