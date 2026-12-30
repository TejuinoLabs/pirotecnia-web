<?php

namespace Tests\Feature\Website;

use App\Jobs\Website\SendVerificationCode;
use App\Mail\Website\VerificationCode;
use App\Models\Event;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteEventRequest;
use App\Services\Website\PublicAvailability;
use App\Services\Website\WebsiteCustomerActions;
use App\Services\Website\WebsiteEventNotices;
use App\Services\Website\WebsiteIdentity;
use App\Services\Website\WebsitePlatformService;
use App\Services\Website\WebsiteRequestLifecycle;
use App\Services\Website\WebsiteVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsiteCustomerPlatformTest extends TestCase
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
        $this->admin = User::factory()->create(['phone' => '3125550099', 'role_id' => Role::where('name', 'admin')->value('id')]);
        $role = Role::create(['name' => 'public_test', 'active' => true, 'permissions_configured' => true]);
        $this->customer = User::factory()->create(['phone' => '3125550099', 'role_id' => $role->id]);
        $this->client = DB::table('clients')->insertGetId(['name' => 'Cliente de prueba', 'phone' => '3125550001', 'email' => 'historico@example.test', 'active' => true]);
        Bus::fake();
    }

    private function requestRecord(?User $user = null): WebsiteEventRequest
    {
        $this->actingAs($user ?? $this->customer);
        $this->post('/eventos/solicitar', ['request_id' => (string) Str::uuid(), 'name' => 'Persona solicitante', 'phone' => '3125550000', 'email' => 'persona@example.test', 'requested_date' => now('America/Mexico_City')->addDays(20)->toDateString(), 'state' => 'Colima', 'municipality' => 'Cuauhtémoc', 'occasion' => 'Boda', 'consent' => '1'])->assertRedirect();
        if (! $user) {
            WebsiteEventRequest::latest('id')->first()->forceFill(['user_id' => null])->save();
        }

        return WebsiteEventRequest::latest('id')->firstOrFail();
    }

    private function event(string $status = 'pending'): Event
    {
        $package = Package::create(['name' => 'Servicio existente', 'price' => 1000]);
        $event = new Event;
        $event->forceFill(['package_id' => $package->id, 'date' => now()->toDateString(), 'phone' => '3125550000', 'client_name' => 'Persona solicitante', 'event_address' => 'Lugar privado', 'event_date' => now('America/Mexico_City')->addDays(20), 'status' => $status, 'price' => 1000, 'advance' => 0])->save();

        return $event;
    }

    private function link(Event $event): void
    {
        app(WebsitePlatformService::class)->setCustomerAccess($this->admin, ['user_id' => $this->customer->id, 'client_id' => $this->client]);
        app(WebsitePlatformService::class)->setEventAccess($this->admin, ['client_id' => $this->client, 'event_id' => $event->id, 'grant' => true]);
    }

    public function test_otp_is_secret_single_use_limited_and_delivered_without_public_identity_leak(): void
    {
        $record = $this->requestRecord();
        $service = app(WebsiteVerification::class);
        $id = $service->issue('guest_tracking', 'persona@example.test', 'EVT-'.$record->id);
        $row = DB::table('website_verifications')->where('id', $id)->first();
        $delivery = json_decode(Crypt::decryptString($row->delivery), true);
        $this->assertStringNotContainsString($delivery['code'], $row->secret_hash);
        $this->assertSame($id, $service->issue('guest_tracking', 'persona@example.test', 'EVT-'.$record->id));
        Mail::fake();
        (new SendVerificationCode($id))->handle();
        Mail::assertSent(VerificationCode::class, fn ($mail) => $mail->hasTo('persona@example.test') && $mail->code === $delivery['code']);
        $this->assertNull(DB::table('website_verifications')->where('id', $id)->value('delivery'));
        $this->assertNotNull($service->consume($id, $delivery['code'], 'guest_tracking'));
        $this->assertNull($service->consume($id, $delivery['code'], 'guest_tracking'));
        $unknown = $service->issue('guest_tracking', 'otro@example.test', 'EVT-'.$record->id);
        $this->assertNull(DB::table('website_verifications')->where('id', $unknown)->value('delivery'));
        $this->assertNull($service->consume($unknown, '123456', 'guest_tracking'));
    }

    public function test_otp_attempt_limit_expiration_and_guest_session_scope(): void
    {
        $record = $this->requestRecord();
        $service = app(WebsiteVerification::class);
        $id = $service->issue('guest_tracking', 'persona@example.test', 'EVT-'.$record->id);
        $code = json_decode(Crypt::decryptString(DB::table('website_verifications')->where('id', $id)->value('delivery')), true)['code'];
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($service->consume($id, '000000', 'guest_tracking'));
        }
        $this->assertNull($service->consume($id, $code, 'guest_tracking'));
        $this->travel(61)->seconds();
        $id = $service->issue('guest_tracking', 'persona@example.test', 'EVT-'.$record->id);
        $code = json_decode(Crypt::decryptString(DB::table('website_verifications')->where('id', $id)->value('delivery')), true)['code'];
        $this->withSession(['website_guest_challenge' => $id])->post('/consultar-evento/verificar', ['code' => $code])->assertRedirect('/consultar-evento/mi-solicitud');
        $this->get('/consultar-evento/mi-solicitud')->assertOk()->assertSee('EVT-')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $this->get('/consultar-evento/contrato')->assertNotFound();
        $this->travel(31)->minutes();
        $this->get('/consultar-evento/mi-solicitud')->assertForbidden();
    }

    public function test_public_registration_cannot_choose_privileges_or_claim_historical_client(): void
    {
        $data = ['name' => 'Persona nueva', 'phone' => '3125550001', 'email' => 'historico@example.test', 'password' => 'ClaveSegura123!', 'password_confirmation' => 'ClaveSegura123!', 'consent' => '1'];
        $this->postJson('/mi-cuenta/registro', $data + ['role_id' => $this->admin->role_id])->assertUnprocessable();
        $user = app(WebsiteIdentity::class)->register($data);
        $this->assertSame('website_customer', $user->role->name);
        $this->assertNull($user->email_verified_at);
        app(WebsiteIdentity::class)->verified($user);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('website_customer_links', ['user_id' => $user->id]);
        $this->assertDatabaseCount('clients', 1);
        $this->actingAs($user)->get('/panel/website')->assertForbidden();
    }

    public function test_calendar_uses_all_registered_events_and_manual_closures_without_exposing_private_records(): void
    {
        $event = $this->event('confirmed');
        $date = \Illuminate\Support\Carbon::parse($event->event_date, 'America/Mexico_City');
        $service = app(PublicAvailability::class);
        $day = $service->between($date->copy()->startOfDay(), $date->copy()->endOfDay())[$date->toDateString()];
        $this->assertSame(['date', 'state', 'label'], array_keys($day));
        $this->assertSame('yellow', $day['state']);
        $this->event('pending');
        $this->assertSame('yellow', $service->between($date->copy()->startOfDay(), $date->copy()->endOfDay())[$date->toDateString()]['state']);
        DB::table('website_availability')->insert(['date' => $date->toDateString(), 'status' => 'available', 'reviewed_by' => $this->admin->id, 'reviewed_at' => now()]);
        $this->assertSame('yellow', $service->between($date->copy()->startOfDay(), $date->copy()->endOfDay())[$date->toDateString()]['state']);
        $this->event('prepared');
        $this->assertSame('red', $service->between($date->copy()->startOfDay(), $date->copy()->endOfDay())[$date->toDateString()]['state']);
        $this->get('/disponibilidad')->assertOk()->assertDontSee('Lugar privado')->assertDontSee('Persona solicitante');
    }

    public function test_quotation_acceptance_reuses_event_without_confirming_or_recording_payment(): void
    {
        $record = $this->requestRecord($this->customer);
        $event = $this->event();
        $record->forceFill(['event_id' => $event->id, 'client_id' => $this->client])->save();
        $actions = app(WebsiteCustomerActions::class);
        $actions->publishQuotation($this->admin, $record->id, ['valid_until' => now()->addDays(3)->toDateTimeString(), 'description' => 'Propuesta revisada', 'financial_verified' => true]);
        $quote = $actions->quotation($record);
        $payload = ['uuid' => (string) Str::uuid(), 'fingerprint' => $quote['fingerprint'], 'accepted' => true];
        $this->actingAs($this->customer)->post('/mi-cuenta/solicitudes/'.$record->id.'/aceptar', $payload)->assertRedirect();
        $this->post('/mi-cuenta/solicitudes/'.$record->id.'/aceptar', $payload)->assertRedirect();
        $this->assertDatabaseCount('website_customer_actions', 1);
        $this->assertSame('quotation_accepted', $record->fresh()->status);
        $this->assertSame('pending', $event->fresh()->status);
        $this->assertSame(0, (int) $event->fresh()->advance);
        $this->assertDatabaseCount('sales', 0);
        $record->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertSame(0, app(WebsiteRequestLifecycle::class)->expire());
    }

    public function test_customer_cannot_accept_another_request_or_stale_proposal(): void
    {
        $record = $this->requestRecord();
        $event = $this->event();
        $record->forceFill(['event_id' => $event->id])->save();
        $actions = app(WebsiteCustomerActions::class);
        $actions->publishQuotation($this->admin, $record->id, ['valid_until' => now()->addDays(3), 'description' => 'Propuesta revisada', 'financial_verified' => true]);
        $data = ['uuid' => (string) Str::uuid(), 'fingerprint' => $actions->quotation($record)['fingerprint'], 'accepted' => true];
        $this->actingAs($this->customer)->post('/mi-cuenta/solicitudes/'.$record->id.'/aceptar', $data)->assertNotFound();
        $record->forceFill(['user_id' => $this->customer->id])->save();
        $event->forceFill(['price' => 2000])->save();
        $this->post('/mi-cuenta/solicitudes/'.$record->id.'/aceptar', $data)->assertConflict();
        $this->assertDatabaseCount('website_customer_actions', 0);
    }

    public function test_event_notifications_are_scoped_deduplicated_and_follow_canonical_transitions(): void
    {
        $event = $this->event();
        $this->link($event);
        $service = app(WebsiteEventNotices::class);
        $this->assertSame(0, $service->run());
        DB::table('events')->where('id', $event->id)->update(['status' => 'confirmed']);
        $this->assertSame(1, $service->run());
        $this->assertSame(0, $service->run());
        $notification = DB::table('notifications')->where('notifiable_id', $this->customer->id)->where('type', 'website_event_status')->first();
        $this->assertNotNull($notification);
        foreach (['Lugar privado', 'Persona solicitante', '3125550000'] as $secret) {
            $this->assertStringNotContainsString($secret, $notification->data);
        }
        $this->assertSame(1, DB::table('notifications')->where('type', 'website_event_status')->count());
        $this->actingAs($this->admin)->post('/mi-cuenta/notificaciones/'.$notification->id.'/leida')->assertNotFound();
    }

    public function test_changes_and_evaluations_require_own_event_and_review(): void
    {
        $event = $this->event('confirmed');
        $this->link($event);
        $this->actingAs($this->customer)->post('/mi-cuenta/acciones/event_change', ['uuid' => (string) Str::uuid(), 'event_id' => $event->id, 'event_address' => 'Nuevo lugar propuesto'])->assertRedirect();
        $this->assertSame('Lugar privado', $event->fresh()->event_address);
        $this->post('/mi-cuenta/acciones/evaluation', ['uuid' => (string) Str::uuid(), 'event_id' => $event->id, 'rating' => 5])->assertUnprocessable();
        $event->forceFill(['status' => 'closed'])->save();
        $this->post('/mi-cuenta/acciones/evaluation', ['uuid' => (string) Str::uuid(), 'event_id' => $event->id, 'rating' => 5, 'reason' => 'Buen servicio', 'public_consent' => true])->assertRedirect();
        $this->assertDatabaseCount('website_contents', 0);
        $this->assertDatabaseHas('website_customer_actions', ['type' => 'evaluation', 'status' => 'pending']);
        $other = User::factory()->create(['phone' => '3125550099', 'role_id' => $this->customer->role_id]);
        $this->actingAs($other)->get('/mi-cuenta/eventos/'.$event->id)->assertNotFound();
    }

    public function test_expiration_keeps_history_and_never_expires_confirmed_events(): void
    {
        $record = $this->requestRecord();
        $record->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertSame(1, app(WebsiteRequestLifecycle::class)->expire());
        $this->assertSame('expired', $record->fresh()->status);
        $this->assertDatabaseHas('website_request_history', ['request_id' => $record->id, 'action' => 'expired']);
        $record = $this->requestRecord();
        $event = $this->event('confirmed');
        $record->forceFill(['event_id' => $event->id, 'expires_at' => now()->subMinute()])->save();
        $this->assertSame(0, app(WebsiteRequestLifecycle::class)->expire());
    }

    public function test_all_customer_and_admin_sections_render_with_explicit_permissions(): void
    {
        foreach (array_keys(\App\Http\Controllers\Website\WebsiteCustomerController::SECTIONS) as $section) {
            $this->actingAs($this->customer)->get('/mi-cuenta?section='.$section)->assertOk();
        }
        foreach (['requests', 'availability', 'access', 'analytics', 'configuration', 'actions', 'community', 'catalog'] as $tab) {
            $this->actingAs($this->admin)->get('/panel/website?tab='.$tab)->assertOk();
        }
        \Illuminate\Support\Facades\Auth::logout();
        $this->get('/login')->assertOk()->assertSee('/mi-cuenta/registro')->assertSee('/mi-cuenta/recuperar');
    }

    public function test_private_venue_photos_are_authorized_and_not_published(): void
    {
        Storage::fake('local');
        $body = ['request_id' => (string) Str::uuid(), 'name' => 'Solicitante', 'phone' => '3125550000', 'email' => 'persona@example.test', 'requested_date' => now('America/Mexico_City')->addDays(3)->toDateString(), 'state' => 'Colima', 'municipality' => 'Colima', 'occasion' => 'Boda', 'consent' => '1', 'venue_photos' => [\Illuminate\Http\UploadedFile::fake()->image('lugar.jpg')]];
        $this->post('/eventos/solicitar', $body)->assertRedirect();
        $file = DB::table('website_request_media')->first();
        Storage::disk('local')->assertExists($file->path);
        $this->actingAs($this->customer)->get('/panel/website/fotos-solicitud/'.$file->id)->assertForbidden();
        $this->actingAs($this->admin)->get('/panel/website/fotos-solicitud/'.$file->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/')->assertDontSee('lugar.jpg');
    }

    public function test_recognitions_require_individual_approval_service_only_and_preserve_revocation(): void
    {
        $event = $this->event();
        $this->link($event);
        $body = ['client_id' => $this->client, 'level' => 'Distinguido', 'service_benefit' => 'Asesoría de servicio', 'criteria_reference' => 'Relación revisada y autorizada', 'starts_on' => now('America/Mexico_City')->toDateString()];
        $this->actingAs($this->admin)->postJson('/panel/website/comunidad', $body)->assertUnprocessable();
        $this->post('/panel/website/comunidad', $body + ['service_only_confirmed' => true])->assertRedirect();
        $this->actingAs($this->customer)->get('/mi-cuenta?section=benefits')->assertOk()->assertSee('Asesoría de servicio');
        $id = DB::table('website_recognitions')->value('id');
        $this->actingAs($this->admin)->post('/panel/website/comunidad/'.$id.'/retirar')->assertRedirect();
        $this->actingAs($this->customer)->get('/mi-cuenta?section=benefits')->assertOk()->assertDontSee('Asesoría de servicio');
        $this->assertDatabaseCount('website_recognitions', 1);
    }

    public function test_analytics_is_disabled_by_default_and_never_injected_into_private_routes(): void
    {
        $this->get('/')->assertOk()->assertDontSee('data-public-analytics', false);
        $this->postJson('/preferencias-analitica', ['choice' => 'accepted'])->assertOk()->assertCookie('psr_analytics', 'accepted');
        $this->postJson('/preferencias-analitica', ['choice' => 'invalid'])->assertUnprocessable();
        $this->actingAs($this->customer)->get('/mi-cuenta')->assertOk()->assertDontSee('data-public-analytics', false);
        $this->assertNull(app(\App\Services\Website\WebsiteSettings::class)->ga4());
    }

    public function test_admin_cannot_forge_quotation_acceptance_or_canonical_event_state(): void
    {
        $record = $this->requestRecord();
        foreach (['quotation_accepted', 'quotation_sent', 'confirmed', 'completed'] as $status) {
            $this->actingAs($this->admin)->postJson('/panel/website/solicitudes/'.$record->id, ['revision' => $record->revision, 'status' => $status])->assertUnprocessable();
        }
        $this->assertSame('received', $record->fresh()->status);
    }

    public function test_password_recovery_uses_existing_broker_single_use_and_invalidates_sessions(): void
    {
        $token = \Illuminate\Support\Facades\Password::broker()->createToken($this->customer);
        DB::table('sessions')->insert(['id' => 'other-session', 'user_id' => $this->customer->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $data = ['email' => $this->customer->email, 'token' => $token, 'password' => 'NuevaClaveSegura123!', 'password_confirmation' => 'NuevaClaveSegura123!'];
        $this->post('/mi-cuenta/nueva-contrasena', $data)->assertRedirect('/login');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($data['password'], $this->customer->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'other-session']);
        $this->post('/mi-cuenta/nueva-contrasena', $data)->assertSessionHasErrors('email');
    }

    public function test_deposit_confirmation_gate_is_optional_and_never_records_money(): void
    {
        $settings = app(\App\Services\Website\WebsiteSettings::class);
        $data = \App\Services\Website\WebsiteSettings::DEFAULTS;
        $data['deposit_required_before_confirmation'] = true;
        $settings->save($this->admin, $data + ['revision' => 0]);
        $event = $this->event();
        try {
            app(\App\Services\Admin\AdminEventService::class)->transition($event->id, 'confirm', '', $this->admin->id);
            $this->fail('Debe exigir el anticipo configurado.');
        } catch (\App\Services\Inventory\InventoryException $error) {
            $this->assertStringContainsString('anticipo', $error->getMessage());
        }
        $this->assertSame('pending', $event->fresh()->status);
        $this->assertSame(0, (int) $event->fresh()->advance);
        $this->assertDatabaseCount('sales', 0);
        $data['deposit_required_before_confirmation'] = false;
        $settings->save($this->admin, $data + ['revision' => 1]);
        app(\App\Services\Admin\AdminEventService::class)->transition($event->id, 'confirm', '', $this->admin->id);
        $this->assertSame('confirmed', $event->fresh()->status);
        $this->assertSame(0, (int) $event->fresh()->advance);
    }

    public function test_republishing_description_invalidates_old_acceptance_even_when_event_total_is_unchanged(): void
    {
        $record = $this->requestRecord($this->customer);
        $event = $this->event();
        $record->forceFill(['event_id' => $event->id])->save();
        $service = app(WebsiteCustomerActions::class);
        $body = ['description' => 'Condiciones iniciales', 'valid_until' => now()->addDays(2), 'financial_verified' => true];
        $service->publishQuotation($this->admin, $record->id, $body);
        $fingerprint = $service->quotation($record)['fingerprint'];
        $body['description'] = 'Condiciones revisadas';
        $service->publishQuotation($this->admin, $record->id, $body);
        $this->actingAs($this->customer)->post('/mi-cuenta/solicitudes/'.$record->id.'/aceptar', ['uuid' => (string) Str::uuid(), 'fingerprint' => $fingerprint, 'accepted' => true])->assertConflict();
        $this->assertSame(1, DB::table('website_daily_metrics')->where('metric', 'quotation_publications')->value('count'));
    }

    public function test_authorized_review_applies_changes_and_classification_through_canonical_services(): void
    {
        $event = $this->event('confirmed');
        $this->link($event);
        $actions = app(WebsiteCustomerActions::class);
        $change = $actions->submit($this->customer, 'event_change', ['uuid' => (string) Str::uuid(), 'event_id' => $event->id, 'event_address' => 'Lugar revisado y aprobado']);
        $this->actingAs($this->admin)->post('/panel/website/acciones/'.$change->id, ['status' => 'approved', 'notes' => 'Revisión operativa autorizada'])->assertRedirect();
        $this->assertSame('Lugar revisado y aprobado', $event->fresh()->event_address);
        $type = DB::table('client_types')->insertGetId(['name' => 'Clasificación existente', 'description' => 'Configuración real de prueba']);
        $change = $actions->submit($this->customer, 'classification_change', ['uuid' => (string) Str::uuid(), 'client_type_id' => $type, 'reason' => 'Revisión comercial']);
        $this->actingAs($this->customer)->post('/panel/website/acciones/'.$change->id, ['status' => 'approved', 'notes' => 'Intento sin permiso'])->assertForbidden();
        $this->actingAs($this->admin)->post('/panel/website/acciones/'.$change->id, ['status' => 'approved', 'notes' => 'Identidad y clasificación verificadas'])->assertRedirect();
        $this->assertDatabaseHas('clients', ['id' => $this->client, 'client_type_id' => $type]);
        $this->assertDatabaseHas('website_customer_actions', ['id' => $change->id, 'status' => 'approved', 'reviewed_by' => $this->admin->id]);
    }

    public function test_expired_or_cancelled_request_cannot_accept_a_still_valid_proposal(): void
    {
        $record = $this->requestRecord($this->customer);
        $event = $this->event();
        $record->forceFill(['event_id' => $event->id])->save();
        $service = app(WebsiteCustomerActions::class);
        $service->publishQuotation($this->admin, $record->id, ['description' => 'Propuesta revisada', 'valid_until' => now()->addDays(2), 'financial_verified' => true]);
        $fingerprint = $service->quotation($record)['fingerprint'];
        foreach (['expired', 'cancelled'] as $status) {
            $record->forceFill(['status' => $status])->save();
            $this->actingAs($this->customer)->post('/mi-cuenta/solicitudes/'.$record->id.'/aceptar', ['uuid' => (string) Str::uuid(), 'fingerprint' => $fingerprint, 'accepted' => true])->assertConflict();
            $this->assertFalse($service->quotation($record)['eligible']);
        }
        $this->assertDatabaseCount('website_customer_actions', 0);
    }

    public function test_availability_releases_cancelled_and_rejected_events_and_follows_rescheduling_without_manual_publication(): void
    {
        $event = $this->event('pending');
        $date = \Illuminate\Support\Carbon::parse($event->event_date, config('public-website.timezone'));
        $url = '/disponibilidad/datos?month='.$date->format('Y-m');
        $path = 'data.'.$date->toDateString().'.state';
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath($path, 'yellow')->assertJsonMissingPath('data.'.$date->toDateString().'.total')->assertDontSee($event->client_name)->assertDontSee($event->event_address);
        $other = $date->copy()->addDay();
        DB::table('events')->where('id', $event->id)->update(['event_date' => $other->toDateTimeString(), 'status' => 'prepared']);
        $service = app(PublicAvailability::class);
        $this->assertSame('green', $service->between($date, $date->copy()->endOfDay())[$date->toDateString()]['state']);
        $this->assertSame('yellow', $service->between($other, $other->copy()->endOfDay())[$other->toDateString()]['state']);
        foreach (['cancelled', 'rejected'] as $status) {
            DB::table('events')->where('id', $event->id)->update(['status' => $status]);
            $this->assertSame('green', $service->between($other, $other->copy()->endOfDay())[$other->toDateString()]['state']);
        }
        $this->assertDatabaseCount('inventory_reservations', 0);
    }
}
