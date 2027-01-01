<?php

namespace Tests\Feature\Website;

use App\Models\EventType;
use App\Models\Package;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Models\WebsiteEventRequest;
use App\Services\Website\Organizer\CommercialContent;
use App\Services\Website\Organizer\CommercialQuotation;
use App\Services\Website\Organizer\ConvertCommercialRequest;
use App\Services\Website\Organizer\OrganizerConfiguration;
use App\Services\Website\Organizer\VideoUrl;
use App\Services\Website\WebsiteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommercialOrganizerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Package $package;

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->admin = User::factory()->create(['phone' => '3125550011', 'role_id' => Role::where('name', 'admin')->value('id')]);
        $this->package = Package::create(['name' => 'Paquete operativo privado', 'price' => '956.78']);
        $this->type = new EventType;
        $this->type->forceFill(['name' => 'Boda', 'description' => 'Boda'])->save();
        Bus::fake();
        Storage::fake('local');
    }

    private function content(array $extra = []): array
    {
        return array_replace(['revision' => 0, 'name' => 'Celebración de luz', 'summary' => 'Descripción pública autorizada', 'description' => 'Experiencia comercial', 'features' => ['Colores a elegir'], 'price' => '1000.05', 'show_price' => true, 'featured' => false, 'sort_order' => 0, 'status' => 'draft', 'event_type_ids' => [$this->type->id]], $extra);
    }

    private function profile(array $extra = []): WebsiteCommercialProfile
    {
        $this->actingAs($this->admin);

        return app(CommercialContent::class)->saveProfile($this->admin, 'package', $this->package->id, $this->content($extra), [UploadedFile::fake()->image('foto.jpg', 40, 40)]);
    }

    private function payload(): array
    {
        return ['request_id' => (string) Str::uuid(), 'name' => 'Persona privada', 'phone' => '3125550000', 'email' => null, 'requested_date' => now('America/Mexico_City')->addDays(30)->toDateString(), 'state' => 'Colima', 'municipality' => 'Colima', 'budget' => '1500.00', 'consent' => '1', 'organizer' => ['event_type_id' => $this->type->id, 'experience' => 'custom', 'preferred_contact' => 'whatsapp', 'colors' => ['Dorado'], 'lower_sound' => true]];
    }

    private function lead(): WebsiteEventRequest
    {
        auth()->forgetGuards();
        $this->postJson('/eventos/solicitar', $this->payload())->assertSuccessful();

        return WebsiteEventRequest::latest('id')->firstOrFail();
    }

    private function quoteInput(WebsiteEventRequest $r): array
    {
        return ['request_id' => (string) Str::uuid(), 'revision' => $r->fresh()->revision, 'description' => 'Propuesta revisada', 'items' => [['description' => 'Servicio profesional', 'amount' => '1000.05'], ['description' => 'Complemento', 'amount' => '10.02']], 'discount' => '0.07', 'travel' => '25.10', 'terms' => 'Revisión profesional previa a la operación.', 'valid_until' => now()->addDays(10)->toDateString()];
    }

    private function reader(array $permissions = ['website.requests.view']): User
    {
        $role = Role::create(['name' => 'lector-'.Str::random(5), 'active' => true, 'permissions_configured' => true]);
        foreach ($permissions as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }

        return User::factory()->create(['phone' => '3125550011', 'role_id' => $role->id]);
    }

    public function test_optional_commercial_extension_preserves_existing_package_and_has_independent_publication(): void
    {
        $profile = $this->profile();
        $this->assertSame('956.78', (string) $this->package->fresh()->price);
        $this->assertSame('Paquete operativo privado', $this->package->fresh()->name);
        $url = route('organizer.package', ['profile' => $profile->id, 'slug' => $profile->slug]);
        $this->get($url)->assertNotFound();
        $this->get(route('organizer.admin.profile.preview', ['profile' => $profile->id]))->assertOk()->assertSee('Celebración de luz')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $profile = app(CommercialContent::class)->saveProfile($this->admin, 'package', $this->package->id, $this->content(['revision' => 1, 'status' => 'published', 'rights_confirmed' => 1]));
        $this->get($url)->assertOk()->assertSee('Celebración de luz')->assertDontSee('956.78')->assertDontSee('Paquete operativo privado');
        $this->get('/')->assertOk()->assertSee('Cada momento merece su propia luz.')->assertSee('Celebración de luz');
        $media = $profile->media()->firstOrFail();
        $this->get(route('organizer.media', ['media' => $media->id]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        app(CommercialContent::class)->saveProfile($this->admin, 'package', $this->package->id, $this->content(['revision' => 2, 'status' => 'hidden']));
        $this->get($url)->assertNotFound();
        $this->get(route('organizer.media', ['media' => $media->id]))->assertNotFound();
    }

    public function test_media_edits_are_scoped_and_removed_images_stop_being_public(): void
    {
        $p = $this->profile(['status' => 'published', 'rights_confirmed' => 1]);
        $media = $p->media()->first();
        app(CommercialContent::class)->saveProfile($this->admin, 'package', $this->package->id, $this->content(['revision' => 1, 'media' => [['id' => $media->id, 'alt' => 'Descripción accesible', 'description' => 'Foto autorizada', 'sort_order' => 3, 'is_cover' => true]]]));
        $this->assertSame('Descripción accesible', $media->fresh()->alt);
        $this->postJson(route('organizer.admin.profile.save', ['kind' => 'package', 'subject' => $this->package->id]), $this->content(['revision' => 2, 'media' => [['id' => 999, 'alt' => 'Fuera de alcance', 'sort_order' => 0, 'is_cover' => true]]]))->assertNotFound();
        $this->assertSame(2, $p->fresh()->revision);
        app(CommercialContent::class)->saveProfile($this->admin, 'package', $this->package->id, $this->content(['revision' => 2, 'media' => [['id' => $media->id, 'alt' => 'Foto', 'sort_order' => 0, 'is_cover' => false, 'remove' => true]]]));
        $this->assertDatabaseMissing('website_commercial_media', ['id' => $media->id]);
        $this->get(route('organizer.media', ['media' => $media->id]))->assertNotFound();
    }

    public function test_video_urls_are_normalized_and_cannot_embed_arbitrary_html_or_domains(): void
    {
        $video = app(VideoUrl::class);
        $this->assertSame('https://www.youtube-nocookie.com/embed/abcdefghijk', $video->normalize('https://youtu.be/abcdefghijk?t=10')['embed']);
        $this->assertSame('vimeo', $video->normalize('https://vimeo.com/12345678')['provider']);
        $this->actingAs($this->admin);
        foreach (['javascript:alert(1)', 'http://youtu.be/abcdefghijk', 'https://youtube.com.evil.test/watch?v=abcdefghijk', 'https://user@youtube.com/watch?v=abcdefghijk', 'https://youtube.com:443/watch?v=abcdefghijk', '<iframe src="https://youtube.com"></iframe>', 'https://127.0.0.1/video.mp4', 'https://youtube.com/watch?v[]=abcdefghijk'] as $url) {
            $this->postJson(route('organizer.admin.video-preview'), ['video_url' => $url])->assertUnprocessable();
        }
    }

    public function test_portfolio_public_projection_has_no_internal_event_or_contact_information(): void
    {
        $this->actingAs($this->admin);
        $p = app(CommercialContent::class)->savePortfolio($this->admin, null, ['revision' => 0, 'title' => 'Boda de luces', 'description' => 'Descripción autorizada', 'event_type_id' => $this->type->id, 'public_location' => 'Colima', 'performed_on' => now()->subDay()->toDateString(), 'featured' => true, 'status' => 'published', 'rights_confirmed' => 1, 'videos' => ['https://vimeo.com/12345678']], [UploadedFile::fake()->image('portada.png', 40, 40)]);
        $this->get('/')->assertOk()->assertSee('Galería destacada')->assertSee('Boda de luces');
        $this->get('/galeria?event_type_id='.$this->type->id)->assertOk()->assertSee('Boda de luces')->assertSee('Incluye video');
        $this->get(route('organizer.portfolio', ['portfolio' => $p->id, 'slug' => $p->slug]))->assertOk()->assertSee('Quiero un evento similar')->assertDontSee('client_name')->assertDontSee('event_id');
        $this->get('/organiza-tu-evento?similar='.$p->id)->assertOk()->assertSee('Boda de luces');
        $p->update(['status' => 'hidden']);
        $this->get('/organiza-tu-evento?similar='.$p->id)->assertNotFound();
        $this->get('/galeria')->assertOk()->assertDontSee('Boda de luces');
    }

    public function test_estimate_uses_server_prices_authorized_services_travel_and_budget_recommendations(): void
    {
        $this->profile(['status' => 'published', 'rights_confirmed' => 1]);
        $settings = app(WebsiteSettings::class)->read();
        DB::table('website_platform_settings')->updateOrInsert(['id' => 1], ['configuration' => json_encode(array_replace($settings['configuration'], ['organizer' => ['travel_rates' => [['state' => 'Colima', 'municipality' => 'Colima', 'price_cents' => 1234]]]])), 'revision' => 1, 'updated_by' => $this->admin->id]);
        $id = DB::table('website_commercial_services')->insertGetId(['name' => 'Servicio autorizado', 'price_cents' => 1101, 'published' => true]);
        $input = $this->payload();
        $input['organizer'] += ['package_id' => $this->package->id, 'service_ids' => [$id], 'price' => 1];
        $this->postJson('/organiza-tu-evento/estimacion', $input)->assertOk()->assertJsonPath('data.known_total_cents', 102340)->assertJsonPath('data.complete', true)->assertJsonPath('data.recommended_packages.0.package_id', $this->package->id);
        WebsiteCommercialProfile::first()->update(['show_price' => false]);
        $this->postJson('/organiza-tu-evento/estimacion', $input)->assertOk()->assertJsonPath('data.known_total_cents', 2335)->assertJsonPath('data.complete', false)->assertJsonPath('data.recommended_packages', []);
        DB::table('website_commercial_services')->where('id', $id)->update(['published' => false]);
        $this->postJson('/organiza-tu-evento/estimacion', $input)->assertUnprocessable();
        $input['organizer']['technical_parameters'] = ['firing' => 'forbidden'];
        $this->postJson('/organiza-tu-evento/estimacion', $input)->assertUnprocessable();
    }

    public function test_guest_submission_without_email_is_encrypted_idempotent_and_does_not_reserve_or_create_event(): void
    {
        $body = $this->payload();
        $this->postJson('/eventos/solicitar', $body)->assertSuccessful();
        $this->postJson('/eventos/solicitar', $body)->assertSuccessful();
        $r = WebsiteEventRequest::firstOrFail();
        $this->assertNull($r->user_id);
        $this->assertNull($r->contact['email']);
        $this->assertSame('Dorado', $r->details['organizer']['colors'][0]);
        $this->assertArrayHasKey('original_estimate', $r->details);
        $this->assertStringNotContainsString('Persona privada', DB::table('website_event_requests')->value('contact'));
        $this->assertStringNotContainsString('Dorado', DB::table('website_event_requests')->value('details'));
        $this->postJson('/eventos/solicitar', array_replace($body, ['name' => 'Otra persona']))->assertConflict();
        $this->postJson('/eventos/solicitar', array_replace($this->payload(), ['consent' => 0]))->assertUnprocessable();
        $this->assertDatabaseCount('website_event_requests', 1);
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('clients', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_read_only_roles_cannot_manage_publish_assign_or_see_private_proposals(): void
    {
        $r = $this->lead();
        $reader = $this->reader();
        $this->actingAs($reader)->get('/panel/organizador?request='.$r->id)->assertOk()->assertSee('Persona privada');
        $this->postJson('/panel/organizador/solicitudes/'.$r->id.'/revision', ['revision' => 1, 'status' => 'reviewing'])->assertForbidden();
        $this->get('/panel/organizador?tab=configuration')->assertForbidden();
        $this->postJson('/panel/organizador/solicitudes/'.$r->id.'/cotizacion', $this->quoteInput($r))->assertForbidden();
        $this->postJson('/panel/organizador/solicitudes/'.$r->id.'/convertir', ['revision' => 1, 'package_id' => $this->package->id])->assertForbidden();
    }

    public function test_inbox_search_transitions_notes_and_stale_revisions(): void
    {
        $r = $this->lead();
        $this->actingAs($this->admin);
        foreach (['Persona', '3125550000', 'EVT-'.$r->id] as $q) {
            $this->get('/panel/organizador?q='.urlencode($q))->assertOk()->assertSee('Persona privada');
        }
        $this->postJson('/panel/organizador/solicitudes/'.$r->id.'/revision', ['revision' => 1, 'status' => 'converted'])->assertUnprocessable();
        $this->post('/panel/organizador/solicitudes/'.$r->id.'/revision', ['revision' => 1, 'status' => 'reviewing', 'assigned_to' => $this->admin->id, 'comment' => 'Nota interna confidencial'])->assertRedirect();
        $this->assertSame('reviewing', $r->fresh()->status);
        $this->assertStringNotContainsString('Nota interna confidencial', DB::table('website_request_history')->where('action', 'commercial_review')->value('details') ?? '');
        $this->postJson('/panel/organizador/solicitudes/'.$r->id.'/revision', ['revision' => 1, 'status' => 'cancelled'])->assertConflict();
        $this->get('/panel/organizador?request='.$r->id)->assertOk()->assertSee('Nota interna confidencial');
    }

    public function test_quote_versions_exact_money_signed_pdf_expiration_and_acceptance_are_safe(): void
    {
        $r = $this->lead();
        $this->actingAs($this->admin);
        $service = app(CommercialQuotation::class);
        $input = $this->quoteInput($r);
        $v1 = $service->publish($this->admin, $r->id, $input);
        $this->assertSame(103510, $v1->snapshot['total_cents']);
        $this->assertSame($v1->id, $service->publish($this->admin, $r->id, $input)->id);
        $v2 = $service->publish($this->admin, $r->id, $this->quoteInput($r));
        $this->assertSame(2, $v2->number);
        $this->assertDatabaseCount('website_quotation_versions', 2);
        $this->assertStringNotContainsString('Persona privada', DB::table('website_quotation_versions')->value('snapshot'));
        $this->get('/propuesta-comercial/'.$v2->uuid)->assertForbidden();
        $link = $service->link($v2);
        $this->get($link)->assertOk()->assertSee('Persona privada')->assertSee('Aceptar propuesta')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $pdf = URL::temporarySignedRoute('organizer.quote', now()->addHour(), ['version' => $v2->uuid, 'pdf' => 1]);
        $this->get($pdf)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($link.'&pdf=1')->assertForbidden();
        $answer = ['uuid' => (string) Str::uuid(), 'decision' => 'accepted', 'consent' => 1];
        $this->postJson($service->link($v1), $answer)->assertConflict();
        $this->post($link, $answer)->assertRedirect($link);
        $this->post($link, $answer)->assertRedirect($link);
        $this->assertSame('quotation_accepted', $r->fresh()->status);
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('website_customer_actions', 1);
        $this->get(URL::temporarySignedRoute('organizer.quote', now()->subSecond(), ['version' => $v2->uuid]))->assertForbidden();
    }

    public function test_discount_requires_distinct_permission_and_conversion_reuses_client_and_is_idempotent(): void
    {
        $r = $this->lead();
        $staff = $this->reader(['website.requests.view', 'website.quotes.manage']);
        $this->actingAs($staff)->postJson('/panel/organizador/solicitudes/'.$r->id.'/cotizacion', $this->quoteInput($r))->assertForbidden();
        $this->actingAs($this->admin);
        $q = app(CommercialQuotation::class);
        $v = $q->publish($this->admin, $r->id, $this->quoteInput($r));
        $this->postJson('/panel/organizador/solicitudes/'.$r->id.'/convertir', ['revision' => $r->fresh()->revision, 'package_id' => $this->package->id])->assertConflict();
        $q->respond($v, ['uuid' => (string) Str::uuid(), 'decision' => 'accepted', 'consent' => 1], null, true);
        $client = DB::table('clients')->insertGetId(['name' => 'Cliente ya registrado', 'phone' => '+52 312 555 0000', 'email' => 'existente@example.test', 'active' => true]);
        $input = ['revision' => $r->fresh()->revision, 'package_id' => $this->package->id];
        $event = app(ConvertCommercialRequest::class)->convert($this->admin, $r->id, $input);
        $this->assertSame($event->id, app(ConvertCommercialRequest::class)->convert($this->admin, $r->id, $input)->id);
        $this->assertSame($client, $r->fresh()->client_id);
        $this->assertSame('converted', $r->fresh()->status);
        $this->assertSame('pending', $event->status);
        $this->assertSame('1035.10', (string) $event->price);
        $this->assertDatabaseCount('events', 1);
        $this->assertDatabaseCount('clients', 1);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('website_event_access', 0);
    }

    public function test_all_admin_screens_and_public_pages_render_and_configuration_uses_typed_travel_rates(): void
    {
        $this->actingAs($this->admin);
        foreach (['/panel/organizador', '/panel/organizador?tab=packages', '/panel/organizador?tab=portfolio', '/panel/organizador?tab=configuration', '/panel/organizador/portafolio/nuevo', '/panel/organizador/contenido/package/'.$this->package->id] as $url) {
            $this->get($url)->assertOk();
        }
        $c = app(OrganizerConfiguration::class)->read();
        $this->post('/panel/organizador/configuracion', ['revision' => 0, 'quote_valid_days' => 15, 'intro' => $c['intro'], 'terms' => $c['terms'], 'travel_rates' => [['state' => 'Colima', 'municipality' => 'Colima', 'price' => '10.05'], ['state' => null, 'municipality' => null, 'price' => null]], 'portfolio_categories_lines' => 'Bodas', 'visual_categories_lines' => 'Luz', 'video_hosts_lines' => 'media.example.test'])->assertRedirect();
        $this->assertSame(1005, app(OrganizerConfiguration::class)->read()['travel_rates'][0]['price_cents']);
        foreach (['/organiza-tu-evento', '/eventos/solicitar', '/paquetes', '/galeria', '/disponibilidad'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_browser_wizard_markup_and_catalog_seeder_are_repeatable(): void
    {
        $this->seed(\Database\Seeders\OrganizerEventTypesSeeder::class);
        $count = EventType::count();
        $this->seed(\Database\Seeders\OrganizerEventTypesSeeder::class);
        $this->assertSame($count, EventType::count());
        $this->assertSame(10, $count);
        $this->profile(['status' => 'published', 'rights_confirmed' => 1]);
        auth()->forgetGuards();
        $response = $this->get('/organiza-tu-evento')->assertOk()->assertSee('¿Qué vamos a celebrar?')->assertSee('Paso 1 de 5')->assertSee('Solicitar mi cotización');
        if (getenv('ORGANIZER_BROWSER_MARKUP') === '1') {
            file_put_contents('/private/tmp/organizer-wizard-rendered.html', $response->getContent());
        }
        $r = $this->lead();
        DB::table('website_request_search_terms')->delete();
        $this->artisan('website:organizer-index')->assertSuccessful();
        $terms = DB::table('website_request_search_terms')->count();
        $this->artisan('website:organizer-index')->assertSuccessful();
        $this->assertSame($terms, DB::table('website_request_search_terms')->count());
        $this->assertGreaterThan(0, $terms);
    }

    public function test_product_public_details_require_both_commercial_and_existing_catalog_publication(): void
    {
        $this->actingAs($this->admin);
        $role = DB::table('product_roles')->insertGetId(['name' => 'Mercancía']);
        $product = new Product;
        $product->forceFill(['product_role_id' => $role, 'name' => 'Nombre interno', 'description' => 'Descripción interna privada', 'unit' => 'pz', 'active' => true, 'sale_price' => '567.89', 'is_sellable' => true])->save();
        $profile = app(CommercialContent::class)->saveProfile($this->admin, 'product', $product->id, $this->content(['status' => 'published', 'rights_confirmed' => 1, 'show_price' => false]), [UploadedFile::fake()->image('producto.jpg', 40, 40)]);
        $url = route('organizer.product', ['profile' => $profile->id, 'slug' => $profile->slug]);
        $this->get($url)->assertNotFound();
        DB::table('public_catalog_settings')->updateOrInsert(['id' => 1], ['configuration' => json_encode(['enabled' => true]), 'revision' => 1, 'updated_by' => $this->admin->id]);
        app(\App\Services\PublicCatalog\PublicCatalogService::class)->approveProduct($this->admin, $product->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published']);
        $this->get($url)->assertOk()->assertSee('Celebración de luz')->assertDontSee('Nombre interno')->assertDontSee('567.89')->assertDontSee('1000.05');
        DB::table('public_catalog_entries')->where('product_id', $product->id)->update(['publication_state' => 'unpublished']);
        $this->get($url)->assertNotFound();
        $this->get(route('organizer.media', ['media' => $profile->media()->first()->id]))->assertNotFound();
    }

    public function test_media_validation_rolls_back_rows_and_uploaded_files_and_preserves_video_metadata(): void
    {
        $this->actingAs($this->admin);
        $this->postJson(route('organizer.admin.profile.save', ['kind' => 'package', 'subject' => $this->package->id]), $this->content(['status' => 'published', 'rights_confirmed' => 1]) + ['images' => [UploadedFile::fake()->create('invalid.jpg', 1, 'text/plain')]])->assertUnprocessable();
        $this->assertDatabaseCount('website_commercial_profiles', 0);
        $this->assertDatabaseCount('admin_media', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $p = $this->profile(['status' => 'published', 'rights_confirmed' => 1, 'video_url' => 'https://youtu.be/abcdefghijk']);
        $m = $p->media()->whereNotNull('video_url')->firstOrFail();
        app(CommercialContent::class)->saveProfile($this->admin, 'package', $this->package->id, $this->content(['revision' => 1, 'video_url' => 'https://youtu.be/abcdefghijk', 'media' => [['id' => $m->id, 'alt' => 'Video accesible', 'description' => 'Video de referencia comercial', 'sort_order' => 2, 'is_cover' => true]]]));
        $this->assertSame('Video accesible', $m->fresh()->alt);
        $this->assertSame(2, $m->fresh()->sort_order);
        $this->assertFalse($m->fresh()->is_cover);
    }

    public function test_original_estimate_does_not_change_when_commercial_prices_change_and_rejection_creates_no_event(): void
    {
        $profile = $this->profile(['status' => 'published', 'rights_confirmed' => 1]);
        auth()->forgetGuards();
        $body = $this->payload();
        $body['organizer']['package_id'] = $this->package->id;
        $this->postJson('/eventos/solicitar', $body)->assertCreated();
        $r = WebsiteEventRequest::latest('id')->firstOrFail();
        $original = $r->details['original_estimate'];
        $profile->update(['price_cents' => 200000]);
        $this->postJson('/eventos/solicitar', $body)->assertCreated();
        $this->assertSame($original, $r->fresh()->details['original_estimate']);
        $this->assertSame(100005, $r->fresh()->estimate_cents);
        $this->actingAs($this->admin);
        $q = app(CommercialQuotation::class);
        $v = $q->publish($this->admin, $r->id, $this->quoteInput($r));
        $answer = ['uuid' => (string) Str::uuid(), 'decision' => 'rejected', 'consent' => 1];
        $this->post($q->link($v), $answer)->assertRedirect();
        $this->assertSame('rejected', $r->fresh()->status);
        $this->postJson('/panel/organizador/solicitudes/'.$r->id.'/convertir', ['revision' => $r->fresh()->revision, 'package_id' => $this->package->id])->assertConflict();
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_unreadable_historical_ciphertext_is_preserved_without_blocking_the_inbox(): void
    {
        $r = $this->lead();
        DB::table('website_event_requests')->where('id', $r->id)->update(['contact' => 'ciphertext-from-a-different-key']);
        $this->actingAs($this->admin)->get('/panel/organizador?request='.$r->id)->assertOk()->assertSee('Datos cifrados no disponibles')->assertSee('Revisa las claves de cifrado históricas');
        $this->artisan('website:organizer-index')->assertFailed();
        $this->assertSame('ciphertext-from-a-different-key', DB::table('website_event_requests')->where('id', $r->id)->value('contact'));
    }
}
