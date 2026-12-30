<?php

namespace Tests\Feature\Website;

use App\Models\Event;
use App\Models\EventType;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteEventRequest;
use App\Models\WebsitePortfolioEvent;
use App\Services\Website\Organizer\CommercialRequests;
use App\Services\Website\Organizer\OrganizerGeography;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrganizerFlowTest extends TestCase
{
    use RefreshDatabase;

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->type = EventType::forceCreate(['name' => 'Boda', 'description' => 'Catálogo']);
    }

    private function payload(array $organizer = []): array
    {
        return ['request_id' => (string) Str::uuid(), 'name' => 'Persona de prueba', 'phone' => '3125550011', 'consent' => '1', 'organizer' => array_replace(['flow_version' => 2, 'event_type_id' => $this->type->id, 'experience' => 'custom', 'date_pending' => true, 'state_id' => '06', 'municipality_id' => '06005', 'preferred_contact' => 'whatsapp'], $organizer)];
    }

    public function test_optional_date_is_stored_without_creating_an_operational_event_and_location_is_canonical(): void
    {
        $p = $this->payload();
        $p['state'] = 'Inventado';
        $p['municipality'] = 'Inventado';
        $response = $this->postJson('/eventos/solicitar', $p)->assertCreated()->assertJsonPath('confirmation.date', null)->assertJsonPath('confirmation.municipality', 'Cuauhtémoc');
        $r = WebsiteEventRequest::firstOrFail();
        $this->assertNull($r->requested_date);
        $this->assertSame('Colima', $r->details['state']);
        $this->assertSame('public_organizer_v2', $r->details['selection_snapshot']['source']);
        $this->assertSame(0, Event::count());
        $this->assertNotEmpty($response->json('confirmation.folio'));
        $this->get($response->json('url'))->assertOk()->assertSee('Fecha por definir')->assertSee('Tu solicitud quedó registrada');
    }

    public function test_date_is_required_without_explicit_pending_choice_and_contradictory_dates_are_rejected(): void
    {
        $p = $this->payload(['date_pending' => false]);
        $this->postJson('/eventos/solicitar', $p)->assertUnprocessable()->assertJsonValidationErrors('requested_date');
        $p = $this->payload();
        $p['requested_date'] = now()->addDays(5)->toDateString();
        $this->postJson('/eventos/solicitar', $p)->assertUnprocessable()->assertJsonValidationErrors('requested_date');
        unset($p['organizer']);
        $p['occasion'] = 'Boda';
        $p['email'] = 'persona@example.test';
        $p['state'] = 'Colima';
        $p['municipality'] = 'Colima';
        unset($p['requested_date']);
        $this->postJson('/eventos/solicitar', $p)->assertUnprocessable()->assertJsonValidationErrors('requested_date');
        $this->assertSame(0, WebsiteEventRequest::count());
    }

    public function test_geography_pairs_are_validated_from_local_official_catalog(): void
    {
        $this->assertCount(32, app(OrganizerGeography::class)->states());
        $this->getJson('/organiza-tu-evento/geografia?state=06')->assertOk()->assertJsonFragment(['id' => '06005', 'name' => 'Cuauhtémoc']);
        $this->postJson('/eventos/solicitar', $this->payload(['municipality_id' => '14001']))->assertUnprocessable()->assertJsonValidationErrors('organizer.municipality_id');
        $this->assertSame(0, WebsiteEventRequest::count());
    }

    public function test_retry_returns_original_record_after_reference_is_withdrawn_and_changed_retry_conflicts(): void
    {
        $ref = WebsitePortfolioEvent::forceCreate(['title' => 'Referencia original', 'slug' => 'referencia', 'status' => 'published', 'category' => 'Boda', 'public_location' => 'Colima', 'description' => 'Descripción pública', 'revision' => 1, 'updated_by' => User::factory()->create(['phone' => '3125550044'])->id]);
        $p = $this->payload(['visual_reference_ids' => [$ref->id]]);
        $first = $this->postJson('/eventos/solicitar', $p)->assertCreated();
        $ref->update(['status' => 'draft', 'title' => 'Título cambiado']);
        $this->postJson('/eventos/solicitar', $p)->assertCreated()->assertJsonPath('confirmation.folio', $first->json('confirmation.folio'));
        $r = WebsiteEventRequest::firstOrFail();
        $this->assertSame('Referencia original', $r->details['selection_snapshot']['references'][0]['title']);
        $p['name'] = 'Otra persona';
        $this->postJson('/eventos/solicitar', $p)->assertConflict();
        $this->assertSame(1, WebsiteEventRequest::count());
        $p = $this->payload(['visual_reference_ids' => [$ref->id]]);
        $this->postJson('/eventos/solicitar', $p)->assertUnprocessable();
    }

    public function test_recovery_requires_signature_and_issuing_session_and_returns_only_a_real_registration(): void
    {
        $page = $this->get('/organiza-tu-evento')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        preg_match('/data-flow-initial>(.*?)<\/script>/s', $page->getContent(), $match);
        $data = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $this->getJson($data['recoveryUrl'])->assertStatus(202)->assertJsonPath('state', 'not_registered');
        $this->assertSame(0, WebsiteEventRequest::count());
        $p = $this->payload();
        $p['request_id'] = $data['requestId'];
        $this->postJson('/eventos/solicitar', $p)->assertCreated();
        $this->getJson($data['recoveryUrl'])->assertOk()->assertJsonPath('state', 'registered')->assertDontSee('3125550011');
        $this->getJson(str_replace('signature=', 'signature=bad', $data['recoveryUrl']))->assertForbidden();
        $this->app['session']->flush();
        $this->getJson($data['recoveryUrl'])->assertNotFound();
    }

    public function test_expired_recovery_is_rejected_and_form_does_not_precheck_privacy_or_load_all_packages(): void
    {
        $page = $this->get('/organiza-tu-evento')->assertOk()->assertSee('Paso 1 de 5')->assertSee('Por determinar')->assertDontSee('7. Revisa tu propuesta');
        preg_match('/data-flow-initial>(.*?)<\/script>/s', $page->getContent(), $m);
        $data = json_decode($m[1], true);
        $this->travel(3)->hours();
        $this->getJson($data['recoveryUrl'])->assertForbidden();
        $this->assertSame(0, WebsiteEventRequest::count());
    }

    public function test_public_reference_options_are_paginated_and_exclude_drafts_even_when_requested_explicitly(): void
    {
        foreach (range(1, 8) as $i) {
            WebsitePortfolioEvent::forceCreate(['title' => 'Referencia '.$i, 'slug' => 'referencia-'.$i, 'status' => $i === 8 ? 'draft' : 'published', 'category' => 'Boda', 'public_location' => 'Colima', 'description' => 'Descripción', 'revision' => 1, 'updated_by' => User::factory()->create(['phone' => '3125550044'])->id]);
        }
        $this->getJson('/organiza-tu-evento/opciones?kind=references')->assertOk()->assertJsonCount(6, 'items')->assertJsonPath('total', 7);
        $this->getJson('/organiza-tu-evento/opciones?kind=references&ids[]=8')->assertOk()->assertJsonCount(0, 'items');
    }

    public function test_unknown_estimate_is_explicit_and_invalid_budget_band_cannot_be_submitted(): void
    {
        $p = $this->payload();
        $this->postJson('/organiza-tu-evento/estimacion', $p)->assertOk()->assertJsonPath('data.known_total_cents', 0)->assertJsonPath('data.complete', false);
        $this->postJson('/eventos/solicitar', $this->payload(['budget_band_id' => 'retirado']))->assertUnprocessable()->assertJsonValidationErrors('organizer.budget_band_id');
    }

    public function test_staff_can_confirm_a_pending_date_but_cannot_change_an_existing_date_through_review(): void
    {
        $this->postJson('/eventos/solicitar', $this->payload())->assertCreated();
        $r = WebsiteEventRequest::firstOrFail();
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $actor = User::factory()->create(['phone' => '3125550055', 'role_id' => Role::where('name', 'admin')->value('id')]);
        $date = now()->addDays(20)->toDateString();
        app(CommercialRequests::class)->review($actor, $r->id, ['revision' => $r->revision, 'status' => 'reviewing', 'requested_date' => $date]);
        $this->assertSame($date, $r->fresh()->requested_date->toDateString());
        $this->actingAs($actor)->postJson(route('organizer.admin.review', ['id' => $r->id]), ['revision' => $r->fresh()->revision, 'status' => 'reviewing', 'requested_date' => now()->addDays(21)->toDateString()])->assertUnprocessable();
        $this->assertSame($date, $r->fresh()->requested_date->toDateString());
    }

    public function test_pending_date_cannot_create_or_prepare_an_operational_event(): void
    {
        $this->postJson('/eventos/solicitar', $this->payload())->assertCreated();
        $r = WebsiteEventRequest::firstOrFail();
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $actor = User::factory()->create(['phone' => '3125550066', 'role_id' => Role::where('name', 'admin')->value('id')]);
        $this->actingAs($actor);
        $called = false;
        try {
            app(\App\Services\Website\WebsiteEventApproval::class)->approve($actor, $r->id, $r->revision, function () use (&$called) {
                $called = true;

                return new Event;
            });
            $this->fail('An actual date must be required.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertFalse($called);
        $this->assertSame(0, Event::count());
    }

    public function test_form_prefills_only_the_current_account_and_privacy_requires_an_explicit_choice(): void
    {
        $this->get('/organiza-tu-evento')->assertOk()->assertSee('name="name" autocomplete="name" maxlength="180" value=""', false);
        $user = User::factory()->create(['phone' => '3125550088', 'name' => 'Nombre propio']);
        $html = $this->actingAs($user)->get('/organiza-tu-evento')->assertOk()->getContent();
        $this->assertStringContainsString('value="Nombre propio"', $html);
        preg_match('/<input[^>]*name="consent"[^>]*>/', $html, $match);
        $this->assertStringNotContainsString('checked', $match[0]);
        $payload = $this->payload();
        unset($payload['consent']);
        $this->postJson('/eventos/solicitar', $payload)->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->assertSame(0, WebsiteEventRequest::count());
    }

    public function test_tracking_preserves_status_and_reports_unreadable_historical_details(): void
    {
        $response = $this->postJson('/eventos/solicitar', $this->payload())->assertCreated();
        $record = WebsiteEventRequest::firstOrFail();
        $this->assertNull($record->estimate_cents);
        DB::table('website_event_requests')->where('id', $record->id)->update(['details' => 'invalid-test-ciphertext']);
        $this->get($response->json('url'))->assertOk()->assertSee('Los detalles cifrados no están disponibles')->assertSee($response->json('confirmation.folio'));
        $this->assertSame('invalid-test-ciphertext', DB::table('website_event_requests')->value('details'));
    }
}
