<?php

namespace Tests\Feature\Website;

use App\Exceptions\EncryptedDataUnavailable;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteEventRequest;
use App\Services\Security\EncryptedRecordReader;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class EncryptionIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550000']);
        Bus::fake();
    }

    private function record(): WebsiteEventRequest
    {
        return WebsiteEventRequest::create(['uuid' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'synthetic-request'), 'requested_date' => now()->addDays(10)->toDateString(), 'contact' => ['name' => 'Nombre sensible sintético', 'phone' => '3125550099', 'email' => 'privado@example.test'], 'details' => ['occasion' => 'Celebración', 'state' => 'Colima', 'municipality' => 'Colima'], 'revision' => 1]);
    }

    private function damage(WebsiteEventRequest $r): string
    {
        $old = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $cipher = $old->encryptString(json_encode(['name' => 'Secreto de otra clave', 'phone' => '3125550077'], JSON_THROW_ON_ERROR));
        DB::table('website_event_requests')->where('id', $r->id)->update(['contact' => $cipher]);

        return $cipher;
    }

    public function test_valid_envelope_from_another_key_reproduces_native_mac_failure(): void
    {
        $r = $this->record();
        $cipher = $this->damage($r);
        try {
            $r->fresh()->contact;
            $this->fail('Debe rechazar el dato que no se autentica.');
        } catch (DecryptException $e) {
            $this->assertSame('The MAC is invalid.', $e->getMessage());
        }
        $this->assertSame($cipher, DB::table('website_event_requests')->where('id', $r->id)->value('contact'));
    }

    public function test_legacy_platform_lists_unreadable_request_without_exposing_or_mutating_it_and_logs_only_metadata(): void
    {
        $r = $this->record();
        $cipher = $this->damage($r);
        $raw = DB::table('website_event_requests')->where('id', $r->id)->first();
        Log::spy();
        $this->actingAs($this->admin)->get('/panel/website?tab=requests&edit='.$r->id)->assertOk()->assertSee('Datos cifrados no disponibles')->assertSee('revisión de integridad necesaria')->assertDontSee('Nombre sensible sintético')->assertDontSee($cipher)->assertDontSee('name="assigned_to"', false);
        $this->assertEquals($raw, DB::table('website_event_requests')->where('id', $r->id)->first());
        Log::shouldHaveReceived('error')->with('encrypted_record.unavailable', \Mockery::on(fn ($context) => $context['record_id'] === $r->id && $context['fields'] === ['contact'] && ! str_contains(json_encode($context), $cipher) && ! str_contains(json_encode($context), 'Nombre sensible')))->once();
        $this->get('/panel/website?tab=availability')->assertOk();
    }

    public function test_mutations_are_blocked_before_status_history_or_business_records_change(): void
    {
        $r = $this->record();
        $cipher = $this->damage($r);
        $history = DB::table('website_request_history')->count();
        $this->actingAs($this->admin)->postJson('/panel/website/solicitudes/'.$r->id, ['revision' => 1, 'status' => 'reviewing'])->assertConflict()->assertJsonPath('code', 'ENCRYPTED_DATA_UNAVAILABLE')->assertJsonStructure(['reference']);
        $this->assertDatabaseHas('website_event_requests', ['id' => $r->id, 'status' => 'received', 'revision' => 1, 'contact' => $cipher]);
        $this->assertDatabaseCount('website_request_history', $history);
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_tampering_is_also_detected_and_never_converted_to_empty_valid_data(): void
    {
        $r = $this->record();
        $payload = json_decode(base64_decode($r->getRawOriginal('details')), true);
        $payload['mac'][0] = $payload['mac'][0] === '0' ? '1' : '0';
        $cipher = base64_encode(json_encode($payload));
        DB::table('website_event_requests')->where('id', $r->id)->update(['details' => $cipher]);
        $result = app(EncryptedRecordReader::class)->read($r->fresh(), ['contact', 'details']);
        $this->assertFalse($result['readable']);
        $this->assertSame([], $result['values']);
        $this->assertSame(['details'], $result['failed_fields']);
        $this->expectException(EncryptedDataUnavailable::class);
        app(EncryptedRecordReader::class)->requireReadable($r->fresh(), ['contact', 'details']);
    }

    public function test_configured_previous_key_can_read_without_rewriting_ciphertext_and_new_data_uses_current_key(): void
    {
        $r = $this->record();
        $current = app('encrypter')->getKey();
        $oldKey = random_bytes(32);
        $old = new Encrypter($oldKey, 'AES-256-CBC');
        $cipher = $old->encryptString(json_encode(['name' => 'Dato histórico de prueba', 'phone' => '3125550088']));
        DB::table('website_event_requests')->where('id', $r->id)->update(['contact' => $cipher]);
        // Isolated container instance, never .env, APP_KEY, real credentials or production rows.
        $this->app->instance('encrypter', (new Encrypter($current, 'AES-256-CBC'))->previousKeys([$oldKey]));
        Crypt::clearResolvedInstance('encrypter');
        $result = app(EncryptedRecordReader::class)->read($r->fresh(), ['contact', 'details']);
        $this->assertTrue($result['readable']);
        $this->assertSame('Dato histórico de prueba', $result['values']['contact']['name']);
        $this->assertSame($cipher, DB::table('website_event_requests')->where('id', $r->id)->value('contact'));
        $new = Crypt::encryptString('dato nuevo sintético');
        $this->assertSame('dato nuevo sintético', (new Encrypter($current, 'AES-256-CBC'))->decryptString($new));
        $this->expectException(DecryptException::class);
        $old->decryptString($new);
    }

    public function test_read_only_audit_reports_counts_and_never_outputs_secrets_or_ciphertexts(): void
    {
        $r = $this->record();
        $cipher = $this->damage($r);
        $key = config('app.key');
        $raw = DB::table('website_event_requests')->first();
        $exit = Artisan::call('security:encryption-audit', ['--json' => true]);
        $output = Artisan::output();
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $exit);
        $this->assertSame(1, $report['unreadable_fields']);
        $this->assertTrue($report['configuration']['round_trip_ok']);
        foreach ([$key, $cipher, 'Nombre sensible sintético', 'Secreto de otra clave', 'privado@example.test'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $output);
        }
        $this->assertEquals($raw, DB::table('website_event_requests')->first());
    }

    public function test_unhandled_decrypt_failure_returns_safe_503_even_in_debug_mode_and_sanitizes_logging(): void
    {
        config(['app.debug' => true]);
        $secret = 'sensitive-ciphertext-marker';
        Route::get('/test-encryption-failure', fn () => throw new DecryptException('The MAC is invalid. '.$secret))->name('test.encryption.failure');
        Log::spy();
        $this->getJson('/test-encryption-failure')->assertStatus(503)->assertJsonPath('code', 'ENCRYPTION_UNAVAILABLE')->assertDontSee($secret)->assertDontSee('trace')->assertHeader('Cache-Control', 'no-store, private');
        Log::shouldHaveReceived('error')->with('encryption.decryption_failed', \Mockery::on(fn ($context) => ! str_contains(json_encode($context), $secret) && ! isset($context['exception'])))->once();
    }

    public function test_unauthorized_view_does_not_inspect_or_reveal_failed_record(): void
    {
        $r = $this->record();
        $this->damage($r);
        $role = Role::create(['name' => 'sin-acceso', 'active' => true, 'permissions_configured' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550011']);
        Log::spy();
        $this->actingAs($user)->get('/panel/website?tab=requests&edit='.$r->id)->assertForbidden()->assertDontSee('ENC-');
        Log::shouldNotHaveReceived('error');
    }

    public function test_blade_wrapped_decrypt_failure_uses_same_safe_response_and_logging(): void
    {
        config(['app.debug' => true]);
        $cipher = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('Sensitive original plaintext');
        Route::get('/test-encryption-view', fn () => \Illuminate\Support\Facades\Blade::render('{{ \Illuminate\Support\Facades\Crypt::decryptString($cipher) }}', ['cipher' => $cipher]));
        Log::spy();
        $this->get('/test-encryption-view')->assertStatus(503)->assertSee('integridad')->assertDontSee($cipher)->assertDontSee('Sensitive original plaintext')->assertDontSee('trace');
        Log::shouldHaveReceived('error')->with('encryption.decryption_failed', \Mockery::on(fn ($context) => ! str_contains(json_encode($context), $cipher) && ! str_contains(json_encode($context), 'Sensitive original plaintext') && ! isset($context['exception'])))->once();
    }
}
