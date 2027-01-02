<?php

namespace Tests\Feature\Website;

use App\Models\Event;
use App\Models\WebsiteContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicWebsitePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Simulate a new HTTP lifecycle after suites rendering Livewire components.
        app('livewire')->flushState();
    }

    private static function content(array $attributes): WebsiteContent
    {
        $role = \App\Models\Role::firstOrCreate(['name' => 'admin']);
        $user = \App\Models\User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']);

        $content = WebsiteContent::create($attributes + ['updated_by' => $user->id]);
        if (($attributes['status'] ?? '') === 'published') {
            $version = $content->versions()->create(['number' => $content->revision, 'actor_id' => $user->id, 'action' => 'legacy_import', 'snapshot' => $content->getAttributes(), 'created_at' => now()]);
            $content->published_version_id = $version->id;
            $content->save();
        }

        return $content;
    }

    public function test_guest_sees_institutional_site_without_template_claims_or_operational_data(): void
    {
        Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'CLIENTE CONFIDENCIAL', 'phone' => '3120000000', 'event_address' => 'RECINTO PRIVADO', 'price' => 700]);
        self::content(['section' => 'events', 'title' => 'BORRADOR PRIVADO', 'body' => 'Aún no autorizado', 'status' => 'draft', 'revision' => 1]);
        $response = $this->get('/')->assertOk();
        $response->assertSee('https://wa.me/523121034666', false)
            ->assertDontSee('CLIENTE CONFIDENCIAL')->assertDontSee('RECINTO PRIVADO')->assertDontSee('BORRADOR PRIVADO')
            ->assertDontSee('Calzada de la Luz')->assertDontSee('5000-0000')->assertDontSee('María V.')
            ->assertDontSee('googleusercontent.com')->assertDontSee('20+')->assertDontSee('100%')
            ->assertDontSee('livewire.js')->assertDontSee('DEMO_MAP_ID');
        $this->assertSame(1, substr_count($response->getContent(), '<h1 '));
    }

    public function test_canonical_og_and_structured_data_use_verified_identity_and_fixed_origin(): void
    {
        $response = $this->withHeader('Host', 'untrusted.example')->get('/')->assertOk();
        $response->assertSee('https://pirotecniasanrafael.com/', false)
            ->assertSee('https://pirotecniasanrafael.com/images/site-share.png', false)
            ->assertSee('es_MX')->assertSee('application/ld+json', false);
        preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $response->getContent(), $match);
        $data = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Organization', $data['@type']);
        $this->assertSame('+523121034666', $data['telephone']);
        $this->assertArrayNotHasKey('address', $data);
        $this->assertArrayNotHasKey('aggregateRating', $data);
    }

    public function test_legacy_catalog_and_legal_links_remain_safe_and_compatible(): void
    {
        $this->get('/catalogo')->assertStatus(302)->assertRedirect('/#eventos')->assertHeader('Cache-Control', 'no-store, private');
        foreach (['privacy_policy', 'terms_of_service'] as $slug) {
            $this->get('/legal/'.$slug)->assertStatus(503)->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertSee('pendiente de revisión')->assertDontSee('Francisco Javier Mina')->assertDontSee('[Fecha]');
        }
        $this->get('/legal/not-a-document')->assertNotFound();
    }

    public function test_only_explicitly_published_legal_documents_are_served_and_indexed(): void
    {
        self::content(['section' => 'legal', 'title' => 'Aviso revisado', 'body' => 'Texto autorizado <script>alert(1)</script>', 'payload' => ['slug' => 'privacy_policy'], 'status' => 'published', 'revision' => 1, 'publication_confirmed' => true, 'publication_evidence' => 'Autorización ficticia de prueba', 'published_at' => now()]);
        self::content(['section' => 'legal', 'title' => 'Sin revisión', 'payload' => ['slug' => 'draft-secret'], 'status' => 'draft', 'revision' => 1]);
        $this->get('/legal/privacy_policy')->assertOk()->assertSee('Texto autorizado &lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->get('/')->assertOk()->assertSee('/legal/privacy_policy')->assertSee('Aviso revisado');
        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $this->assertCount(7, $xml->url);
        $response->assertSee('/legal/privacy_policy')->assertDontSee('draft-secret')->assertDontSee('/panel/');
    }

    public function test_seo_values_are_escaped_without_interpreting_markup(): void
    {
        self::content(['section' => 'seo', 'slot' => 'seo', 'payload' => ['seo_title' => 'Título <script>alert(1)</script>', 'seo_description' => 'Texto " de ejemplo'], 'status' => 'published', 'revision' => 1, 'publication_confirmed' => true, 'publication_evidence' => 'Solo fixture', 'published_at' => now()]);
        $this->get('/')->assertOk()->assertSee('Título &lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_robots_disallows_operational_urls_and_declares_canonical_sitemap(): void
    {
        $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('Disallow: /panel/')->assertSee('Disallow: /api/')->assertSee('Disallow: /contratos/')
            ->assertSee('Sitemap: https://pirotecniasanrafael.com/sitemap.xml');
        $this->get('/panel/events')->assertRedirect('/login');
    }

    public function test_hero_video_uses_lazy_shared_viewer_and_an_accessible_description(): void
    {
        $this->mock(\App\Services\Website\PublicWebsiteService::class, function ($mock) {
            $mock->shouldReceive('published')->once()->andReturn([
                'settings' => ['hero_media_url' => '/sitio/medios/999', 'hero_media_type' => 'video', 'hero_alt' => 'Video de demostración con descripción', 'contact_phone' => '523121034666'],
                'entries' => array_fill_keys(['gallery', 'events', 'testimonials', 'faqs', 'legal', 'social'], []),
            ]);
        });
        $this->get('/')->assertOk()->assertSee('data-media-open', false)->assertDontSee('<video', false)
            ->assertSee('Video de demostración con descripción')->assertSee('/sitio/medios/999')->assertDontSee('autoplay');
    }
}
