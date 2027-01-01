<?php

namespace Tests\Feature\Website;

use App\Models\Event;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteContent;
use App\Models\WebsiteEventRequest;
use App\Services\Website\CorporateWebsiteSeed;
use App\Services\Website\PublicWebsiteService;
use App\Services\Website\WebsiteContentService;
use App\Services\Website\WebsitePlatformService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsitePlatformTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->admin = User::factory()->create(['phone' => '3125550011', 'role_id' => Role::where('name', 'admin')->value('id')]);
        $role = Role::create(['name' => 'portal_test', 'active' => true, 'permissions_configured' => true]);
        $this->customer = User::factory()->create(['phone' => '3125550022', 'role_id' => $role->id]);
        $this->client = DB::table('clients')->insertGetId(['name' => 'Cliente privado', 'phone' => '3125550001', 'email' => 'privado@example.test', 'active' => true]);
    }

    private function payload(): array
    {
        return ['request_id' => (string) Str::uuid(), 'name' => 'Persona privada', 'phone' => '3125550000', 'email' => 'persona@example.test', 'requested_date' => now('America/Mexico_City')->addDays(10)->toDateString(), 'state' => 'Colima', 'municipality' => 'Colima', 'occasion' => 'Celebración', 'notes' => 'Domicilio privado de prueba', 'consent' => '1'];
    }

    private function event(): Event
    {
        $package = Package::create(['name' => 'Paquete existente', 'price' => 1000]);
        $event = new Event;
        $event->forceFill(['package_id' => $package->id, 'date' => now()->toDateString(), 'phone' => '3125550000', 'client_name' => 'Persona privada', 'event_address' => 'Lugar privado autorizado', 'event_date' => now()->addDays(10), 'status' => 'confirmed'])->save();

        return $event;
    }

    public function test_request_is_idempotent_encrypted_and_does_not_create_business_records(): void
    {
        $body = $this->payload();
        $response = $this->post('/eventos/solicitar', $body)->assertRedirect();
        $replay = $this->post('/eventos/solicitar', $body)->assertRedirect();
        $this->get($replay->headers->get('Location'))->assertOk()->assertSee('EVT-000001');
        $this->assertDatabaseCount('website_event_requests', 1);
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('clients', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertStringNotContainsString($body['name'], DB::table('website_event_requests')->value('contact'));
        $this->assertSame($body['name'], WebsiteEventRequest::first()->contact['name']);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Solicitud recibida')->assertDontSee($body['name'])->assertDontSee($body['phone'])->assertDontSee($body['notes'])->assertHeader('Referrer-Policy', 'no-referrer');
        $this->post('/eventos/solicitar', array_replace($body, ['occasion' => 'Otra ocasión']))->assertConflict();
        $this->assertSame(1, DB::table('website_daily_metrics')->where('metric', 'event_requests')->value('count'));
    }

    public function test_request_requires_consent_and_rejects_past_dates_and_honeypot(): void
    {
        $body = $this->payload();
        unset($body['consent']);
        $this->postJson('/eventos/solicitar', $body)->assertUnprocessable();
        $this->postJson('/eventos/solicitar', $this->payload() + ['company_url' => 'spam'])->assertUnprocessable();
        $this->postJson('/eventos/solicitar', array_replace($this->payload(), ['requested_date' => '2007-01-01']))->assertUnprocessable();
        $this->assertDatabaseCount('website_event_requests', 0);
    }

    public function test_admin_revises_request_with_conflict_control_without_changing_event(): void
    {
        $this->post('/eventos/solicitar', $this->payload())->assertRedirect();
        $record = WebsiteEventRequest::firstOrFail();
        $event = $this->event();
        $this->actingAs($this->customer)->post('/panel/website/solicitudes/'.$record->id, ['revision' => 1, 'status' => 'reviewing'])->assertForbidden();
        $this->actingAs($this->admin)->post('/panel/website/solicitudes/'.$record->id, ['revision' => 1, 'status' => 'linked', 'client_id' => $this->client, 'event_id' => $event->id])->assertRedirect();
        $this->post('/panel/website/solicitudes/'.$record->id, ['revision' => 1, 'status' => 'closed'])->assertConflict();
        $this->assertSame('confirmed', $event->fresh()->status);
        $this->get(app(WebsitePlatformService::class)->trackingUrl($record->fresh()))->assertOk()->assertSee('Confirmado')->assertDontSee($event->event_address);
        $this->assertDatabaseCount('website_event_access', 0);
        $this->assertDatabaseHas('inventory_audits', ['action' => 'website.event_request.review']);
    }

    public function test_portal_requires_explicit_links_and_revocation_applies_immediately(): void
    {
        $event = $this->event();
        $service = app(WebsitePlatformService::class);
        $this->get('/mi-cuenta')->assertRedirect('/login');
        $this->actingAs($this->customer)->get('/mi-cuenta')->assertOk()->assertDontSee('Lugar privado autorizado');
        $this->get('/mi-cuenta/eventos/'.$event->id)->assertNotFound();
        $this->get('/mi-cuenta/eventos/'.$event->id.'/contrato')->assertNotFound();
        $service->setCustomerAccess($this->admin, ['user_id' => $this->customer->id, 'client_id' => $this->client]);
        $this->get('/mi-cuenta/eventos/'.$event->id)->assertNotFound();
        $service->setEventAccess($this->admin, ['client_id' => $this->client, 'event_id' => $event->id, 'grant' => true]);
        $this->get('/mi-cuenta/eventos/'.$event->id)->assertOk()->assertSee('Lugar privado autorizado')->assertDontSee('3125550000')->assertSee('Consultar contrato PDF');
        $this->get('/mi-cuenta')->assertOk()->assertSee('Evento #'.$event->id);
        $service->setCustomerAccess($this->admin, ['user_id' => $this->customer->id, 'client_id' => null]);
        $this->get('/mi-cuenta/eventos/'.$event->id)->assertNotFound();
        $this->assertDatabaseCount('events', 1);
    }

    public function test_public_calendar_only_exposes_reviewed_availability(): void
    {
        $event = $this->event();
        $date = now('America/Mexico_City')->addDays(2)->toDateString();
        $this->actingAs($this->customer)->post('/panel/website/disponibilidad', ['date' => $date, 'status' => 'available'])->assertForbidden();
        $this->actingAs($this->admin)->post('/panel/website/disponibilidad', ['date' => $date, 'status' => 'limited'])->assertRedirect();
        $this->get('/disponibilidad?month='.substr($date, 0, 7))->assertOk()->assertSee('Disponibilidad limitada')->assertSee('Abierto a solicitudes')->assertDontSee($event->client_name)->assertDontSee($event->event_address)->assertDontSee('3125550000');
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->get('/disponibilidad?month=incorrecto')->assertRedirect();
    }

    public function test_calendar_aligns_sunday_months_and_leap_days_without_reserving_dates(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-11 12:00', 'America/Mexico_City'));
        foreach (['2027-08' => [31, 6, 6], '2028-02' => [29, 1, 5]] as $month => [$days, $offset, $weeks]) {
            $response = $this->get('/disponibilidad?month='.$month)->assertOk();
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
            $xpath = new \DOMXPath($dom);
            $this->assertSame(7, $xpath->query('//table[contains(@class,"web-month-table")]/thead/tr/th')->length);
            $this->assertSame($weeks, $xpath->query('//table[contains(@class,"web-month-table")]/tbody/tr')->length);
            $this->assertSame($days, $xpath->query('//td[@data-date]')->length);
            $this->assertSame($offset, $xpath->query('//td[@data-date="'.$month.'-01"]/preceding-sibling::td')->length);
            $this->assertSame($days, $xpath->query('//td[@data-date]/a')->length);
        }
        $this->get('/disponibilidad?month=2026-12')->assertSee('aria-current="date"', false);
        $this->get('/disponibilidad?month=2026-11')->assertDontSee('class="web-month-date" href=', false);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->travelBack();
    }

    public function test_corporate_seed_is_draft_only_repeatable_and_claims_require_evidence(): void
    {
        $seed = app(CorporateWebsiteSeed::class);
        $this->assertSame(28, $seed->run($this->admin));
        $this->assertSame(0, $seed->run($this->admin));
        $this->assertDatabaseCount('website_contents', 28);
        $this->assertSame([], app(PublicWebsiteService::class)->published()['entries']['claims']);
        $this->assertDatabaseHas('website_contents', ['section' => 'claims', 'title' => 'Permiso general 2610', 'status' => 'draft']);
        $content = WebsiteContent::where('section', 'claims')->first();
        $this->actingAs($this->admin)->postJson('/settings/website', $content->only(['id', 'revision', 'section', 'title', 'body', 'payload']) + ['action' => 'approve'])->assertUnprocessable();
        $this->get('/')->assertOk()->assertDontSee('Permiso general 2610');
        $this->assertDatabaseCount('events', 0);
    }

    public function test_metrics_are_aggregate_honor_privacy_headers_and_admin_only(): void
    {
        $this->get('/')->assertOk();
        $this->get('/')->assertOk();
        $this->withHeaders(['DNT' => '1'])->get('/')->assertOk();
        $this->assertSame(2, DB::table('website_daily_metrics')->where('metric', 'page_home')->value('count'));
        $this->assertSame(['id', 'date', 'metric', 'count'], \Illuminate\Support\Facades\Schema::getColumnListing('website_daily_metrics'));
        $this->actingAs($this->customer)->get('/panel/website?tab=analytics')->assertForbidden();
        $this->actingAs($this->admin)->get('/panel/website?tab=analytics')->assertOk()->assertSee('No son visitantes únicos');
    }

    public function test_existing_public_content_survives_additive_corporate_seeding(): void
    {
        $service = app(WebsiteContentService::class);
        $content = $service->save($this->admin, ['section' => 'general', 'revision' => 0, 'action' => 'draft', 'payload' => ['about_title' => 'Título editado', 'about_body' => 'Texto editado']]);
        $content = $service->save($this->admin, $content->only(['id', 'revision', 'section', 'payload']) + ['action' => 'approve']);
        $content = $service->save($this->admin, $content->only(['id', 'revision', 'section', 'payload']) + ['action' => 'publish']);
        $published = $content->published_version_id;
        app(CorporateWebsiteSeed::class)->run($this->admin);
        $this->assertSame($published, $content->fresh()->published_version_id);
        $this->assertSame('Texto editado', $content->fresh()->payload['about_body']);
        $this->assertStringContainsString('2007', $content->fresh()->payload['history']);
        $this->assertSame('Texto editado', app(PublicWebsiteService::class)->published()['settings']['about_body']);
        $this->assertArrayNotHasKey('history', app(PublicWebsiteService::class)->published()['settings']);
    }

    public function test_hours_without_business_days_cannot_be_published(): void
    {
        app(CorporateWebsiteSeed::class)->run($this->admin);
        $hours = WebsiteContent::where('section', 'hours')->firstOrFail();
        $this->actingAs($this->admin)->postJson('/settings/website', $hours->only(['id', 'revision', 'section', 'title', 'body', 'payload']) + ['action' => 'approve'])->assertUnprocessable()->assertJsonValidationErrors('payload.days');
        $this->get('/')->assertOk()->assertDontSee('Horario habitual');
    }

    public function test_other_clients_and_inactive_accounts_cannot_access_an_authorized_event(): void
    {
        $event = $this->event();
        $other = User::factory()->create(['role_id' => $this->customer->role_id, 'phone' => '3125550099']);
        $service = app(WebsitePlatformService::class);
        $service->setCustomerAccess($this->admin, ['user_id' => $this->customer->id, 'client_id' => $this->client]);
        $service->setEventAccess($this->admin, ['client_id' => $this->client, 'event_id' => $event->id, 'grant' => true]);
        $this->actingAs($other)->get('/mi-cuenta/eventos/'.$event->id)->assertNotFound();
        $this->actingAs($this->customer)->post('/panel/website/clientes', ['user_id' => $other->id, 'client_id' => $this->client])->assertForbidden();
        $this->post('/panel/website/eventos', ['event_id' => $event->id, 'client_id' => $this->client, 'grant' => true])->assertForbidden();
        DB::table('users')->where('id', $this->customer->id)->update(['status' => 'inactive']);
        $this->get('/mi-cuenta/eventos/'.$event->id)->assertForbidden();
    }

    public function test_contract_reuses_existing_pdf_and_explicit_event_revocation_blocks_it(): void
    {
        $event = $this->event();
        $service = app(WebsitePlatformService::class);
        $service->setCustomerAccess($this->admin, ['user_id' => $this->customer->id, 'client_id' => $this->client]);
        $service->setEventAccess($this->admin, ['client_id' => $this->client, 'event_id' => $event->id, 'grant' => true]);
        $this->actingAs($this->customer)->get('/mi-cuenta/eventos/'.$event->id.'/contrato')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $service->setEventAccess($this->admin, ['client_id' => $this->client, 'event_id' => $event->id, 'grant' => false]);
        $this->get('/mi-cuenta/eventos/'.$event->id.'/contrato')->assertNotFound();
    }

    public function test_admin_search_keeps_selected_relationships_and_accepts_html_revision(): void
    {
        $this->post('/eventos/solicitar', $this->payload())->assertRedirect();
        $record = WebsiteEventRequest::firstOrFail();
        $event = $this->event();
        $this->actingAs($this->admin)->post('/panel/website/solicitudes/'.$record->id, ['revision' => '1', 'status' => 'linked', 'client_id' => $this->client, 'event_id' => $event->id])->assertRedirect();
        $this->get('/panel/website?tab=requests&edit='.$record->id.'&q=sin-coincidencias')->assertOk()->assertSee('Cliente privado')->assertSee('Persona privada');
    }

    public function test_seasonal_hours_override_regular_days_without_changing_saved_values(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-11 12:00:00', 'America/Mexico_City'));
        $service = app(WebsiteContentService::class);
        foreach ([['title' => 'Habitual', 'payload' => ['days' => '1,2,3,4,5', 'opens' => '10:00', 'closes' => '14:00']], ['title' => 'Diciembre', 'payload' => ['days' => '1,2,3,4,5,6,7', 'month' => '12', 'opens' => '10:00', 'closes' => '19:00']]] as $data) {
            $content = $service->save($this->admin, $data + ['section' => 'hours', 'revision' => 0, 'action' => 'draft']);
            $content = $service->save($this->admin, $content->only(['id', 'revision', 'section', 'title', 'payload']) + ['action' => 'approve']);
            $service->save($this->admin, $content->only(['id', 'revision', 'section', 'title', 'payload']) + ['action' => 'publish']);
        }
        $hours = app(PublicWebsiteService::class)->published()['entries']['hours'];
        $this->assertCount(1, $hours);
        $this->assertSame('Diciembre', $hours[0]['title']);
        $this->assertDatabaseCount('website_contents', 2);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-11 12:00:00', 'America/Mexico_City'));
        $this->assertSame('Habitual', app(PublicWebsiteService::class)->published()['entries']['hours'][0]['title']);
    }

    public function test_customer_login_uses_portal_and_preserves_admin_dashboard(): void
    {
        $this->post('/login', ['email' => $this->customer->email, 'password' => 'password'])->assertRedirect(route('website.portal'));
        $this->get('/login')->assertRedirect(route('website.portal'));
        $this->actingAs($this->admin)->get('/login')->assertRedirect(route('dashboard'));
    }

    public function test_public_and_admin_pages_render_and_cms_sections_are_available(): void
    {
        $this->get('/eventos/solicitar')->assertOk()->assertSee('Solicitar mi cotización');
        $this->actingAs($this->admin);
        foreach (['requests', 'availability', 'access', 'analytics'] as $tab) {
            $this->get('/panel/website?tab='.$tab)->assertOk();
        }
        foreach (['departments', 'hours', 'locations', 'claims'] as $section) {
            $this->get('/settings/website?section='.$section)->assertOk();
        }
    }

    public function test_public_pages_share_one_navigation_and_cross_page_section_links(): void
    {
        app(\App\Services\PublicCatalog\PublicCatalogService::class)->configure($this->admin, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => false, 'authorization_reference' => 'Configuración sintética de navegación', 'distance_method' => 'radius', 'minimum_fee' => '0.00', 'ranges' => []]);
        $expected = null;
        foreach (['/', '/catalogo', '/disponibilidad', '/eventos/solicitar', '/consultar-evento', '/mi-cuenta'] as $path) {
            $response = $this->actingAs($this->customer, 'web')->get($path)->assertOk();
            $document = new \DOMDocument;
            @$document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
            $xpath = new \DOMXPath($document);
            $this->assertSame(1, $xpath->query('//header[@data-public-header]')->length);
            $this->assertSame(1, $xpath->query('//header[@data-public-header]//nav')->length);
            $links = [];
            foreach ($xpath->query('//nav[@id="public-navigation"]/a') as $link) {
                $links[trim($link->textContent)] = match ($link->getAttribute('href')) {
                    '#catalogo' => '/catalogo', '#inicio' => '/', default => $link->getAttribute('href')
                };
            }
            $expected ??= $links;
            $this->assertSame($expected, $links);
            $this->assertSame('/#nosotros', $links['Nosotros']);
            $this->assertSame('/galeria', $links['Galería']);
            $this->assertSame('/paquetes', $links['Experiencias']);
            $this->assertSame(3, $xpath->query('//details[@data-public-account]//a')->length);
            $this->assertSame(1, $xpath->query('//header[@data-public-header]/div/a[contains(@class,"web-public-header-action") and @href="/organiza-tu-evento"]')->length);
            $this->assertSame(1, $xpath->query('//header[@data-public-header]//a[@aria-current]')->length);
        }
    }
}
