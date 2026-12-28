<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Payments\PaymentProviderAccounts;
use App\Services\Payments\PosPaymentSynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private int $location;

    private string $seller = '201';

    private array $orders = [];

    private string $providerStatus = 'created';

    private string $base = '/settings/integrations/mercadopago';

    private int $setupHttpStatus = 200;

    private array|string $setupResponse = [];

    private bool $setupConnectionFailure = false;

    private bool $setupWasSent = false;

    private bool $listFailureAfterSetup = false;

    private bool $listConnectionFailure = false;

    private string $terminalMode = 'PDV';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mercadopago.environment' => 'test', 'mercadopago.organization_key' => 'fixture-one', 'mercadopago.oauth_client_id' => 'synthetic-app', 'mercadopago.oauth_client_secret' => 'synthetic-secret', 'mercadopago.oauth_redirect_uri' => 'https://fixture.example/oauth/callback', 'mercadopago.oauth_webhook_secret' => 'synthetic-hook', 'mercadopago.access_token' => 'synthetic-legacy', 'mercadopago.seller_id' => '100', 'mercadopago.webhook_secret' => 'synthetic-legacy-hook', 'mercadopago.point_enabled' => true, 'pos.accounts.enabled' => true]);
        $role = Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550771']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Materiales']);
        $this->location = DB::table('inventory_locations')->insertGetId(['name' => 'Decoración', 'code' => 'DECOR-TEST', 'type' => 'warehouse', 'active' => true]);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Guirnalda de papel', 'description' => 'Decoración no pirotécnica', 'unit' => 'pz', 'sku' => 'PAPER-1', 'product_role_id' => 1, 'sale_price' => '20.00', 'is_sellable' => true, 'active' => true, 'tracks_inventory' => false, 'is_decoration' => true, 'requires_document_review' => false])->save();
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($request->url() === 'https://api.mercadopago.com/oauth/token') {
                return Http::response(['access_token' => 'synthetic-access-'.$this->seller, 'refresh_token' => 'synthetic-refresh-'.$this->seller, 'user_id' => (int) $this->seller, 'expires_in' => 3600, 'live_mode' => false]);
            }
            if (str_contains($request->url(), '/terminals/v1/setup')) {
                $this->setupWasSent = true;
                if ($this->setupConnectionFailure) {
                    throw new \Illuminate\Http\Client\ConnectionException('Synthetic transport failure; this raw exception must never be exposed.');
                }

                return Http::response($this->setupResponse, $this->setupHttpStatus, ['X-Request-Id' => 'mp-request-fixture']);
            }
            if (str_contains($request->url(), '/terminals/v1/list')) {
                if ($this->listConnectionFailure) {
                    throw new \Illuminate\Http\Client\ConnectionException('Synthetic list transport failure');
                }
                if ($this->setupWasSent && $this->listFailureAfterSetup) {
                    return Http::response(['error' => 'forbidden', 'message' => 'Terminal list denied.'], 403, ['X-Request-Id' => 'mp-list-fixture']);
                }

                return Http::response(['data' => ['terminals' => [['id' => 'NEWLAND_N950__SYNTHETIC', 'pos_id' => '22', 'store_id' => '11', 'operating_mode' => $this->terminalMode]]], 'paging' => ['total' => 1]]);
            }
            if ($request->url() === 'https://api.mercadopago.com/v1/orders' && $request->method() === 'POST') {
                $id = 'ORD-'.str_replace('-', '', $request->header('X-Idempotency-Key')[0]);
                $this->orders[$id] = $request->data();

                return Http::response(['id' => $id, 'status' => 'created', 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order='.$id], 201);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/refund')) {
                $this->providerStatus = 'refunded';

                return Http::response(['status' => 'refunded']);
            }
            $id = basename($request->url());
            if (isset($this->orders[$id]) && $request->method() === 'GET') {
                $body = $this->orders[$id];
                $amount = $body['transactions']['payments'][0]['amount'];

                return Http::response(['id' => $id, 'type' => 'point', 'external_reference' => $body['external_reference'], 'user_id' => $this->seller, 'currency' => 'MXN', 'status' => $this->providerStatus, 'status_detail' => $this->providerStatus, 'last_updated_date' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'config' => $body['config'], 'transactions' => ['payments' => [['id' => 'PAY-'.$id, 'amount' => $amount, 'status' => $this->providerStatus, 'status_detail' => $this->providerStatus === 'processed' ? 'accredited' : $this->providerStatus]]]]);
            }

            return Http::response([], 404);
        });
    }

    private function oauth(): array
    {
        $this->actingAs($this->admin, 'web');
        $this->assertTrue(app(\App\Services\Authorization\AuthorizationService::class)->allows($this->admin, 'settings.manage'), 'settings permission');
        $this->assertTrue(app(\App\Services\Authorization\AuthorizationService::class)->allows($this->admin, 'payments.accounts.link'), 'link permission');
        $response = $this->post($this->base.'/connect')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->withCookie(config('session.cookie'), session()->getId());

        return $params;
    }

    private function connected(): int
    {
        $params = $this->oauth();
        $this->get($this->base.'/callback?'.http_build_query(['state' => $params['state'], 'code' => 'synthetic-code']))->assertRedirect();
        $account = app(PaymentProviderAccounts::class)->query()->where('external_user_id', $this->seller)->firstOrFail();
        $this->post($this->base.'/accounts/'.$account->id.'/activate', ['confirm' => '1', 'expected_active_id' => app(PaymentProviderAccounts::class)->selectedId()])->assertRedirect();

        return $account->id;
    }

    private function ready(): array
    {
        $account = $this->connected();
        $this->post($this->base.'/accounts/'.$account.'/synchronize')->assertRedirect();
        $this->actingAs($this->admin, 'api');
        $register = $this->postJson('/api/cashier/registers', ['name' => 'Caja decoración', 'location_id' => $this->location])->assertOk()->json('data');
        $this->postJson('/api/cashier/shifts', ['uuid' => (string) Str::uuid(), 'register_id' => $register['id'], 'opening_cents' => 0])->assertOk();
        $terminal = DB::table('payment_terminals')->first();
        $this->actingAs($this->admin, 'web')->put($this->base.'/terminals/'.$terminal->id, ['register_id' => $register['id'], 'active' => true])->assertRedirect();
        $this->actingAs($this->admin, 'api');

        return $this->draftAccount();
    }

    private function draftAccount(): array
    {
        $a = $this->postJson('/api/cashier/accounts', ['uuid' => (string) Str::uuid(), 'request_id' => (string) Str::uuid(), 'location_id' => $this->location])->assertOk()->json('data');

        return $this->putJson('/api/cashier/accounts/'.$a['uuid'], ['revision' => $a['revision'], 'request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'location_id' => $this->location, 'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->product->id, 'price_tier' => 'unit', 'quantity' => '1', 'unit_price' => '20.00', 'reference_price' => '20.00', 'price_state' => 'registered', 'captured_name' => $this->product->name]]])->assertOk()->json('data');
    }

    public function test_oauth_uses_pkce_one_time_state_encrypted_credentials_and_explicit_seller_switch(): void
    {
        $params = $this->oauth();
        $this->assertSame('S256', $params['code_challenge_method']);
        $url = $this->base.'/callback?'.http_build_query(['state' => $params['state'], 'code' => 'synthetic-code']);
        $this->get($url)->assertRedirect();
        $accounts = app(PaymentProviderAccounts::class);
        $this->assertNull($accounts->active());
        $manual = $accounts->query()->where('external_user_id', '100')->firstOrFail();
        $this->assertSame('manual', $manual->auth_type);
        $this->assertSame('synthetic-legacy', Crypt::decryptString($manual->legacy_access_token));
        $oauth = $accounts->query()->where('external_user_id', '201')->firstOrFail();
        $this->assertNotSame('synthetic-access-201', $oauth->access_token);
        $this->get($url)->assertForbidden();
        $this->post($this->base.'/accounts/'.$oauth->id.'/activate', ['confirm' => '1'])->assertRedirect();
        $this->assertSame($oauth->id, $accounts->active()->id);
        $this->get($this->base)->assertOk()->assertDontSee('synthetic-access')->assertDontSee('synthetic-refresh')->assertSee('Terminales Point');
    }

    public function test_same_manual_seller_migrates_without_duplicate_or_erasing_old_credentials(): void
    {
        $this->seller = '100';
        $params = $this->oauth();
        $this->get($this->base.'/callback?'.http_build_query(['state' => $params['state'], 'code' => 'synthetic-code']))->assertRedirect();
        $this->assertDatabaseCount('payment_provider_accounts', 1);
        $account = app(PaymentProviderAccounts::class)->active();
        $this->assertSame('oauth', $account->auth_type);
        $this->assertSame('synthetic-legacy', Crypt::decryptString($account->legacy_access_token));
    }

    public function test_invalid_and_denied_callbacks_preserve_existing_account(): void
    {
        $this->actingAs($this->admin, 'web')->get($this->base.'/callback?state='.str_repeat('a', 64).'&code=invalid')->assertForbidden();
        $params = $this->oauth();
        $this->get($this->base.'/callback?'.http_build_query(['state' => $params['state'], 'error' => 'access_denied']))->assertRedirect()->assertSessionHas('integration_error');
        $this->assertDatabaseMissing('payment_provider_accounts', ['auth_type' => 'oauth']);
        Http::assertNothingSent();
    }

    public function test_refresh_is_pinned_and_reserved_refresh_is_never_sent_twice(): void
    {
        $id = $this->connected();
        DB::table('payment_provider_accounts')->where('id', $id)->update(['expires_at' => now()->subMinute()]);
        $token = app(PaymentProviderAccounts::class)->token($id);
        $this->assertSame('synthetic-access-201', $token);
        $this->assertSame($token, app(PaymentProviderAccounts::class)->token($id));
        $calls = Http::recorded(fn ($r) => ($r['grant_type'] ?? '') === 'refresh_token');
        $this->assertCount(1, $calls);
        DB::table('payment_provider_accounts')->where('id', $id)->update(['expires_at' => now()->subMinute(), 'refresh_owner' => (string) Str::uuid()]);
        try {
            app(PaymentProviderAccounts::class)->token($id);
            $this->fail('Expected a reserved refresh to be rejected.');
        } catch (\App\Services\Inventory\InventoryException $e) {
            $this->assertSame('MP_REFRESH_PENDING', $e->errorCode);
        }
        $this->assertCount(1, Http::recorded(fn ($r) => ($r['grant_type'] ?? '') === 'refresh_token'));
    }

    public function test_point_sends_exact_amount_and_verifies_before_finalizing_once_without_cash(): void
    {
        $this->product->forceFill(['tracks_inventory' => true])->save();
        app(\App\Services\Inventory\InventoryMovementService::class)->record($this->product->id, 10, null, $this->location, 'adjustment_in', $this->admin->id, 'Saldo sintético de decoración');
        $a = $this->ready();
        $this->getJson('/api/cashier/decoration-payments/state')->assertOk()->assertJsonPath('data.point_enabled', true)->assertJsonPath('data.terminal.external_id', 'NEWLAND_N950__SYNTHETIC')->assertJsonPath('data.terminal.location_id', $this->location);
        $body = ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']];
        $path = '/api/cashier/drafts/'.$a['uuid'].'/point-payment';
        $payment = $this->postJson($path, $body)->assertOk()->assertJsonPath('data.payment_channel', 'point')->assertJsonPath('data.amount_cents', 2000)->json('data');
        $this->postJson($path, $body)->assertOk()->assertJsonPath('data.uuid', $payment['uuid']);
        $this->assertDatabaseCount('sales', 0);
        $this->assertCount(1, $this->orders);
        $this->assertSame('20.00', array_values($this->orders)[0]['transactions']['payments'][0]['amount']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/orders') && $r->hasHeader('Authorization', 'Bearer synthetic-access-201'));
        $intent = DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->firstOrFail();
        $this->providerStatus = 'at_terminal';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->assertDatabaseCount('sales', 0);
        $this->providerStatus = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        app(PosPaymentSynchronizer::class)->refresh(DB::table('pos_payment_intents')->find($intent->id));
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseHas('pos_payment_intents', ['id' => $intent->id, 'status' => 'approved', 'active_terminal_id' => null]);
        $receipt = json_decode(DB::table('cashier_receipts')->value('receipt'), true);
        $this->assertSame(0, $receipt['cash_received_cents']);
        $this->assertSame(9.0, (float) DB::table('inventory_balances')->where('product_id', $this->product->id)->value('quantity'));
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_decoration_mark_does_not_admit_regulated_or_pyrotechnic_items(): void
    {
        $a = $this->ready();
        foreach ([['requires_document_review' => true], ['requires_document_review' => false, 'shots' => '100'], ['shots' => null, 'caliber' => '0.8'], ['caliber' => null, 'is_decoration' => false]] as $change) {
            $this->product->forceFill($change)->save();
            $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertUnprocessable();
        }
        $this->assertDatabaseCount('pos_payment_intents', 0);
        $this->assertCount(0, $this->orders);
    }

    public function test_credentials_are_isolated_by_organization_and_permissions(): void
    {
        $id = $this->connected();
        config(['mercadopago.organization_key' => 'fixture-two']);
        $this->assertNull(app(PaymentProviderAccounts::class)->active());
        $this->actingAs($this->admin, 'web')->post($this->base.'/accounts/'.$id.'/activate', ['confirm' => '1'])->assertNotFound();
        config(['mercadopago.organization_key' => 'fixture-one']);
        $role = Role::create(['name' => 'no_payment_access', 'permissions_configured' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550772']);
        $this->actingAs($user, 'web')->post($this->base.'/connect')->assertForbidden();
        $this->get($this->base)->assertForbidden();
    }

    public function test_terminal_busy_and_verified_rejection_preserve_safe_retries(): void
    {
        $a = $this->ready();
        $b = $this->draftAccount();
        $key = (string) Str::uuid();
        $body = ['request_id' => $key, 'revision' => $a['revision']];
        $first = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', $body)->assertOk()->json('data');
        $this->postJson('/api/cashier/drafts/'.$b['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $b['revision']])->assertUnprocessable();
        $this->assertCount(1, $this->orders);
        $this->providerStatus = 'failed';
        app(PosPaymentSynchronizer::class)->refresh(DB::table('pos_payment_intents')->where('uuid', $first['uuid'])->first());
        $this->postJson('/api/cashier/drafts/'.$b['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $b['revision']])->assertOk();
        $this->assertCount(2, $this->orders);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_disconnect_and_account_switch_do_not_change_the_original_payment_credentials(): void
    {
        $a = $this->ready();
        $payment = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->json('data');
        $intent = DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->first();
        $original = $intent->provider_account_id;
        app(PaymentProviderAccounts::class)->disconnect($original);
        $this->assertNull(app(PaymentProviderAccounts::class)->active());
        $this->providerStatus = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('pos_payment_intents', ['id' => $intent->id, 'provider_account_id' => $original, 'status' => 'approved']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/'.$intent->provider_order_id) && $r->hasHeader('Authorization', 'Bearer synthetic-access-201'));
    }

    public function test_refresh_timeout_requires_reconnection_without_using_manual_credentials(): void
    {
        $id = $this->connected();
        DB::table('payment_provider_accounts')->where('id', $id)->update(['expires_at' => now()->subMinute()]);
        Http::fake(['https://api.mercadopago.com/oauth/token' => fn () => throw new \Illuminate\Http\Client\ConnectionException('synthetic timeout')]);
        foreach (['MP_REFRESH_RECONNECT', 'MP_RECONNECT_REQUIRED'] as $expected) {
            try {
                app(PaymentProviderAccounts::class)->token($id);
                $this->fail('Expected reconnection.');
            } catch (\App\Services\Inventory\InventoryException $e) {
                $this->assertSame($expected, $e->errorCode);
            }
        }
        $this->assertDatabaseHas('payment_provider_accounts', ['id' => $id, 'status' => 'refresh_unknown']);
        Http::assertNotSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer synthetic-legacy'));
    }

    public function test_production_is_not_enabled_by_a_decoration_mark_or_browser_amount(): void
    {
        $a = $this->ready();
        config(['mercadopago.environment' => 'production', 'mercadopago.production_authorized' => false]);
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision'], 'amount_cents' => 1])->assertUnprocessable();
        $this->assertCount(0, $this->orders);
        config(['mercadopago.environment' => 'test']);
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision'], 'amount_cents' => 1])->assertOk()->assertJsonPath('data.amount_cents', 2000);
    }

    public function test_refund_is_verified_and_idempotent_and_does_not_mutate_inventory_or_cash(): void
    {
        $a = $this->ready();
        $payment = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->json('data');
        $this->providerStatus = 'processed';
        app(PosPaymentSynchronizer::class)->refresh(DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->first());
        $body = ['request_id' => (string) Str::uuid(), 'reason' => 'Devolución acordada'];
        $path = '/api/cashier/qr-payments/'.$payment['uuid'].'/refund';
        $this->postJson($path, $body)->assertOk()->assertJsonPath('data.status', 'refunded');
        $this->postJson($path, $body)->assertOk();
        $this->assertDatabaseCount('payment_refunds', 1);
        $this->assertDatabaseHas('payment_refunds', ['status' => 'confirmed', 'amount_cents' => 2000, 'authorized_by' => $this->admin->id]);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->getJson('/api/cashier/qr-payments/report?method=point')->assertOk()->assertJsonPath('data.summary.refunded_electronic_cents', 2000);
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/refund')));
    }

    public function test_token_environment_and_callback_session_are_checked(): void
    {
        $params = $this->oauth();
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->get($this->base.'/callback?'.http_build_query(['state' => $params['state'], 'code' => 'synthetic-code']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_point_identity_terminal_and_transaction_status_are_verified_independently(): void
    {
        $a = $this->ready();
        $payment = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->json('data');
        $intent = DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->first();
        $this->providerStatus = 'processed';
        $data = app(\App\Services\Payments\MercadoPagoClient::class)->order($intent->provider_order_id, $intent->provider_account_id);
        foreach ([['user_id' => '999'], ['config' => ['point' => ['terminal_id' => 'WRONG']]], ['transactions' => ['payments' => [['id' => 'PAY', 'amount' => '0.01', 'status' => 'processed', 'status_detail' => 'accredited']]]]] as $change) {
            app(PosPaymentSynchronizer::class)->accept($intent->provider_order_id, array_replace($data, $change));
            $this->assertDatabaseCount('sales', 0);
        }
        $contradictory = array_replace($data, ['status' => 'failed', 'status_detail' => 'failed']);
        app(PosPaymentSynchronizer::class)->accept($intent->provider_order_id, $contradictory);
        $this->assertDatabaseHas('pos_payment_intents', ['id' => $intent->id, 'status' => 'reconciliation_required', 'active_terminal_id' => $intent->terminal_id]);
        $this->assertDatabaseCount('sales', 0);
        app(PosPaymentSynchronizer::class)->accept($intent->provider_order_id, $data);
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_mixed_point_collects_only_its_electronic_component(): void
    {
        $a = $this->ready();
        $payment = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision'], 'cash_component_cents' => 500, 'transfer_component_cents' => 300, 'transfer_reference' => 'FIXTURE-BANK'])->assertOk()->assertJsonPath('data.amount_cents', 1200)->json('data');
        $this->providerStatus = 'processed';
        app(PosPaymentSynchronizer::class)->refresh(DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->first());
        $this->assertDatabaseCount('sales', 0);
        $path = '/api/cashier/qr-payments/'.$payment['uuid'].'/finalize';
        $body = ['cash_received_cents' => 1000, 'transfer_received_cents' => 300, 'transfer_reference' => 'FIXTURE-BANK'];
        $this->postJson($path, $body)->assertOk();
        $this->postJson($path, $body)->assertOk();
        $this->assertDatabaseCount('sales', 1);
        $receipt = json_decode(DB::table('cashier_receipts')->value('receipt'), true);
        $this->assertSame('point', $receipt['payment_channel']);
        $this->assertSame(1200, $receipt['other_cents']);
        $this->assertSame(500, $receipt['change_cents']);
        $shift = DB::table('pos_shifts')->first();
        $this->getJson('/api/cashier/shifts/'.$shift->id)->assertOk()->assertJsonPath('data.mercadopago_point_cents', 1200)->assertJsonPath('data.mercadopago_qr_cents', 0)->assertJsonPath('data.expected_now_cents', 500);
    }

    public function test_lost_creation_response_reuses_the_original_key_and_body(): void
    {
        $a = $this->ready();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        $calls = [];
        Http::fake(function ($r) use (&$calls) {
            $calls[] = ['key' => $r->header('X-Idempotency-Key')[0], 'body' => $r->data()];
            if (count($calls) === 1) {
                throw new \Illuminate\Http\Client\ConnectionException('synthetic response lost');
            }

            return Http::response(['id' => 'ORD-RECOVERED'], 201);
        });
        $body = ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']];
        $path = '/api/cashier/drafts/'.$a['uuid'].'/point-payment';
        $this->postJson($path, $body)->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->postJson($path, $body)->assertOk()->assertJsonPath('data.status', 'created');
        $this->assertCount(2, $calls);
        $this->assertSame($calls[0], $calls[1]);
        $this->assertDatabaseCount('pos_payment_intents', 1);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_a_mixed_cart_cannot_charge_even_the_decoration_component_if_it_contains_pyrotechnics(): void
    {
        $a = $this->ready();
        $other = $this->product->replicate();
        $other->forceFill(['name' => 'Artículo regulado de prueba', 'sku' => 'BLOCKED-FIXTURE', 'shots' => '100'])->save();
        $items = [];
        foreach ([$this->product, $other] as $p) {
            $items[] = ['line_uuid' => (string) Str::uuid(), 'product_id' => $p->id, 'price_tier' => 'unit', 'quantity' => '1', 'unit_price' => '20.00', 'reference_price' => '20.00', 'price_state' => 'registered', 'captured_name' => $p->name];
        }
        $updated = $this->putJson('/api/cashier/accounts/'.$a['uuid'], ['revision' => $a['revision'], 'request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'location_id' => $this->location, 'items' => $items])->assertOk()->json('data');
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $updated['revision'], 'cash_component_cents' => 2000])->assertUnprocessable();
        $this->assertCount(0, $this->orders);
        $this->assertDatabaseCount('pos_payment_intents', 0);
    }

    public function test_manual_credentials_do_not_enable_point_or_assume_a_test_environment(): void
    {
        $this->actingAs($this->admin, 'web');
        $account = app(PaymentProviderAccounts::class)->importManual();
        $this->assertSame('legacy', $account->status);
        $this->postJson($this->base.'/accounts/'.$account->id.'/activate', ['confirm' => '1'])->assertUnprocessable();
        $this->assertNull(app(PaymentProviderAccounts::class)->active());
        Http::assertNothingSent();
    }

    public function test_additive_schema_rollback_preserves_legacy_sales_in_an_isolated_database(): void
    {
        $id = DB::table('sales')->insertGetId(['client_name' => 'Venta sintética anterior', 'client_email' => '', 'client_phone' => '', 'date' => '2026-12-01', 'status' => 'completed', 'total' => '12.34']);
        $migration = require database_path('migrations/2027_01_12_000002_add_provider_accounts_and_point.php');
        $migration->down();
        $this->assertDatabaseHas('sales', ['id' => $id, 'total' => '12.34']);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('pos_payment_intents', 'provider_account_id'));
        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('pos_payment_intents', 'provider_account_id'));
        $this->assertDatabaseHas('sales', ['id' => $id, 'total' => '12.34']);
    }

    public function test_a_late_regulatory_change_retains_verified_payment_without_delivering_the_sale(): void
    {
        $a = $this->ready();
        $payment = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->json('data');
        $this->product->forceFill(['requires_document_review' => true])->save();
        $this->providerStatus = 'processed';
        app(PosPaymentSynchronizer::class)->refresh(DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->first());
        $this->assertDatabaseCount('sales', 0);
        $intent = DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->first();
        $this->assertNotNull($intent->paid_at);
        $this->assertSame('approved', $intent->status);
        $this->assertSame('PAYMENT_PRODUCT_NOT_ELIGIBLE', $intent->reconciliation_reason);
    }

    public function test_other_organization_cannot_read_an_active_payment_or_treat_it_as_an_unpaid_draft(): void
    {
        $a = $this->ready();
        $payment = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->json('data');
        config(['mercadopago.organization_key' => 'fixture-other']);
        $this->getJson('/api/cashier/qr-payments/'.$payment['uuid'])->assertNotFound();
        $this->getJson('/api/cashier/qr-payments/report?method=point')->assertOk()->assertJsonCount(0, 'data.payments.data');
        $this->expectException(\Illuminate\Database\RecordNotFoundException::class);
        app(\App\Services\Payments\PosPaymentService::class)->forDraft(DB::table('pos_drafts')->where('uuid', $a['uuid'])->value('id'));
    }

    public function test_terminal_controls_do_not_depend_on_the_last_account_in_the_screen(): void
    {
        $this->ready();
        DB::table('payment_provider_accounts')->insert(app(PaymentProviderAccounts::class)->scope() + ['external_user_id' => '300', 'auth_type' => 'manual', 'status' => 'legacy', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin, 'web')->get($this->base)->assertOk()->assertSee('Guardar asignación')->assertDontSee('Configurar modo PDV');
    }

    public function test_removing_terminal_releases_register_and_preserves_sale_history(): void
    {
        $a = $this->ready();
        $payment = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->json('data');
        $intent = DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->firstOrFail();
        $this->providerStatus = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $sales = DB::table('sales')->count();
        $requests = count(Http::recorded());
        $this->actingAs($this->admin, 'web')->delete($this->base.'/terminals/'.$intent->terminal_id, ['confirm' => '1'])->assertRedirect();
        $terminal = DB::table('payment_terminals')->find($intent->terminal_id);
        $this->assertNotNull($terminal->archived_at);
        $this->assertNull($terminal->register_id);
        $this->assertFalse((bool) $terminal->active);
        $this->assertSame($sales, DB::table('sales')->count());
        $this->assertDatabaseHas('pos_payment_intents', ['id' => $intent->id, 'terminal_id' => $terminal->id, 'status' => 'approved']);
        $this->assertSame($requests, count(Http::recorded()));
        $this->get($this->base)->assertOk()->assertViewHas('terminals', fn ($rows) => $rows->isEmpty())->assertViewHas('transactions', fn ($rows) => $rows->contains('uuid', $payment['uuid']));
        $this->actingAs($this->admin, 'api')->getJson('/api/cashier/qr-payments/'.$payment['uuid'])->assertOk()->assertJsonPath('data.uuid', $payment['uuid']);
        $this->actingAs($this->admin, 'web')->delete($this->base.'/terminals/'.$terminal->id, ['confirm' => '1'])->assertRedirect();
        $this->delete($this->base.'/accounts/'.$intent->provider_account_id, ['confirm' => '1'])->assertRedirect();
        $this->get($this->base)->assertOk()->assertViewHas('transactions', fn ($rows) => $rows->contains('uuid', $payment['uuid']));
        $this->actingAs($this->admin, 'api')->getJson('/api/cashier/qr-payments/'.$payment['uuid'])->assertOk()->assertJsonPath('data.uuid', $payment['uuid']);
    }

    public function test_removing_account_clears_active_selection_and_terminal_assignments_without_deleting_credentials(): void
    {
        $a = $this->ready();
        $account = app(PaymentProviderAccounts::class)->active();
        $requests = count(Http::recorded());
        $this->actingAs($this->admin, 'web')->delete($this->base.'/accounts/'.$account->id, ['confirm' => '1'])->assertRedirect();
        $removed = app(PaymentProviderAccounts::class)->account($account->id);
        $this->assertNotNull($removed->archived_at);
        $this->assertSame($account->access_token, $removed->access_token);
        $this->assertNull(app(PaymentProviderAccounts::class)->selectedId());
        $this->assertNull(app(PaymentProviderAccounts::class)->active());
        $terminal = DB::table('payment_terminals')->where('account_id', $account->id)->first();
        $this->assertNotNull($terminal->archived_at);
        $this->assertNull($terminal->register_id);
        $this->assertSame($requests, count(Http::recorded()));
        $this->get($this->base)->assertOk()->assertViewHas('accounts', fn ($rows) => ! $rows->contains('id', $account->id))->assertViewHas('archivedAccounts', fn ($rows) => $rows->contains('id', $account->id));
        $this->postJson($this->base.'/accounts/'.$account->id.'/activate', ['confirm' => '1'])->assertUnprocessable();
        $this->actingAs($this->admin, 'api')->getJson('/api/cashier/decoration-payments/state')->assertOk()->assertJsonPath('data.terminal', null);
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertUnprocessable();
        $this->assertDatabaseCount('pos_payment_intents', 0);
    }

    public function test_removal_rejects_pending_payments_without_releasing_the_terminal_or_account(): void
    {
        $a = $this->ready();
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk();
        $account = app(PaymentProviderAccounts::class)->active();
        $terminal = DB::table('payment_terminals')->first();
        $this->actingAs($this->admin, 'web')->deleteJson($this->base.'/terminals/'.$terminal->id, ['confirm' => '1'])->assertUnprocessable();
        $this->deleteJson($this->base.'/accounts/'.$account->id, ['confirm' => '1'])->assertUnprocessable();
        $this->assertNull(DB::table('payment_terminals')->find($terminal->id)->archived_at);
        $this->assertSame($terminal->register_id, DB::table('payment_terminals')->find($terminal->id)->register_id);
        $this->assertSame($account->id, app(PaymentProviderAccounts::class)->selectedId());
    }

    public function test_removal_requires_confirmation_permissions_and_matching_organization(): void
    {
        $this->ready();
        $account = app(PaymentProviderAccounts::class)->active();
        $terminal = DB::table('payment_terminals')->first();
        $this->actingAs($this->admin, 'web')->deleteJson($this->base.'/accounts/'.$account->id)->assertUnprocessable();
        $this->deleteJson($this->base.'/terminals/'.$terminal->id)->assertUnprocessable();
        config(['mercadopago.organization_key' => 'other-fixture']);
        $this->deleteJson($this->base.'/accounts/'.$account->id, ['confirm' => '1'])->assertNotFound();
        $this->deleteJson($this->base.'/terminals/'.$terminal->id, ['confirm' => '1'])->assertNotFound();
        config(['mercadopago.organization_key' => 'fixture-one']);
        $role = Role::create(['name' => 'no_removal_access', 'permissions_configured' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550999']);
        $this->actingAs($user, 'web')->deleteJson($this->base.'/accounts/'.$account->id, ['confirm' => '1'])->assertForbidden();
        $this->deleteJson($this->base.'/terminals/'.$terminal->id, ['confirm' => '1'])->assertForbidden();
        $this->assertNull(DB::table('payment_terminals')->find($terminal->id)->archived_at);
    }

    public function test_removed_terminals_do_not_reappear_after_synchronizing_and_a_new_authorization_can_restore_the_account(): void
    {
        $this->ready();
        $account = app(PaymentProviderAccounts::class)->active();
        $terminal = DB::table('payment_terminals')->first();
        $this->actingAs($this->admin, 'web')->delete($this->base.'/terminals/'.$terminal->id, ['confirm' => '1'])->assertRedirect();
        $this->post($this->base.'/accounts/'.$account->id.'/synchronize')->assertRedirect();
        $this->assertNotNull(DB::table('payment_terminals')->find($terminal->id)->archived_at);
        $this->assertDatabaseCount('payment_terminals', 1);
        $this->get($this->base)->assertOk()->assertViewHas('terminals', fn ($rows) => $rows->isEmpty());
        $this->delete($this->base.'/accounts/'.$account->id, ['confirm' => '1'])->assertRedirect();
        $this->assertSame($account->id, $this->connected());
        $this->assertNull(app(PaymentProviderAccounts::class)->account($account->id)->archived_at);
    }

    public function test_removal_rejects_a_terminal_configuration_in_progress(): void
    {
        $this->ready();
        $account = app(PaymentProviderAccounts::class)->active();
        $terminal = DB::table('payment_terminals')->first();
        DB::table('payment_terminals')->where('id', $terminal->id)->update(['configuring' => true]);
        $this->actingAs($this->admin, 'web')->deleteJson($this->base.'/accounts/'.$account->id, ['confirm' => '1'])->assertUnprocessable();
        $this->deleteJson($this->base.'/terminals/'.$terminal->id, ['confirm' => '1'])->assertUnprocessable();
        $this->assertNull(DB::table('payment_provider_accounts')->find($account->id)->archived_at);
    }

    public function test_archive_migration_preserves_existing_account_data_on_rollback_and_reapply(): void
    {
        $id = $this->connected();
        $before = app(PaymentProviderAccounts::class)->account($id);
        $migration = require database_path('migrations/2027_01_12_000003_add_payment_integration_archives.php');
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('payment_provider_accounts', 'archived_at'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('payment_terminals', 'archived_at'));
        $this->assertDatabaseHas('payment_provider_accounts', ['id' => $id, 'access_token' => $before->access_token]);
        $migration->up();
        $this->assertNull(app(PaymentProviderAccounts::class)->account($id)->archived_at);
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('payment_terminals', 'archived_at'));
    }

    public function test_removed_terminal_can_be_restored_without_automatically_reassigning_or_enabling_it(): void
    {
        $this->ready();
        $terminal = DB::table('payment_terminals')->first();
        $this->actingAs($this->admin, 'web')->delete($this->base.'/terminals/'.$terminal->id, ['confirm' => '1'])->assertRedirect();
        $this->get($this->base)->assertOk()->assertViewHas('archivedTerminals', fn ($rows) => $rows->contains('id', $terminal->id));
        $this->postJson($this->base.'/terminals/'.$terminal->id.'/restore')->assertUnprocessable();
        config(['mercadopago.organization_key' => 'other-fixture']);
        $this->postJson($this->base.'/terminals/'.$terminal->id.'/restore', ['confirm' => '1'])->assertNotFound();
        config(['mercadopago.organization_key' => 'fixture-one']);
        $requests = count(Http::recorded());
        $this->post($this->base.'/terminals/'.$terminal->id.'/restore', ['confirm' => '1'])->assertRedirect();
        $restored = DB::table('payment_terminals')->find($terminal->id);
        $this->assertNull($restored->archived_at);
        $this->assertNull($restored->register_id);
        $this->assertFalse((bool) $restored->active);
        $this->assertFalse((bool) $restored->available);
        $this->assertSame($requests, count(Http::recorded()));
        $this->get($this->base)->assertOk()->assertViewHas('terminals', fn ($rows) => $rows->contains('id', $terminal->id));
    }

    public function test_pdv_provider_rejection_exposes_http_code_detail_and_safe_support_reference(): void
    {
        $this->ready();
        $terminal = DB::table('payment_terminals')->first();
        $this->setupHttpStatus = 403;
        $this->setupResponse = ['error' => 'operation_denied', 'message' => 'Provider denied this operation.', 'cause' => [['code' => 'terminal_denied', 'description' => 'Additional explanation from provider.']]];
        $path = $this->base.'/terminals/'.$terminal->id.'/pdv';
        $this->actingAs($this->admin, 'web')->postJson($path, ['confirm' => '1'])->assertUnprocessable()
            ->assertJsonPath('code', 'MP_TERMINAL_PROVIDER_REJECTED')
            ->assertJsonPath('errors.provider.http_status', 403)
            ->assertJsonPath('errors.provider.provider_code', 'operation_denied')
            ->assertJsonPath('errors.provider.provider_message', 'Provider denied this operation.')
            ->assertJsonPath('errors.provider.request_id', 'mp-request-fixture');
        $this->assertFalse((bool) DB::table('payment_terminals')->find($terminal->id)->configuring);
        $this->from($this->base)->post($path, ['confirm' => '1'])->assertRedirect($this->base)
            ->assertSessionHas('integration_diagnostic.http_status', 403);
        $this->get($this->base)->assertOk()->assertSee('Respuesta HTTP')->assertSee('operation_denied')->assertSee('Provider denied this operation.')->assertSee('mp-request-fixture');
    }

    public function test_pdv_error_diagnostics_never_expose_secrets_or_unstructured_response_bodies(): void
    {
        $this->ready();
        $terminal = DB::table('payment_terminals')->first();
        $this->setupHttpStatus = 400;
        $this->setupResponse = ['code' => 'bad_request', 'message' => 'Authorization: Bearer synthetic-access-201 client_secret=synthetic-secret refresh_token="private-refresh-fixture" <img src=x onerror=alert(1)>', 'access_token' => 'unlisted-private-field'];
        $this->actingAs($this->admin, 'web')->postJson($this->base.'/terminals/'.$terminal->id.'/pdv', ['confirm' => '1'])->assertUnprocessable()
            ->assertDontSee('synthetic-access-201')->assertDontSee('synthetic-secret')->assertDontSee('private-refresh-fixture')->assertDontSee('unlisted-private-field')->assertDontSee('<img', false);
        $this->setupHttpStatus = 502;
        $this->setupResponse = '<html>private-response-body-fixture</html>';
        $this->postJson($this->base.'/terminals/'.$terminal->id.'/pdv', ['confirm' => '1'])->assertStatus(503)
            ->assertJsonPath('errors.provider.http_status', 502)->assertJsonPath('errors.provider.provider_message', '')->assertDontSee('private-response-body-fixture');
    }

    public function test_pdv_connection_failure_is_unknown_and_does_not_expose_the_transport_exception(): void
    {
        $this->ready();
        $terminal = DB::table('payment_terminals')->first();
        $this->setupConnectionFailure = true;
        $this->actingAs($this->admin, 'web')->postJson($this->base.'/terminals/'.$terminal->id.'/pdv', ['confirm' => '1'])->assertStatus(503)
            ->assertJsonPath('code', 'MP_TERMINAL_CONNECTION_UNKNOWN')->assertJsonPath('errors.provider.http_status', null)
            ->assertSee('resultado no est')->assertDontSee('Synthetic transport failure');
        $current = DB::table('payment_terminals')->find($terminal->id);
        $this->assertFalse((bool) $current->configuring);
        $this->assertFalse((bool) $current->available);
    }

    public function test_pdv_success_followed_by_sync_failure_is_distinguished_from_setup_rejection(): void
    {
        $this->ready();
        $terminal = DB::table('payment_terminals')->first();
        $this->listFailureAfterSetup = true;
        $this->actingAs($this->admin, 'web')->postJson($this->base.'/terminals/'.$terminal->id.'/pdv', ['confirm' => '1'])->assertUnprocessable()
            ->assertJsonPath('code', 'MP_TERMINAL_VERIFICATION_FAILED')->assertJsonPath('errors.provider.setup_accepted', true)
            ->assertJsonPath('errors.provider.operation', 'Consultar terminales')->assertJsonPath('errors.provider.http_status', 403);
        $this->assertFalse((bool) DB::table('payment_terminals')->find($terminal->id)->configuring);
    }

    public function test_pdv_http_success_does_not_claim_mode_confirmed_when_list_still_reports_standalone(): void
    {
        $this->ready();
        $terminal = DB::table('payment_terminals')->first();
        $this->terminalMode = 'STANDALONE';
        $this->actingAs($this->admin, 'web')->postJson($this->base.'/terminals/'.$terminal->id.'/pdv', ['confirm' => '1'])->assertStatus(409)
            ->assertJsonPath('code', 'MP_TERMINAL_MODE_UNCONFIRMED')->assertJsonPath('errors.provider.setup_accepted', true)
            ->assertJsonPath('errors.provider.provider_message', 'Modo informado por la última consulta: STANDALONE.');
        $this->assertDatabaseHas('payment_terminals', ['id' => $terminal->id, 'operating_mode' => 'STANDALONE', 'configuring' => false]);
    }

    public function test_terminal_list_connection_failure_preserves_previous_configuration(): void
    {
        $this->ready();
        $terminal = DB::table('payment_terminals')->first();
        $this->listConnectionFailure = true;
        $this->actingAs($this->admin, 'web')->postJson($this->base.'/accounts/'.$terminal->account_id.'/synchronize')->assertStatus(503)
            ->assertJsonPath('code', 'MP_TERMINAL_CONNECTION_UNKNOWN')->assertJsonPath('errors.provider.operation', 'Consultar terminales');
        $this->assertDatabaseHas('payment_terminals', ['id' => $terminal->id, 'available' => true, 'register_id' => $terminal->register_id]);
    }

    public function test_pdv_success_is_reported_only_after_list_confirms_the_mode(): void
    {
        $this->ready();
        $terminal = DB::table('payment_terminals')->first();
        $this->actingAs($this->admin, 'web')->post($this->base.'/terminals/'.$terminal->id.'/pdv', ['confirm' => '1'])->assertRedirect()->assertSessionHas('integration_status');
        $this->assertDatabaseHas('payment_terminals', ['id' => $terminal->id, 'operating_mode' => 'PDV', 'available' => true, 'configuring' => false]);
    }
}
