<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Payments\PosPaymentSynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosQrPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private int $location;

    private Product $product;

    private array $orders = [];

    private array $states = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['pos.accounts.enabled' => true, 'mercadopago.enabled' => true, 'mercadopago.pos_enabled' => true, 'mercadopago.access_token' => 'synthetic-test-token', 'mercadopago.webhook_secret' => 'synthetic-webhook-secret', 'mercadopago.seller_id' => '501']);
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->seller = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550201']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->seller, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $this->location = Data::insert('inventory_locations', ['name' => 'QR sintético', 'code' => 'SYNTH-QR', 'type' => 'warehouse']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Artículo sintético QR', 'sku' => 'QR-SYNTH-001', 'description' => 'Fixture no comercial', 'unit' => 'pza', 'product_role_id' => 1, 'sale_price' => '1250.00', 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false])->save();
        app(\App\Services\Inventory\InventoryMovementService::class)->record($this->product->id, 1000, null, $this->location, 'adjustment_in', $this->seller->id, 'Fixture QR');
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($request->method() === 'POST' && $request->url() === 'https://api.mercadopago.com/v1/orders') {
                $key = $request->header('X-Idempotency-Key')[0];
                $id = 'ORD-'.str_replace('-', '', $key);
                $this->orders[$id] = $request->data();
                $this->states[$id] ??= 'created';

                return Http::response(['id' => $id, 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id='.$id], 201);
            }
            $id = basename($request->url());
            if ($request->method() === 'GET' && isset($this->orders[$id])) {
                $body = $this->orders[$id];
                $state = $this->states[$id];

                return Http::response(['id' => $id, 'external_reference' => $body['external_reference'], 'user_id' => '501', 'currency' => 'MXN', 'status' => $state, 'status_detail' => $state === 'processed' ? 'accredited' : $state, 'total_amount' => $body['total_amount'], 'total_paid_amount' => $state === 'processed' ? $body['total_amount'] : '0.00', 'last_updated_date' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'transactions' => ['payments' => [['id' => 'PAY-'.$id]]]], 200);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/cancel')) {
                $id = basename(dirname($request->url()));
                $this->states[$id] = 'canceled';

                return Http::response(['id' => $id], 200);
            }

            return Http::response([], 404);
        });
    }

    private function account(?string $totalWeight = null): array
    {
        $a = $this->postJson('/api/cashier/accounts', ['uuid' => (string) Str::uuid(), 'request_id' => (string) Str::uuid(), 'location_id' => $this->location])->assertOk()->json('data');

        return $this->putJson('/api/cashier/accounts/'.$a['uuid'], ['total_weight_kg' => $totalWeight, 'revision' => $a['revision'], 'request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'location_id' => $this->location, 'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->product->id, 'price_tier' => 'unit', 'quantity' => '1', 'unit_price' => '1250.00', 'reference_price' => '1250.00', 'price_state' => 'registered', 'captured_name' => $this->product->name]]])->assertOk()->json('data');
    }

    private function start(array $a, array $extra = []): array
    {
        return $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/qr-payment', array_replace(['request_id' => (string) Str::uuid(), 'revision' => $a['revision'], 'physical_stock_confirmed' => true], $extra))->assertOk()->json('data');
    }

    public function test_full_qr_payment_is_verified_and_finalized_once_without_fictitious_public_orders(): void
    {
        $a = $this->account('2.750');
        $qr = $this->start($a);
        $this->assertSame(125000, $qr['amount_cents']);
        $this->assertDatabaseCount('public_catalog_requests', 0);
        $this->assertDatabaseCount('sales', 0);
        $intent = DB::table('pos_payment_intents')->where('uuid', $qr['uuid'])->first();
        $this->states[$intent->provider_order_id] = 'processed';
        for ($i = 0; $i < 10; $i++) {
            app(PosPaymentSynchronizer::class)->refresh($intent);
        }
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertSame(1, DB::table('pos_payment_events')->where('kind', 'applied')->count());
        $receipt = Data::json(DB::table('cashier_receipts')->value('receipt'));
        $this->assertSame('mercadopago', $receipt['method']);
        $this->assertSame('2.750', $receipt['total_weight_kg']);
        $this->assertSame(125000, $receipt['other_cents']);
        $this->assertSame(0, $receipt['cash_received_cents']);
        $this->assertNotNull(DB::table('pos_payment_intents')->value('applied_at'));
        $result = $this->getJson($qr['customer_url'].'/estado')->assertOk()->json('data');
        $this->assertNotEmpty($result['receipt_url']);
        $this->get($result['receipt_url'])->assertOk()->assertSee($qr['reference'])->assertDontSee('synthetic-test-token');
    }

    public function test_multiple_generation_taps_reuse_one_provider_key_and_active_intent(): void
    {
        $a = $this->account();
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->start($a)['uuid'];
        }
        $this->assertCount(1, array_unique($ids));
        $this->assertDatabaseCount('pos_payment_intents', 1);
        Http::assertSentCount(1);
        $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/cancel', ['revision' => $a['revision'], 'request_id' => (string) Str::uuid()])->assertUnprocessable();
    }

    public function test_four_accounts_settle_out_of_order_without_duplicate_inventory_or_receipts(): void
    {
        $intents = [];
        for ($n = 0; $n < 4; $n++) {
            $qr = $this->start($this->account());
            $intents[] = DB::table('pos_payment_intents')->where('uuid', $qr['uuid'])->first();
        }
        foreach ([2, 0, 3, 1] as $index) {
            $intent = $intents[$index];
            $this->states[$intent->provider_order_id] = 'processed';
            app(PosPaymentSynchronizer::class)->refresh($intent);
            app(PosPaymentSynchronizer::class)->refresh($intent);
        }
        $this->assertDatabaseCount('sales', 4);
        $this->assertDatabaseCount('cashier_receipts', 4);
        $this->assertSame(4, DB::table('pos_payment_events')->where('kind', 'applied')->count());
        $this->assertSame(4, DB::table('inventory_movements')->where('movement_type', 'sale')->count());
        $this->postJson('/api/cashier/qr-payments/state', ['accounts' => array_map(fn ($i) => DB::table('pos_drafts')->find($i->draft_id)->uuid, $intents)])->assertOk()->assertJsonCount(4, 'data.payments');
    }

    public function test_only_provider_confirmed_cancellation_releases_the_account(): void
    {
        $a = $this->account();
        $qr = $this->start($a);
        DB::table('pos_payment_intents')->where('uuid', $qr['uuid'])->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/cashier/qr-payments/'.$qr['uuid'])->assertOk()->assertJsonPath('data.checkout_url', null);
        $this->assertNotNull(DB::table('pos_payment_intents')->value('active_draft_id'));
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertNull(DB::table('pos_payment_intents')->value('active_draft_id'));
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_reconciliation_resumes_cancellation_after_recovering_a_lost_creation_response(): void
    {
        $qr = $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->where('uuid', $qr['uuid'])->first();
        // The provider accepted creation, but the local response was lost before cancellation.
        DB::table('pos_payment_intents')->where('id', $intent->id)->update([
            'provider_order_id' => null, 'checkout_url' => null, 'status' => 'unknown',
            'cancel_requested_at' => now(), 'reconciliation_reason' => 'creation_response_unknown',
        ]);

        $job = new \App\Jobs\ReconcilePosPayment($qr['uuid']);
        $job->handle(app(PosPaymentSynchronizer::class));
        $current = DB::table('pos_payment_intents')->find($intent->id);
        $this->assertSame('cancelled', $current->status);
        $this->assertNull($current->active_draft_id);
        $this->assertSame($intent->provider_order_id, $current->provider_order_id);
        $this->assertDatabaseCount('pos_payment_intents', 1);
        $this->assertDatabaseCount('sales', 0);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/cancel') && ($request->header('X-Idempotency-Key')[0] ?? null) === $intent->cancel_key);
        $job->handle(app(PosPaymentSynchronizer::class));
        $this->assertSame('cancelled', DB::table('pos_payment_intents')->value('status'));
    }

    public function test_reconciliation_keeps_account_locked_until_pending_cancellation_is_confirmed(): void
    {
        $qr = $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->where('uuid', $qr['uuid'])->first();
        DB::table('pos_payment_intents')->where('id', $intent->id)->update(['cancel_requested_at' => now()]);
        $client = new \App\Services\Payments\MercadoPagoClient;
        $mock = \Mockery::mock(\App\Services\Payments\Contracts\PaymentGateway::class);
        $mock->shouldReceive('order')->andReturnUsing(fn ($id, $account) => $client->order($id, $account));
        $calls = [];
        $mock->shouldReceive('cancel')->twice()->andReturnUsing(function ($id, $key, $account) use (&$calls, $client) {
            $calls[] = [$id, $key, $account];
            if (count($calls) === 1) {
                throw new \Illuminate\Http\Client\ConnectionException('Synthetic cancellation timeout');
            }

            return $client->cancel($id, $key, $account);
        });
        config(['payment_gateways.mercadopago' => \App\Services\Payments\Contracts\PaymentGateway::class]);
        $this->app->instance(\App\Services\Payments\Contracts\PaymentGateway::class, $mock);
        $job = new \App\Jobs\ReconcilePosPayment($qr['uuid']);
        try {
            $job->handle(app(PosPaymentSynchronizer::class));
            $this->fail('An unconfirmed cancellation must remain pending for retry.');
        } catch (\RuntimeException $error) {
            $this->assertSame('La consulta de Mercado Pago no se confirmó; el estado financiero previo se conserva.', $error->getMessage());
        }
        $this->assertNotNull(DB::table('pos_payment_intents')->value('active_draft_id'));
        $this->assertDatabaseCount('sales', 0);
        $job->handle(app(PosPaymentSynchronizer::class));
        $this->assertSame($calls[0], $calls[1]);
        $this->assertSame('cancelled', DB::table('pos_payment_intents')->value('status'));
        $this->assertNull(DB::table('pos_payment_intents')->value('active_draft_id'));
    }

    public function test_reconciliation_preserves_accredited_payment_when_cancellation_is_pending(): void
    {
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\FinalizePosPayment::class]);
        $qr = $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->where('uuid', $qr['uuid'])->first();
        DB::table('pos_payment_intents')->where('id', $intent->id)->update(['cancel_requested_at' => now()]);
        $this->states[$intent->provider_order_id] = 'processed';

        (new \App\Jobs\ReconcilePosPayment($qr['uuid']))->handle(app(PosPaymentSynchronizer::class));
        $this->assertSame('approved', DB::table('pos_payment_intents')->value('status'));
        $this->assertNotNull(DB::table('pos_payment_intents')->value('active_draft_id'));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/cancel'));
    }

    public function test_accreditation_wins_cancel_race_and_creation_flags_do_not_disable_recovery(): void
    {
        $qr = $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->first();
        $this->states[$intent->provider_order_id] = 'processed';
        config(['mercadopago.enabled' => false, 'mercadopago.pos_enabled' => false]);
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/cancel')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseCount('sales', 1);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/cancel'));
    }

    public function test_invalid_order_identity_amount_currency_and_receiver_never_accredit(): void
    {
        $qr = $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->first();
        $body = ['id' => $intent->provider_order_id, 'external_reference' => $intent->external_reference, 'user_id' => '501', 'currency' => 'MXN', 'total_amount' => '1250.00', 'total_paid_amount' => '1250.00', 'last_updated_date' => now()->toIso8601String(), 'status' => 'processed', 'status_detail' => 'accredited'];
        foreach (['id' => 'OTHER', 'user_id' => '999', 'currency' => 'USD', 'total_amount' => '1.00', 'total_paid_amount' => '1.00'] as $field => $bad) {
            app(PosPaymentSynchronizer::class)->accept($intent->provider_order_id, array_replace($body, [$field => $bad]));
            $this->assertNull(DB::table('pos_payment_intents')->value('paid_at'));
            $this->assertDatabaseCount('sales', 0);
        }
    }

    public function test_paid_snapshot_mutation_is_rejected_and_preserved_for_reconciliation(): void
    {
        $qr = $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->first();
        DB::table('pos_drafts')->where('id', $intent->draft_id)->update(['client_name' => 'Cambio fuera del flujo']);
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $intent = DB::table('pos_payment_intents')->first();
        $this->assertSame('approved', $intent->status);
        $this->assertNotNull($intent->paid_at);
        $this->assertNull($intent->applied_at);
        $this->assertNotNull($intent->reconciliation_reason);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_return_url_does_not_accredit_and_exposes_only_customer_projection(): void
    {
        $qr = $this->start($this->account());
        $this->get($qr['customer_url'].'?status=approved&payment_id=FAKE')->assertOk()->assertDontSee('synthetic-test-token');
        $this->getJson($qr['customer_url'].'/estado?status=approved')->assertOk()->assertJsonPath('data.status', 'created')->assertJsonMissingPath('data.customer_phone')->assertJsonMissingPath('data.account_customer_name')->assertJsonMissingPath('data.checkout_url');
        $this->assertDatabaseCount('sales', 0);
        $this->get('/pago/invalid')->assertNotFound();
    }

    public function test_mixed_qr_cash_and_bank_use_one_receipt_and_cash_only_change(): void
    {
        $qr = $this->start($this->account(), ['cash_component_cents' => 30000, 'transfer_component_cents' => 20000, 'transfer_reference' => 'SYNTH-BANK']);
        $this->assertSame(75000, $qr['amount_cents']);
        $intent = DB::table('pos_payment_intents')->first();
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->assertDatabaseCount('sales', 0);
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/finalize', ['cash_received_cents' => 50000, 'transfer_received_cents' => 20000, 'transfer_reference' => 'SYNTH-BANK'])->assertOk();
        $receipt = Data::json(DB::table('cashier_receipts')->value('receipt'));
        $this->assertSame(75000, $receipt['other_cents']);
        $this->assertSame(20000, $receipt['change_cents']);
        $this->assertSame(['cash_cents' => 30000, 'transfer_cents' => 20000, 'mercadopago_cents' => 75000], $receipt['payment_breakdown']);
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/finalize', ['cash_received_cents' => 50000, 'transfer_received_cents' => 20000, 'transfer_reference' => 'SYNTH-BANK'])->assertOk();
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_seller_deactivation_retains_verified_money_until_recovery(): void
    {
        $qr = $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->first();
        $this->seller->forceFill(['status' => 'inactive'])->save();
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->assertNotNull(DB::table('pos_payment_intents')->value('paid_at'));
        $this->assertNull(DB::table('pos_payment_intents')->value('applied_at'));
        $this->seller->forceFill(['status' => 'active'])->save();
        app(\App\Services\Payments\PosPaymentFinalizer::class)->finish($qr['uuid']);
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_response_lost_reuses_exact_persisted_body_and_key_on_recovery(): void
    {
        $a = $this->account();
        $calls = [];
        Http::fake(function ($r) use (&$calls) {
            $calls[] = ['key' => $r->header('X-Idempotency-Key')[0] ?? null, 'body' => $r->data()];
            if (count($calls) === 1) {
                throw new \Illuminate\Http\Client\ConnectionException('Synthetic timeout');
            }

            return Http::response(['id' => 'ORD-recovered', 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD-recovered'], 201);
        });
        $first = $this->start($a);
        $this->assertSame('unknown', $first['status']);
        config(['mercadopago.pos_enabled' => false]);
        $second = $this->start($a);
        $this->assertSame($first['uuid'], $second['uuid']);
        $this->assertSame($calls[0], $calls[1]);
        $this->assertDatabaseCount('pos_payment_intents', 1);
    }

    public function test_duplicate_webhooks_use_durable_inbox_and_one_sale(): void
    {
        $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->first();
        $id = $intent->provider_order_id;
        $this->states[$id] = 'processed';
        $ts = (string) time();
        $rid = 'synthetic-event-1';
        $signature = hash_hmac('sha256', 'id:'.$id.';request-id:'.$rid.';ts:'.$ts.';', 'synthetic-webhook-secret');
        for ($n = 0; $n < 5; $n++) {
            $this->withHeaders(['x-request-id' => $rid, 'x-signature' => 'ts='.$ts.',v1='.$signature])->postJson('/payments/mercadopago/webhook?type=orders_v2&data.id='.$id, ['data' => ['id' => $id]])->assertOk();
        }
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('mercadopago_webhook_events', 1);
        $this->assertNotNull(DB::table('mercadopago_webhook_events')->value('processed_at'));
        $this->withHeader('x-signature', 'ts='.$ts.',v1=invalid')->postJson('/payments/mercadopago/webhook?type=orders_v2&data.id='.$id)->assertUnauthorized();
    }

    public function test_non_official_checkout_urls_are_never_exposed_as_qr(): void
    {
        $client = app(\App\Services\Payments\MercadoPagoClient::class);
        foreach (['http://www.mercadopago.com.mx/checkout/a', 'https://www.mercadopago.com.mx.evil.test/checkout/a', 'https://user@www.mercadopago.com.mx/checkout/a', 'https://www.mercadopago.com.mx:444/checkout/a', 'https://www.mercadopago.com.mx/other/a'] as $url) {
            $this->assertFalse($client->checkoutUrl($url));
        }
        $qr = $this->start($this->account());
        $this->actingAs($this->seller)->get('/cashier/qr-payments/'.$qr['uuid'].'/qr.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->assertSee('<svg', false);
    }

    public function test_private_qr_uses_extensionless_route_and_reloading_never_creates_another_payment(): void
    {
        $qr = $this->start($this->account());
        $path = '/cashier/qr-payments/'.$qr['uuid'].'/qr';
        $this->assertSame(url($path), $qr['qr_url']);
        $this->actingAs($this->seller);
        for ($i = 0; $i < 2; $i++) {
            $this->get($path, ['Accept' => 'image/svg+xml, application/json'])->assertOk()
                ->assertHeader('Content-Type', 'image/svg+xml')->assertSee('<svg', false);
        }
        $this->assertDatabaseCount('pos_payment_intents', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertCount(1, $this->orders);
        DB::table('pos_payment_intents')->where('uuid', $qr['uuid'])->update(['expires_at' => now()->subMinute()]);
        $this->get($path, ['Accept' => 'application/json'])->assertConflict();
    }

    public function test_private_qr_keeps_account_authorization_on_both_image_routes(): void
    {
        $qr = $this->start($this->account());
        $role = Role::create(['name' => 'qr_outsider', 'permissions_configured' => true]);
        $outsider = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550299']);
        $this->actingAs($outsider);
        foreach (['qr', 'qr.svg'] as $suffix) {
            $this->get('/cashier/qr-payments/'.$qr['uuid'].'/'.$suffix, ['Accept' => 'application/json'])->assertNotFound();
        }
    }

    public function test_report_sums_electronic_component_and_preserves_cash_drawer_separation(): void
    {
        $qr = $this->start($this->account(), ['cash_component_cents' => 50000]);
        $intent = DB::table('pos_payment_intents')->first();
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/finalize', ['cash_received_cents' => 50000, 'transfer_received_cents' => 0])->assertOk();
        $this->getJson('/api/cashier/qr-payments/report')->assertOk()->assertJsonPath('data.summary.accredited_gross_cents', 75000)->assertJsonPath('data.summary.physical_cash_cents', 50000)->assertJsonPath('data.payments.data.0.fee_cents', null);
        $this->getJson('/api/cashier/qr-payments/'.$qr['uuid'].'/events')->assertOk();
    }

    public function test_refund_and_stale_read_do_not_duplicate_or_erase_financial_history(): void
    {
        $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->first();
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->states[$intent->provider_order_id] = 'created';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->assertSame('approved', DB::table('pos_payment_intents')->value('status'));
        $this->states[$intent->provider_order_id] = 'refunded';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->assertSame('refunded', DB::table('pos_payment_intents')->value('status'));
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertNotNull(DB::table('pos_payment_intents')->value('paid_at'));
    }

    public function test_pending_intent_blocks_commercial_changes_and_cash_confirmation(): void
    {
        $a = $this->account();
        $qr = $this->start($a);
        $this->putJson('/api/cashier/accounts/'.$a['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $a['revision'], 'date' => now()->toDateString(), 'location_id' => $this->location, 'shipping_cost' => '70.00', 'items' => $a['items']])->assertUnprocessable();
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', ['revision' => $a['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 125000, 'expected_total_cents' => 125000, 'physical_stock_confirmed' => true])->assertUnprocessable();
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/finalize', ['cash_received_cents' => 125000, 'transfer_received_cents' => 0])->assertUnprocessable();
        foreach (['client_name', 'client_phone', 'client_address', 'client_permit'] as $field) {
            $this->putJson('/api/cashier/accounts/'.$a['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $a['revision'], 'date' => now()->toDateString(), 'location_id' => $this->location, 'items' => $a['items'], $field => 'Cambio no permitido'])->assertUnprocessable();
        }
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_scheduler_redrives_pending_intents_and_unprocessed_inbox(): void
    {
        $qr = $this->start($this->account());
        DB::table('mercadopago_webhook_events')->insert(['event_key' => str_repeat('a', 64), 'order_id' => 'ORD-missing', 'created_at' => now()->subMinutes(2)]);
        \Illuminate\Support\Facades\Queue::fake();
        $this->assertSame(1, app(\App\Services\Payments\PosPaymentReconciler::class)->dispatch());
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ReconcilePosPayment::class, fn ($j) => $j->uuid === $qr['uuid']);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SynchronizeMercadoPagoOrder::class);
    }

    public function test_public_or_inactive_users_cannot_access_account_payments_or_report(): void
    {
        $qr = $this->start($this->account());
        $role = Role::firstOrCreate(['name' => 'client']);
        $outsider = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550202']);
        $this->actingAs($outsider, 'api')->getJson('/api/cashier/qr-payments/'.$qr['uuid'])->assertNotFound();
        $this->getJson('/api/cashier/qr-payments/report')->assertForbidden();
        $this->getJson('/api/cashier/qr-payments/'.$qr['uuid'].'/events')->assertForbidden();
    }

    private function openOriginalShift(): array
    {
        $register = $this->postJson('/api/cashier/registers', ['location_id' => $this->location, 'name' => 'Caja sintética QR'])->assertOk()->json('data');

        return $this->postJson('/api/cashier/shifts', ['uuid' => (string) Str::uuid(), 'register_id' => $register['id'], 'opening_cents' => 5000])->assertOk()->json('data');
    }

    public function test_electronic_payment_is_bound_to_original_shift_and_never_increases_cash_drawer(): void
    {
        $shift = $this->openOriginalShift();
        $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->first();
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->getJson('/api/cashier/shifts/'.$shift['id'])->assertOk()->assertJsonPath('data.expected_now_cents', 5000)->assertJsonPath('data.other_cents', 125000)->assertJsonPath('data.cash_cents', 0);
        $this->assertSame($shift['id'], DB::table('pos_payment_intents')->value('shift_id'));
    }

    public function test_payment_after_original_shift_closed_is_not_reassigned_to_another_shift(): void
    {
        $shift = $this->openOriginalShift();
        $qr = $this->start($this->account());
        $intent = DB::table('pos_payment_intents')->first();
        $this->postJson('/api/cashier/shifts/'.$shift['id'].'/close', ['counted_cents' => 5000])->assertOk();
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->assertDatabaseCount('sales', 0);
        $this->assertNotNull(DB::table('pos_payment_intents')->value('paid_at'));
        $this->assertSame('QR_ORIGINAL_SHIFT_CLOSED', DB::table('pos_payment_intents')->value('reconciliation_reason'));
        $this->openOriginalShift();
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/finalize', ['cash_received_cents' => 0, 'transfer_received_cents' => 0])->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_incorrect_mixed_components_can_be_corrected_before_confirmation_is_persisted(): void
    {
        $qr = $this->start($this->account(), ['cash_component_cents' => 50000]);
        $intent = DB::table('pos_payment_intents')->first();
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/finalize', ['cash_received_cents' => 1, 'transfer_received_cents' => 0])->assertUnprocessable();
        $this->assertNull(DB::table('pos_drafts')->value('payment_request'));
        $this->postJson('/api/cashier/qr-payments/'.$qr['uuid'].'/finalize', ['cash_received_cents' => 50000, 'transfer_received_cents' => 0])->assertOk();
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_correcting_verified_sale_adds_omitted_goods_and_cash_without_a_second_provider_charge(): void
    {
        $account = $this->account();
        $qr = $this->start($account);
        $intent = DB::table('pos_payment_intents')->where('uuid', $qr['uuid'])->first();
        $this->states[$intent->provider_order_id] = 'processed';
        app(PosPaymentSynchronizer::class)->refresh($intent);
        $sale = DB::table('sales')->first();
        $originalIntent = (array) DB::table('pos_payment_intents')->first();
        $requestCount = count(Http::recorded());
        $body = ['expected_revision' => 0, 'client_name' => $sale->client_name, 'discount' => '0.00', 'tax' => '0.00', 'reason' => 'Restituir producto pagado en efectivo',
            'items' => [['product_id' => $this->product->id, 'quantity' => '2', 'unit_price' => '1250.00']],
            'payment' => ['cash_received_cents' => 125000, 'transfer_received_cents' => 0, 'card_received_cents' => 0]];
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->putJson('/api/sales/'.$sale->id.'/correction', $body)->assertOk()
            ->assertJsonPath('data.payment.other_cents', 125000)
            ->assertJsonPath('data.payment.total_cents', 250000)
            ->assertJsonPath('data.payment.payment_intent_uuid', $intent->uuid);
        $this->assertSame($originalIntent, (array) DB::table('pos_payment_intents')->first());
        $this->assertCount($requestCount, Http::recorded());
        $this->assertDatabaseCount('pos_payment_intents', 1);
        $this->assertSame(998.0, (float) DB::table('inventory_balances')->where('product_id', $this->product->id)->value('quantity'));
        $body['expected_revision'] = 1;
        $body['items'][0]['quantity'] = '0.5';
        $body['payment']['cash_received_cents'] = 0;
        $this->putJson('/api/sales/'.$sale->id.'/correction', $body)->assertUnprocessable();
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'edit_revision' => 1]);
    }

    public function test_point_combines_cash_card_and_transfer_and_sends_only_card_amount_to_terminal(): void
    {
        config(['mercadopago.point_enabled' => true, 'mercadopago.environment' => 'test', 'mercadopago.organization_key' => 'sale-multiple-fixture']);
        $scope = app(\App\Services\Payments\PaymentProviderAccounts::class)->scope();
        $provider = Data::insert('payment_provider_accounts', $scope + ['external_user_id' => '501', 'auth_type' => 'oauth', 'access_token' => \Illuminate\Support\Facades\Crypt::encryptString('synthetic-point-token'), 'expires_at' => now()->addHour()]);
        Data::insert('payment_provider_settings', $scope + ['active_account_id' => $provider]);
        $register = $this->postJson('/api/cashier/registers', ['name' => 'Point sintética', 'location_id' => $this->location])->assertOk()->json('data.id');
        $this->postJson('/api/cashier/shifts', ['uuid' => (string) Str::uuid(), 'register_id' => $register, 'opening_cents' => 0])->assertOk();
        Data::insert('payment_terminals', ['account_id' => $provider, 'external_id' => 'SYNTHETIC__POINT', 'model' => 'SYNTHETIC', 'operating_mode' => 'PDV', 'active' => true, 'available' => true, 'register_id' => $register]);
        $body = null;
        $processed = false;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$body, &$processed) {
            if ($request->method() === 'POST' && $request->url() === 'https://api.mercadopago.com/v1/orders') {
                $body = $request->data();

                return Http::response(['id' => 'SYNTHETIC-POINT-ORDER', 'status' => 'created'], 201);
            }
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/SYNTHETIC-POINT-ORDER')) {
                $status = $processed ? 'processed' : 'created';

                return Http::response(['id' => 'SYNTHETIC-POINT-ORDER', 'type' => 'point', 'external_reference' => $body['external_reference'], 'user_id' => '501', 'currency' => 'MXN', 'status' => $status, 'status_detail' => $status, 'last_updated_date' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'config' => $body['config'], 'transactions' => ['payments' => [['id' => 'SYNTHETIC-POINT-PAYMENT', 'amount' => $body['transactions']['payments'][0]['amount'], 'status' => $status, 'status_detail' => $processed ? 'accredited' : $status]]]]);
            }

            return Http::response([], 404);
        });
        $account = $this->account();
        $payment = $this->postJson('/api/cashier/drafts/'.$account['uuid'].'/point-payment', ['request_id' => (string) Str::uuid(), 'revision' => $account['revision'], 'cash_component_cents' => 30000, 'transfer_component_cents' => 20000, 'transfer_reference' => 'SYNTH-TRANSFER'])->assertOk()->json('data');
        $this->assertSame('750.00', $body['transactions']['payments'][0]['amount']);
        $this->assertDatabaseCount('sales', 0);
        $processed = true;
        app(PosPaymentSynchronizer::class)->refresh(DB::table('pos_payment_intents')->where('uuid', $payment['uuid'])->first());
        $url = '/api/cashier/qr-payments/'.$payment['uuid'].'/finalize';
        foreach ([1, 2] as $attempt) {
            $this->postJson($url, ['cash_received_cents' => 35000, 'transfer_received_cents' => 20000, 'transfer_reference' => 'SYNTH-TRANSFER'])->assertOk();
        }
        $receipt = Data::json(DB::table('cashier_receipts')->value('receipt'));
        $this->assertSame(75000, $receipt['other_cents']);
        $this->assertSame(5000, $receipt['change_cents']);
        $this->assertDatabaseCount('sales', 1);
        $this->assertSame(30000, (int) DB::table('pos_shift_documents')->sum('cash_cents'));
        $this->assertSame(20000, (int) DB::table('pos_shift_documents')->sum('transfer_cents'));
        $this->assertSame(75000, (int) DB::table('pos_shift_documents')->sum('other_cents'));
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/orders')));
    }
}
