<?php

namespace Tests\Feature\Events;

use App\Helper\PdfQuoteFiller;
use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\Events\PublicContractLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class PublicContractTest extends TestCase
{
    use RefreshDatabase;

    private function event(): Event
    {
        return Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'Cliente de contrato', 'phone' => '3120000000', 'event_address' => 'Salón de prueba', 'price' => 1000]);
    }

    public function test_guest_opens_only_the_contract_using_an_opaque_url(): void
    {
        $event = $this->event();
        $this->mock(PdfQuoteFiller::class, function ($mock) {
            $mock->shouldReceive('fill')->once()->withArgs(fn ($data) => $data['nombre'] === 'Cliente de contrato')->andReturn('%PDF-customer-contract');
        });
        $url = app(PublicContractLink::class)->url($event->id);
        $this->assertMatchesRegularExpression('~/contratos/[A-Za-z0-9_-]{80,1024}$~', $url);
        $this->assertStringNotContainsString('/'.$event->id.'/', $url);
        $this->assertNull(parse_url($url, PHP_URL_QUERY));
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename="contrato.pdf"')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')->assertContent('%PDF-customer-contract');
        $this->assertGuest();
        $this->get('/panel/events/'.$event->id)->assertRedirect('/login');
        $legacy = $this->get('/eventDetailsContract/'.$event->id)->assertStatus(302);
        $this->assertSame($event->id, app(PublicContractLink::class)->eventId(basename($legacy->headers->get('Location'))));
        $this->get('/eventDetails/'.$event->id)->assertRedirect('/login');
    }

    public function test_invalid_tampered_wrong_purpose_and_missing_event_tokens_return_404(): void
    {
        $this->mock(PdfQuoteFiller::class, fn ($m) => $m->shouldNotReceive('fill'));
        $event = $this->event();
        $url = app(PublicContractLink::class)->url($event->id);
        $token = basename(parse_url($url, PHP_URL_PATH));
        $tampered = ($token[0] === 'A' ? 'B' : 'A').substr($token, 1);
        $this->get('/contratos/'.$event->id)->assertNotFound();
        $this->get('/contratos/'.str_repeat('a', 100))->assertNotFound();
        $this->get('/contratos/'.$tampered)->assertNotFound();
        $other = rtrim(strtr(Crypt::encryptString('other-purpose:'.$event->id), '+/', '-_'), '=');
        $this->get('/contratos/'.$other)->assertNotFound();
        $this->get(app(PublicContractLink::class)->url(999999))->assertNotFound();
    }

    public function test_legacy_template_base_accepts_tokens_and_redirects_anonymous_ids(): void
    {
        $event = $this->event();
        $this->mock(PdfQuoteFiller::class, fn ($m) => $m->shouldReceive('fill')->once()->andReturn('%PDF-contract'));
        $token = basename(app(PublicContractLink::class)->url($event->id));
        $this->get('/eventDetailsContract/'.$token)->assertOk();
        $legacy = $this->get('/eventDetailsContract/'.$event->id)->assertStatus(302);
        $this->assertSame($event->id, app(PublicContractLink::class)->eventId(basename($legacy->headers->get('Location'))));
    }

    public function test_panel_generates_the_customer_link_without_exposing_an_event_id(): void
    {
        $event = $this->event();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']);
        $response = $this->actingAs($user)->get('/panel/events/'.$event->id)->assertOk();
        $response->assertSee('Contrato público del cliente')->assertSee('Copiar enlace para el cliente');
        $this->assertMatchesRegularExpression('~href="https?://[^\"]+/contratos/[A-Za-z0-9_-]+"~', $response->getContent());
        $response->assertDontSee('href="'.route('showContract', $event->id).'"', false);
    }

    public function test_authorized_api_exposes_customer_link_but_operational_projection_removes_it(): void
    {
        $event = $this->event();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000002']);
        \Illuminate\Support\Facades\Storage::fake('local');
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('output')->once()->andReturn('%PDF-internal-event');
        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadHTML')->once()->andReturn($pdf);
        $url = $this->actingAs($user, 'api')->getJson('/api/event/'.$event->id)->assertOk()->json('data.contract_url');
        $this->assertSame($event->id, app(PublicContractLink::class)->eventId(basename($url)));
        $safe = app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational(['contract_url' => $url, 'contractUrl' => $url, 'name' => 'Evento']);
        $this->assertSame(['name' => 'Evento'], $safe);
    }

    public function test_legacy_redirect_follows_to_pdf_without_login_and_rejects_unknown_ids(): void
    {
        $event = $this->event();
        $before = $event->fresh()->getAttributes();
        $this->mock(PdfQuoteFiller::class, fn ($m) => $m->shouldReceive('fill')->once()->andReturn('%PDF-contract'));
        $redirect = $this->get('/eventDetailsContract/'.$event->id)->assertStatus(302)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($redirect->headers->get('Location'))->assertOk()->assertContent('%PDF-contract');
        $this->assertGuest();
        $this->assertSame($before, $event->fresh()->getAttributes());
        foreach (['0', '999999', '9999999999999999999999999'] as $id) {
            $this->get('/eventDetailsContract/'.$id)->assertNotFound();
        }
    }
}
