<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\PublicCatalog\DeliveryFeeService;
use App\Services\PublicCatalog\PublicCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicCatalogRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $product;

    private int $presentation;

    private int $location;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3125550001']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $p = new Product;
        $p->forceFill(['name' => 'Artículo autorizado', 'description' => 'Descripción pública', 'sku' => 'PUB1', 'unit' => 'pz', 'sale_price' => '10.00', 'product_role_id' => 1, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false])->save();
        $this->product = $p->id;
        $this->presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($p);
        $type = Data::insert('client_types', ['name' => 'Público', 'description' => 'Tipo real']);
        $list = Data::insert('price_lists', ['name' => 'Pública', 'description' => 'Lista de prueba', 'currency' => 'MXN', 'is_active' => true, 'default_markup_percent' => 0]);
        DB::table('client_types')->where('id', $type)->update(['price_list_id' => $list]);
        Data::insert('price_list_items', ['price_list_id' => $list, 'product_presentetion_id' => $this->presentation, 'client_type_id' => $type, 'price' => 1000, 'currency' => 'MXN']);
        $this->location = Data::insert('inventory_locations', ['name' => 'Almacén privado', 'code' => 'PRIV', 'type' => 'warehouse']);
    }

    private function configure(bool $delivery = false): void
    {
        app(PublicCatalogService::class)->configure($this->admin, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => $delivery, 'authorization_reference' => 'Revisión autorizada en prueba', 'origin_latitude' => 19.24, 'origin_longitude' => -103.72, 'max_km' => 20, 'minimum_fee' => '50.00', 'distance_method' => 'radius', 'ranges' => [['up_to_km' => 10, 'fee' => '80.00'], ['up_to_km' => 20, 'fee' => '120.00']]]);
        app(PublicCatalogService::class)->approveProduct($this->admin, $this->product, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Artículo revisado para solicitud']);
    }

    private function body(): array
    {
        return ['request_id' => (string) Str::uuid(), 'name' => 'Solicitante de prueba', 'phone' => '3125551234', 'email' => 'solicitud@example.test', 'address' => 'Dirección de prueba', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 2]]];
    }

    private function transferSettings(): array
    {
        return ['enabled' => true, 'bank' => 'Banco sintético de prueba', 'beneficiary' => 'Negocio <em>prueba</em>', 'clabe' => '012345678901234567', 'account' => '', 'instructions' => 'Usa tu folio y espera la validación del equipo.'];
    }

    private function configurationPayload(array $transfer): array
    {
        return array_replace(app(PublicCatalogService::class)->settings(), ['revision' => (int) DB::table('public_catalog_settings')->value('revision'), 'bank_transfer' => $transfer]);
    }

    public function test_admin_configures_transfer_instructions_and_customer_sees_reference_without_a_payment(): void
    {
        $this->configure();
        $this->actingAs($this->admin, 'api')->putJson('/api/cashier/public-requests/configuration', $this->configurationPayload($this->transferSettings()))->assertOk()->assertJsonPath('data.configuration.bank_transfer.clabe', '012345678901234567');
        $this->get('/catalogo')->assertOk()->assertSee('Banco sintético de prueba')->assertSee('Negocio &lt;em&gt;prueba&lt;/em&gt;', false)->assertDontSee('<em>prueba</em>', false);
        $result = $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'transfer']))->assertCreated()->json('data');
        $this->get($result['tracking_url'])->assertOk()->assertSee('Banco sintético de prueba')->assertSee('012345678901234567')->assertSee($result['reference'])->assertSee('Elegir este método no confirma el pago.')->assertDontSee('Pago confirmado');
        $this->assertDatabaseCount('public_request_payments', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_transfer_configuration_requires_bank_beneficiary_and_a_valid_receiving_identifier(): void
    {
        $this->configure();
        $this->actingAs($this->admin, 'api');
        $url = '/api/cashier/public-requests/configuration';
        $this->putJson($url, $this->configurationPayload(['enabled' => true]))->assertUnprocessable()->assertJsonValidationErrors(['bank_transfer.bank', 'bank_transfer.beneficiary']);
        $this->putJson($url, $this->configurationPayload(array_replace($this->transferSettings(), ['clabe' => ''])))->assertUnprocessable()->assertJsonValidationErrors('bank_transfer.clabe');
        $this->putJson($url, $this->configurationPayload(array_replace($this->transferSettings(), ['clabe' => '123'])))->assertUnprocessable()->assertJsonValidationErrors('bank_transfer.clabe');
        $this->putJson($url, $this->configurationPayload(array_replace($this->transferSettings(), ['clabe' => '', 'account' => '0001234567'])))->assertOk()->assertJsonPath('data.configuration.bank_transfer.account', '0001234567');
    }

    public function test_disabled_transfer_details_are_not_published_and_other_payment_methods_do_not_show_them_in_tracking(): void
    {
        $this->configure();
        $service = app(PublicCatalogService::class);
        $service->configure($this->admin, $this->configurationPayload(array_replace($this->transferSettings(), ['enabled' => false])));
        $this->get('/catalogo')->assertOk()->assertDontSee('Banco sintético de prueba')->assertSee('El equipo te compartirá los datos bancarios');
        $service->configure($this->admin, $this->configurationPayload($this->transferSettings()));
        $result = $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'cash']))->assertCreated()->json('data');
        $this->get($result['tracking_url'])->assertOk()->assertDontSee('Banco sintético de prueba')->assertDontSee('012345678901234567');
        DB::table('public_catalog_requests')->update(['status' => 'cancelled', 'customer' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['payment_method' => 'transfer']))]);
        $this->get($result['tracking_url'])->assertOk()->assertDontSee('Banco sintético de prueba');
    }

    public function test_legacy_configuration_preserves_bank_details_and_stale_revisions_are_rejected(): void
    {
        $this->configure();
        $service = app(PublicCatalogService::class);
        $service->configure($this->admin, $this->configurationPayload($this->transferSettings()));
        $legacy = $this->configurationPayload([]);
        unset($legacy['bank_transfer']);
        $this->actingAs($this->admin, 'api')->putJson('/api/cashier/public-requests/configuration', $legacy)->assertOk()->assertJsonPath('data.configuration.bank_transfer.clabe', '012345678901234567');
        $this->putJson('/api/cashier/public-requests/configuration', $legacy)->assertUnprocessable();
        $other = User::factory()->create(['role_id' => null, 'phone' => '3125550009']);
        $this->actingAs($other, 'api')->putJson('/api/cashier/public-requests/configuration', $this->configurationPayload($this->transferSettings()))->assertForbidden();
    }

    public function test_verified_transfer_is_idempotent_grouped_paid_and_not_collected_twice_at_pos(): void
    {
        $this->configure();
        $order = $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'transfer']))->assertCreated()->json('data');
        $id = (int) DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api');
        $url = '/api/cashier/public-requests/'.$id;
        $approval = ['request_id' => (string) Str::uuid(), 'revision' => 0, 'amount' => '20.00', 'reference' => 'BANCO-SINTETICO-001', 'verified' => true];
        $this->getJson('/api/cashier/public-requests?group=all&payment_group=pending')->assertOk()->assertJsonPath('data.requests.total', 1);
        $this->getJson($url)->assertOk()->assertJsonPath('data.can_approve_transfer', true)->assertJsonPath('data.transfer_total_cents', 2000);
        $this->postJson($url.'/approve-transfer', $approval)->assertOk()->assertJsonPath('data.payment.status', 'approved');
        $this->postJson($url.'/approve-transfer', $approval)->assertOk();
        $this->assertDatabaseCount('public_request_payments', 1);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->getJson('/api/cashier/public-requests?group=all&payment_group=paid')->assertOk()->assertJsonPath('data.requests.total', 1)->assertJsonPath('data.requests.data.0.payment_label', 'Pagado');
        $this->getJson('/api/cashier/public-requests?group=all&payment_group=pending')->assertOk()->assertJsonPath('data.requests.total', 0);
        $this->get($order['tracking_url'])->assertOk()->assertSee('Pago confirmado')->assertSee('Pago por transferencia')->assertDontSee('Enviar comprobante por WhatsApp');
        $this->putJson($url.'/items', ['revision' => 1, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]])->assertUnprocessable();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 2, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $this->withHeader('X-POS-Device', (string) Str::uuid());
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->json('data');
        $payment = ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 0, 'expected_total_cents' => 2000, 'physical_stock_confirmed' => true];
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', array_replace($payment, ['cash_received_cents' => 2000]))->assertUnprocessable();
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', $payment)->assertOk()->assertJsonPath('data.receipt.method', 'transfer')->assertJsonPath('data.receipt.transfer_received_cents', 2000)->assertJsonPath('data.receipt.change_cents', 0);
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', $payment)->assertOk();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
    }

    public function test_tracking_exposes_only_the_confirmed_order_receipt_and_preserves_its_snapshot(): void
    {
        $this->configure();
        $order = $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated()->json('data');
        $receiptUrl = $order['tracking_url'].'/nota';
        $this->get($order['tracking_url'])->assertOk()->assertDontSee('Ver nota de venta');
        $this->get($receiptUrl)->assertNotFound();
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->json('data');
        $sale = $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 5000, 'expected_total_cents' => 2000, 'physical_stock_confirmed' => true])->assertOk()->json('data');
        Product::whereKey($this->product)->update(['name' => 'Nombre nuevo después de vender']);
        $this->app['auth']->forgetGuards();
        $this->get($order['tracking_url'])->assertOk()->assertSee('Ver nota de venta')->assertSee($receiptUrl);
        $this->get($receiptUrl.'?sale_id=99999')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee($sale['receipt']['folio'])->assertSee('Artículo autorizado')->assertDontSee('Nombre nuevo después de vender')->assertDontSee('3125551234')->assertDontSee('received_by')->assertSee('Imprimir / Guardar PDF');
        $this->get($receiptUrl)->assertOk();
        $this->get('/pedido/'.str_repeat('x', 100).'/nota')->assertNotFound();
        DB::table('sales')->where('id', $sale['sale']['id'])->update(['status' => 'cancelled']);
        $this->get($receiptUrl)->assertOk()->assertSee('VENTA CANCELADA');
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
    }

    public function test_transfer_approval_rejects_wrong_amount_method_revision_and_permissions(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'transfer']))->assertCreated();
        $id = (int) DB::table('public_catalog_requests')->value('id');
        $url = '/api/cashier/public-requests/'.$id.'/approve-transfer';
        $body = ['request_id' => (string) Str::uuid(), 'revision' => 0, 'amount' => '20.00', 'reference' => 'BANCO-PRUEBA', 'verified' => true];
        $this->actingAs($this->admin, 'api');
        foreach ([['amount' => '19.00'], ['revision' => 99], ['verified' => false]] as $change) {
            $this->postJson($url, array_replace($body, $change))->assertUnprocessable();
        }
        $this->assertDatabaseCount('public_request_payments', 0);
        $other = User::factory()->create(['role_id' => null, 'phone' => '3125550090']);
        $this->actingAs($other, 'api')->postJson($url, $body)->assertForbidden();
        $this->actingAs($this->admin, 'api');
        $cash = $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'cash']))->assertCreated();
        $cashId = (int) DB::table('public_catalog_requests')->max('id');
        $this->postJson('/api/cashier/public-requests/'.$cashId.'/approve-transfer', $body)->assertUnprocessable();
        $this->getJson('/api/cashier/public-requests?group=all&payment_group=transfer')->assertOk()->assertJsonPath('data.requests.total', 1);
        $this->getJson('/api/cashier/public-requests?group=all&payment_group=cash')->assertOk()->assertJsonPath('data.requests.total', 1);
        $this->getJson('/api/cashier/public-requests?group=all&payment_group=pending')->assertOk()->assertJsonPath('data.requests.total', 2);
    }

    public function test_cash_sale_is_paid_in_the_inbox_and_tracking_even_when_transfer_was_originally_selected(): void
    {
        $this->configure();
        $order = $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'transfer']))->assertCreated()->json('data');
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->json('data');
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 2000, 'expected_total_cents' => 2000, 'physical_stock_confirmed' => true])->assertOk();
        $this->getJson('/api/cashier/public-requests?group=all&payment_group=cash')->assertOk()->assertJsonPath('data.requests.total', 1)->assertJsonPath('data.requests.data.0.payment_state', 'paid');
        $this->get($order['tracking_url'])->assertOk()->assertSee('Pago confirmado')->assertSee('Pago en efectivo')->assertDontSee('Enviar comprobante por WhatsApp');
        $this->getJson($url)->assertOk()->assertJsonPath('data.can_approve_transfer', false);
    }

    public function test_transfer_tracking_offers_whatsapp_proof_with_the_order_reference(): void
    {
        $this->configure();
        $order = $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'transfer']))->assertCreated()->json('data');
        $page = $this->get($order['tracking_url'])->assertOk()->assertSee('Abrir chat de WhatsApp')->assertSee('Enviar comprobante por WhatsApp');
        $this->assertStringContainsString('https://wa.me/'.config('public-website.phone'), $page->getContent());
        $this->assertStringContainsString(rawurlencode($order['reference']), $page->getContent());
        $this->assertDatabaseCount('public_request_payments', 0);
    }

    public function test_paid_request_can_be_cancelled_without_refunding_or_erasing_the_verified_transfer(): void
    {
        $this->configure();
        $order = $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'transfer']))->assertCreated()->json('data');
        $id = (int) DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api');
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/approve-transfer', ['request_id' => (string) Str::uuid(), 'revision' => 0, 'amount' => '20.00', 'reference' => 'CANCELACION-SINTETICA', 'verified' => true])->assertOk();
        $before = (array) DB::table('public_request_payments')->where('request_id', $id)->first();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'cancelled'])->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.payment.status', 'approved');
        $this->assertSame($before, (array) DB::table('public_request_payments')->where('request_id', $id)->first());
        $this->get($order['tracking_url'])->assertOk()->assertSee('Solicitud cancelada')->assertSee('no realiza un reembolso')->assertDontSee('Continuar en Mercado Pago')->assertDontSee('Enviar comprobante por WhatsApp');
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_cancellation_keeps_gateway_attempts_and_removes_checkout_actions(): void
    {
        $this->configure();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        foreach (['created', 'processing', 'approved', 'failed'] as $state) {
            $order = $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated()->json('data');
            $id = (int) DB::table('public_catalog_requests')->max('id');
            $r = DB::table('public_catalog_requests')->where('id', $id)->first();
            $customer = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($r->customer), true);
            $customer['payment_method'] = 'mercadopago';
            DB::table('public_catalog_requests')->where('id', $id)->update(['customer' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($customer))]);
            DB::table('public_request_payments')->insert(['request_id' => $id, 'uuid' => (string) Str::uuid(), 'provider' => 'mercadopago', 'status' => $state, 'amount_cents' => 2000, 'currency' => 'MXN', 'snapshot_hash' => str_repeat('a', 64), 'provider_request' => \Illuminate\Support\Facades\Crypt::encryptString('{}'), 'verified_at' => $state === 'approved' ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
            $before = (array) DB::table('public_request_payments')->where('request_id', $id)->first();
            $this->actingAs($this->admin, 'api')->postJson('/api/cashier/public-requests/'.$id.'/review', ['revision' => 0, 'status' => 'cancelled'])->assertOk();
            $this->assertSame($before, (array) DB::table('public_request_payments')->where('request_id', $id)->first());
            $this->get($order['tracking_url'])->assertOk()->assertSee('Solicitud cancelada')->assertDontSee('Continuar en Mercado Pago');
        }
        $this->assertDatabaseCount('sales', 0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_cancelled_paid_order_cannot_be_checked_out_from_its_existing_draft(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['payment_method' => 'transfer']))->assertCreated();
        $id = (int) DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/approve-transfer', ['request_id' => (string) Str::uuid(), 'revision' => 0, 'amount' => '20.00', 'reference' => 'ANTICIPO-SINTETICO', 'verified' => true])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 2, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $revision = $this->getJson($url)->assertOk()->json('data.revision');
        $this->postJson($url.'/review', ['revision' => $revision, 'status' => 'cancelled'])->assertOk();
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->json('data');
        $this->assertContains('El pedido del catálogo fue cancelado o rechazado. No se puede cobrar ni entregar desde este carrito.', $draft['blockers']);
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 0, 'expected_total_cents' => 2000, 'physical_stock_confirmed' => true])->assertUnprocessable()->assertJsonPath('code', 'DRAFT_BLOCKED');
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_catalog_reads_do_not_exhaust_the_order_submission_limit(): void
    {
        $this->configure();
        for ($read = 0; $read < 8; $read++) {
            $this->getJson('/catalogo/datos')->assertOk();
        }
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $this->assertDatabaseCount('public_catalog_requests', 1);
    }

    public function test_order_submission_limit_still_blocks_abuse_and_recovers_after_one_minute(): void
    {
        $this->configure();
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->postJson('/catalogo/solicitudes', [])->assertUnprocessable();
        }
        $response = $this->postJson('/catalogo/solicitudes', $this->body())->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertDatabaseCount('public_catalog_requests', 0);
        $this->travel(61)->seconds();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $this->assertDatabaseCount('public_catalog_requests', 1);
    }

    public function test_staff_product_search_includes_unpublished_products_without_exposing_them_publicly(): void
    {
        $this->configure();
        $private = Product::findOrFail($this->product)->replicate();
        $private->forceFill(['name' => 'Solo interno', 'sku' => 'INTERNAL-1', 'catalog_handle' => 'internal-only', 'catalog_name' => 'Solo interno'])->save();
        $presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($private);
        $this->getJson('/api/cashier/public-requests/products?q=Solo')->assertUnauthorized();
        $this->actingAs($this->admin, 'api')->getJson('/api/cashier/public-requests/products?q=Solo')->assertOk()
            ->assertJsonPath('data.data.0.id', $private->id)->assertJsonPath('data.data.0.can_request', true)
            ->assertJsonPath('data.data.0.presentations.0.id', $presentation)->assertJsonPath('data.data.0.presentations.0.price', null);
        $this->getJson('/catalogo/datos?q=Solo')->assertOk()->assertJsonPath('data.products.total', 0);
        $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['items' => [['presentation_id' => $presentation, 'quantity' => 1]]]))->assertUnprocessable();
        $settings = json_decode(DB::table('public_catalog_settings')->value('configuration'), true);
        $settings['enabled'] = false;
        DB::table('public_catalog_settings')->update(['configuration' => json_encode($settings)]);
        $this->getJson('/api/cashier/public-requests/products?q=Solo')->assertOk()->assertJsonCount(1, 'data.data');
        $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['items' => [['presentation_id' => $presentation, 'quantity' => 1]]]))->assertNotFound();
    }

    public function test_staff_product_search_excludes_unsellable_products_and_supports_pagination(): void
    {
        for ($index = 0; $index < 26; $index++) {
            $product = Product::findOrFail($this->product)->replicate();
            $product->forceFill(['name' => 'Interno '.str_pad((string) $index, 2, '0', STR_PAD_LEFT), 'sku' => 'INT-'.$index, 'catalog_handle' => 'internal-'.$index, 'catalog_name' => 'Interno '.str_pad((string) $index, 2, '0', STR_PAD_LEFT)])->save();
            app(\App\Services\Cashier\PosPriceService::class)->presentation($product);
        }
        foreach (['active', 'is_sellable', 'tracks_individual_assets'] as $field) {
            $product = Product::findOrFail($this->product)->replicate();
            $product->forceFill(['name' => 'Interno excluido '.$field, 'sku' => 'EX-'.$field, 'catalog_handle' => 'excluded-'.$field, 'catalog_name' => 'Interno excluido '.$field, $field => $field === 'tracks_individual_assets'])->save();
        }
        $this->actingAs($this->admin, 'api')->getJson('/api/cashier/public-requests/products?q=Interno')->assertOk()
            ->assertJsonPath('data.total', 26)->assertJsonCount(24, 'data.data')->assertJsonPath('data.last_page', 2);
        $this->getJson('/api/cashier/public-requests/products?q=Interno&page=2')->assertOk()->assertJsonCount(2, 'data.data');
        $this->getJson('/api/cashier/public-requests/products?page=0')->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_price_range_uses_only_public_prices_and_preserves_zero_and_pending(): void
    {
        $this->configure();
        $this->getJson('/catalogo/datos?min_price=10&max_price=10')->assertOk()->assertJsonPath('data.products.total', 1);
        $this->getJson('/catalogo/datos?min_price=10.01')->assertOk()->assertJsonPath('data.products.total', 0);
        $this->getJson('/catalogo/datos?max_price=9.99')->assertOk()->assertJsonPath('data.products.total', 0);
        $price = DB::table('price_list_items')->where('product_presentetion_id', $this->presentation)->first();
        $other = Data::insert('client_types', ['name' => 'Otro tipo privado', 'description' => 'No público']);
        Data::insert('price_list_items', ['price_list_id' => $price->price_list_id, 'product_presentetion_id' => $this->presentation, 'client_type_id' => $other, 'price' => 10000, 'currency' => 'MXN']);
        $this->getJson('/catalogo/datos?min_price=100&max_price=100')->assertOk()->assertJsonPath('data.products.total', 0);
        DB::table('price_list_items')->where('id', $price->id)->update(['price' => 0]);
        $this->getJson('/catalogo/datos?min_price=0&max_price=0')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '0.00');
        DB::table('price_list_items')->where('id', $price->id)->delete();
        $this->getJson('/catalogo/datos?min_price=0')->assertOk()->assertJsonPath('data.products.total', 0);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', null);
    }

    public function test_price_range_rejects_invalid_bounds(): void
    {
        $this->configure();
        foreach (['min_price=-1', 'max_price=10.001', 'min_price=20&max_price=10'] as $query) {
            $this->getJson('/catalogo/datos?'.$query)->assertUnprocessable();
        }
    }

    public function test_matching_price_range_only_displays_matching_active_presentations(): void
    {
        $this->configure();
        $price = DB::table('price_list_items')->where('product_presentetion_id', $this->presentation)->first();
        $result = app(\App\Services\Products\ProductPresentationCatalog::class)->save($this->admin, $this->product, ['sku' => 'PUB-BOX', 'name' => 'Caja grande', 'unit' => 'caja', 'is_active' => true]);
        $presentation = collect($result['presentations'])->firstWhere('sku', 'PUB-BOX');
        Data::insert('price_list_items', ['price_list_id' => $price->price_list_id, 'product_presentetion_id' => $presentation['id'], 'client_type_id' => $price->client_type_id, 'price' => 10000, 'currency' => 'MXN']);
        $this->getJson('/catalogo/datos?min_price=100&max_price=100')->assertOk()->assertJsonPath('data.products.total', 1)->assertJsonCount(1, 'data.products.data.0.presentations')->assertJsonPath('data.products.data.0.presentations.0.id', $presentation['id']);
        DB::table('product_presentations')->where('id', $presentation['id'])->update(['is_active' => false]);
        $this->getJson('/catalogo/datos?min_price=100')->assertOk()->assertJsonPath('data.products.total', 0);
    }

    public function test_storefront_has_right_filter_drawer_and_compact_pagination(): void
    {
        $this->configure();
        $this->get('/catalogo')->assertOk()->assertSee('data-filter-drawer', false)->assertSee('Tipo de producto')->assertSee('Precio público (MXN)')->assertDontSee('>Familia<', false);
        $html = view('public-site.partials.pagination', ['paginator' => new \Illuminate\Pagination\LengthAwarePaginator([], 50, 24, 2, ['path' => '/catalogo'])])->render();
        $this->assertStringContainsString('Página 2 de 3', $html);
        $this->assertStringContainsString('rel="next"', $html);
        $this->assertStringNotContainsString('<svg', $html);
    }

    public function test_catalog_is_opt_in_and_exposes_only_public_projection(): void
    {
        $this->get('/catalogo')->assertStatus(302)->assertRedirect('/#eventos')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/catalogo/datos')->assertNotFound();
        $this->configure();
        $r = $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '10.00');
        foreach (['purchase_price', 'inventory_pack_size', 'origin_latitude', 'client_type_id', 'Almacén privado'] as $private) {
            $this->assertStringNotContainsString($private, $r->getContent());
        }
        $this->get('/catalogo')->assertOk()->assertSee('Catálogo de productos')->assertSee('index, follow', false);
    }

    public function test_publication_is_required_and_regulated_products_are_information_only(): void
    {
        $this->configure();
        DB::table('public_catalog_entries')->delete();
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 0);
        $this->postJson('/catalogo/solicitudes', $this->body())->assertUnprocessable();
        app(PublicCatalogService::class)->approveProduct($this->admin, $this->product, ['active' => true, 'image_approved' => false, 'authorization_reference' => 'Revisión informativa documentada', 'publication_state' => 'published']);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 1)->assertJsonPath('data.products.data.0.can_request', false)->assertJsonPath('data.requests_enabled', false);
        $this->get('/catalogo')->assertOk()->assertDontSee('data-public-add', false)->assertDontSee('data-public-request', false)->assertSee('Catálogo informativo');
        $this->postJson('/catalogo/solicitudes', $this->body())->assertUnprocessable();
        $this->assertDatabaseCount('public_catalog_requests', 0);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_only_public_price_is_used_even_when_caller_requests_another_type(): void
    {
        $this->configure();
        $other = Data::insert('client_types', ['name' => 'Mayorista Crédito', 'description' => 'Tipo existente']);
        $price = DB::table('price_list_items')->where('product_presentetion_id', $this->presentation)->first();
        Data::insert('price_list_items', ['price_list_id' => $price->price_list_id, 'product_presentetion_id' => $this->presentation, 'client_type_id' => $other, 'price' => 987654, 'currency' => 'MXN']);
        $this->getJson('/catalogo/datos?client_type_id='.$other)->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '10.00')->assertDontSee('9876.54');
        DB::table('price_list_items')->where('id', $price->id)->delete();
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', null);
        $this->postJson('/catalogo/solicitudes', $this->body() + ['client_type_id' => $other])->assertCreated();
        $this->assertNull(Data::json(DB::table('public_catalog_requests')->value('items'))[0]['unit_price']);
        Data::insert('price_list_items', ['price_list_id' => $price->price_list_id, 'product_presentetion_id' => $this->presentation, 'client_type_id' => $price->client_type_id, 'price' => 0, 'currency' => 'MXN']);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '0.00');
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $this->assertSame('0.00', Data::json(DB::table('public_catalog_requests')->orderByDesc('id')->value('items'))[0]['unit_price']);
    }

    public function test_missing_public_type_does_not_expose_legacy_prices(): void
    {
        $this->configure();
        DB::table('client_types')->update(['name' => 'Mayorista']);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', null);
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $this->assertNull(Data::json(DB::table('public_catalog_requests')->value('items'))[0]['unit_price']);
    }

    public function test_unavailable_products_or_presentations_cannot_be_requested(): void
    {
        // Exercise repeated availability checks without exhausting the public rate limit.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->configure();
        foreach (['active' => false, 'is_sellable' => false, 'tracks_individual_assets' => true] as $field => $value) {
            DB::table('products')->where('id', $this->product)->update([$field => $value]);
            $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 0);
            $this->postJson('/catalogo/solicitudes', $this->body())->assertUnprocessable();
            DB::table('products')->where('id', $this->product)->update([$field => ! $value]);
        }
        DB::table('product_presentations')->where('id', $this->presentation)->update(['is_active' => false]);
        $this->postJson('/catalogo/solicitudes', $this->body())->assertUnprocessable();
        $this->assertDatabaseCount('public_catalog_requests', 0);
    }

    public function test_request_is_idempotent_private_and_does_not_create_financial_or_stock_records(): void
    {
        $this->configure();
        $body = $this->body();
        $first = $this->postJson('/catalogo/solicitudes', $body)->assertCreated()->json('data.reference');
        $this->postJson('/catalogo/solicitudes', $body)->assertCreated()->assertJsonPath('data.reference', $first);
        $this->postJson('/catalogo/solicitudes', array_replace($body, ['phone' => '3125559999']))->assertUnprocessable();
        $this->assertDatabaseCount('public_catalog_requests', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('commercial_ledger', 0);
        $this->assertDatabaseCount('clients', 0);
        $raw = DB::table('public_catalog_requests')->first();
        $this->assertStringNotContainsString('solicitud@example.test', $raw->customer);
        $this->assertDatabaseHas('notifications', ['type' => 'public_catalog_request', 'notifiable_id' => $this->admin->id]);
        $this->getJson('/api/cashier/public-requests')->assertUnauthorized();
        $this->actingAs($this->admin, 'api')->getJson('/api/cashier/public-requests')->assertOk()->assertJsonPath('data.pending', 1);
        $this->getJson('/api/cashier/public-requests/'.$raw->id)->assertOk()->assertJsonPath('data.customer.email', 'solicitud@example.test');
    }

    public function test_public_promotion_quote_pos_confirmation_and_idempotent_redemption_agree(): void
    {
        $this->configure();
        DB::table('product_presentations')->where('id', $this->presentation)->update(['cost' => '1.00']);
        DB::table('promotion_items')->insert(['product_id' => $this->product, 'classification' => 'nonregulated_merchandise', 'reason' => 'Accesorio revisado', 'reviewed_by' => $this->admin->id, 'reviewed_at' => now()]);
        DB::table('promotion_runtime')->insert(['key' => 'history_ready', 'value' => '1']);
        app(\App\Services\Promotions\PromotionConfiguration::class)->save($this->admin, ['name' => 'Accesorios', 'version' => 0, 'publication_state' => 'active', 'priority' => 1, 'configuration' => ['title' => 'Ahorra en accesorios', 'channels' => ['online'], 'product_ids' => [$this->product], 'account_requirement' => 'any', 'discount_type' => 'percent', 'discount_value' => 1000, 'minimum_subtotal_cents' => 0, 'minimum_margin_bps' => 0, 'stacking' => 'exclusive', 'automatic' => true, 'with_manual_discount' => false, 'placements' => ['section', 'cart']]]);
        $this->postJson('/promociones/estimar', ['items' => [['presentation_id' => $this->presentation, 'quantity' => 2]]])->assertOk()->assertJsonPath('discount_cents', 200)->assertJsonMissingPath('explanations')->assertJsonMissingPath('configuration');
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $request = DB::table('public_catalog_requests')->first();
        $this->assertSame(200, json_decode($request->promotion_estimate, true)['discount_cents']);
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $url = '/api/cashier/public-requests/'.$request->id;
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->assertJsonPath('data.promotion_summary.discount_cents', 200)->assertJsonPath('data.promotion_summary.benefits.0.percentage', 10)->assertJsonPath('data.promotion_summary.benefits.0.discount_type', 'percent')->assertJsonPath('data.promotion_summary.benefits.0.name', 'Accesorios')->assertJsonPath('data.totals.known_total_cents', 1800)->json('data');
        $payment = ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 2000, 'expected_total_cents' => 1800, 'physical_stock_confirmed' => true];
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', $payment)->assertOk();
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', $payment)->assertOk();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('promotion_redemptions', 1);
        $this->assertDatabaseHas('promotion_redemptions', ['discount_cents' => 200, 'status' => 'confirmed', 'channel' => 'online']);
        $this->assertDatabaseHas('promotion_purchases', ['sale_id' => DB::table('sales')->value('id'), 'channel' => 'online']);
    }

    public function test_promotion_configuration_does_not_add_queries_to_pos_product_search(): void
    {
        $this->configure();
        $this->actingAs($this->admin, 'api');
        $measure = function () {
            $times = [];
            $counts = [];
            for ($i = 0; $i < 40; $i++) {
                gc_collect_cycles();
                DB::flushQueryLog();
                DB::enableQueryLog();
                $start = hrtime(true);
                $response = $this->getJson('/api/cashier/context?location_id='.$this->location.'&q=Art');
                $times[] = (hrtime(true) - $start) / 1e6;
                $counts[] = count(DB::getQueryLog());
                DB::disableQueryLog();
                $response->assertOk();
            }sort($times);

            return ['samples' => 40, 'p50_ms' => $times[20], 'p95_ms' => $times[37], 'max_queries' => max($counts)];
        };
        $baseline = $measure();
        DB::table('promotion_items')->insert(['product_id' => $this->product, 'classification' => 'nonregulated_merchandise', 'reason' => 'Accesorio revisado', 'reviewed_by' => $this->admin->id, 'reviewed_at' => now()]);
        for ($i = 0; $i < 20; $i++) {
            app(\App\Services\Promotions\PromotionConfiguration::class)->save($this->admin, ['name' => 'Campaña '.$i, 'version' => 0, 'publication_state' => 'active', 'priority' => 1, 'configuration' => ['title' => 'Accesorios', 'channels' => ['online', 'pos'], 'product_ids' => [$this->product], 'account_requirement' => 'any', 'discount_type' => 'percent', 'discount_value' => 1000, 'minimum_subtotal_cents' => 0, 'minimum_margin_bps' => 0, 'stacking' => 'exclusive', 'automatic' => true, 'with_manual_discount' => false, 'placements' => ['section', 'cart']]]);
        }
        $configured = $measure();
        $this->assertSame($baseline['max_queries'], $configured['max_queries']);
        file_put_contents('/private/tmp/psr-promotions-search-benchmark.json', json_encode(['fixture' => 'HTTP POS /context, SQLite sintético, sin campañas frente a 20 activas', 'baseline' => $baseline, 'configured' => $configured], JSON_PRETTY_PRINT));
    }

    public function test_admin_can_cancel_another_employees_request_without_reassignment(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $owner = User::factory()->create(['role_id' => 1, 'phone' => '3125550002']);
        $url = '/api/cashier/public-requests/'.$id;
        $this->actingAs($owner, 'api')->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->actingAs($this->admin, 'api')->getJson($url)->assertOk()->assertJsonPath('data.owns_request', false)->assertJsonFragment(['status' => 'cancelled', 'label' => 'Cancelar solicitud', 'reason' => '', 'secondary' => true]);
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'cancelled'])->assertUnprocessable()->assertJsonPath('code', 'REQUEST_REVISION_CONFLICT');
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'cancelled', 'notes' => 'Cancelación solicitada por el cliente'])->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.closed', true)->assertJsonPath('data.assigned_to', $owner->id)->assertJsonPath('data.actions', []);
        $this->assertDatabaseHas('inventory_audits', ['actor_id' => $this->admin->id, 'action' => 'public_request_reviewed', 'entity_id' => $id]);
        $this->getJson('/api/cashier/public-requests?group=history')->assertOk()->assertJsonPath('data.requests.total', 1)->assertJsonPath('data.pending', 0);
        $this->postJson($url.'/review', ['revision' => 2, 'status' => 'under_review'])->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_sales_permission_cannot_cancel_another_employees_request(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $url = '/api/cashier/public-requests/'.$id;
        $this->actingAs($this->admin, 'api')->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $role = \App\Models\Role::create(['name' => 'request-cancellation-test', 'description' => 'Prueba', 'active' => true, 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'sales.record_own']);
        $seller = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550003']);
        $this->actingAs($seller, 'api')->postJson($url.'/review', ['revision' => 1, 'status' => 'cancelled'])->assertUnprocessable()->assertJsonPath('code', 'REQUEST_ALREADY_ASSIGNED');
        $this->assertDatabaseHas('public_catalog_requests', ['id' => $id, 'status' => 'under_review', 'revision' => 1]);
    }

    public function test_cancelled_request_cannot_be_charged_from_its_prepared_draft(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $url = '/api/cashier/public-requests/'.$id;
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $revision = DB::table('public_catalog_requests')->where('id', $id)->value('revision');
        $this->postJson($url.'/review', ['revision' => $revision, 'status' => 'cancelled'])->assertOk();
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->json('data');
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 2000, 'expected_total_cents' => 2000, 'physical_stock_confirmed' => true])->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_review_lock_and_conversion_prepare_one_suspended_draft_only(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550002']);
        $this->actingAs($other, 'api')->postJson($url.'/review', ['revision' => 1, 'status' => 'pending_information'])->assertUnprocessable()->assertJsonPath('code', 'REQUEST_ALREADY_ASSIGNED');
        $this->actingAs($this->admin, 'api')->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed'])->assertUnprocessable();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->assertJsonPath('data.draft_uuid', $uuid)->assertJsonPath('data.already_prepared', true);
        $this->assertDatabaseHas('pos_drafts', ['uuid' => $uuid, 'status' => 'suspended']);
        $this->assertDatabaseCount('pos_drafts', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_a_finalized_catalog_delivery_remains_unpaid_until_its_receivable_is_collected(): void
    {
        $this->configure();
        $order = $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated()->json('data');
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $revision = DB::table('public_catalog_requests')->where('id', $id)->value('revision');
        $this->postJson($url.'/review', ['revision' => $revision, 'status' => 'ready'])->assertOk();
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->json('data');
        $sale = $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'method' => 'pending', 'cash_received_cents' => 0, 'transfer_received_cents' => 0, 'expected_total_cents' => 2000, 'physical_stock_confirmed' => true])->assertOk()->json('data');
        $this->get($order['tracking_url'])->assertOk()->assertSee('Pendiente de pago')->assertDontSee('Pago confirmado');
        $this->getJson('/api/cashier/public-requests?payment_group=pending')->assertOk()->assertJsonPath('data.requests.total', 1);
        $this->postJson('/api/cashier/sales/'.$sale['sale']['id'].'/settle', ['request_id' => (string) Str::uuid(), 'method' => 'cash', 'cash_received_cents' => 2000, 'transfer_received_cents' => 0, 'expected_total_cents' => 2000])->assertOk();
        $this->get($order['tracking_url'])->assertOk()->assertSee('Pago confirmado');
        $this->getJson('/api/cashier/public-requests?payment_group=pending')->assertOk()->assertJsonPath('data.requests.total', 0);
    }

    private function prepareAndCloseRequestAccount(): array
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $account = $this->postJson('/api/cashier/accounts/'.$uuid.'/adopt')->assertOk()->json('data');
        $this->postJson('/api/cashier/accounts/'.$uuid.'/cancel', ['request_id' => (string) Str::uuid(), 'revision' => $account['revision']])->assertOk()->assertJsonPath('data.account.state', 'CANCELLED');
        $revision = DB::table('public_catalog_requests')->where('id', $id)->value('revision');
        $this->postJson($url.'/review', ['revision' => $revision, 'status' => 'ready'])->assertOk();

        return [$url, $uuid, (int) DB::table('pos_drafts')->where('uuid', $uuid)->value('id')];
    }

    public function test_active_request_recovers_its_accidentally_closed_pos_account_without_duplicating_it(): void
    {
        [$url, $uuid, $draftId] = $this->prepareAndCloseRequestAccount();
        $this->withHeader('X-POS-Device', (string) Str::uuid());
        $items = DB::table('pos_draft_items')->where('draft_id', $draftId)->orderBy('id')->get()->toJson();
        $this->postJson($url.'/prepare', ['location_id' => 0])->assertOk()->assertJsonPath('data.draft_uuid', $uuid)->assertJsonPath('data.already_prepared', true);
        $account = $this->getJson('/api/cashier/accounts/'.$uuid)->assertOk()->assertJsonPath('data.account.state', 'OPEN')->json('data');
        $this->postJson($url.'/prepare', ['location_id' => 0])->assertOk()->assertJsonPath('data.draft_uuid', $uuid);
        $this->getJson('/api/cashier/accounts/'.$uuid)->assertOk()->assertJsonPath('data.revision', $account['revision']);
        $this->assertSame($items, DB::table('pos_draft_items')->where('draft_id', $draftId)->orderBy('id')->get()->toJson());
        $this->assertDatabaseHas('pos_drafts', ['id' => $draftId, 'account_closed_at' => null]);
        $this->assertDatabaseHas('public_catalog_requests', ['draft_id' => $draftId, 'status' => 'ready']);
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'public_request_account_recovered')->count());
        $this->assertDatabaseCount('pos_drafts', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('pos_checkouts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->getJson($url)->assertOk()->assertJsonFragment(['label' => 'Cuenta recuperada para continuar en el POS']);
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', ['revision' => $account['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 2000, 'expected_total_cents' => 2000, 'physical_stock_confirmed' => true])->assertOk();
        $this->postJson($url.'/prepare', ['location_id' => 0])->assertOk()->assertJsonPath('data.draft_uuid', $uuid);
        $this->getJson('/api/cashier/accounts/'.$uuid)->assertOk()->assertJsonPath('data.account.state', 'COMPLETED');
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_closed_request_cannot_recover_its_cancelled_pos_account(): void
    {
        [$url, $uuid, $draftId] = $this->prepareAndCloseRequestAccount();
        foreach (['cancelled', 'rejected', 'completed'] as $status) {
            DB::table('public_catalog_requests')->where('draft_id', $draftId)->update(['status' => $status]);
            $this->postJson($url.'/prepare', ['location_id' => 0])->assertUnprocessable()->assertJsonPath('code', 'REQUEST_ACCOUNT_NOT_RECOVERABLE');
            $this->assertDatabaseHas('pos_drafts', ['uuid' => $uuid, 'status' => 'cancelled']);
        }
        $this->assertDatabaseCount('pos_drafts', 1);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_request_account_with_a_payment_capture_is_not_reopened(): void
    {
        [$url, $uuid, $draftId] = $this->prepareAndCloseRequestAccount();
        $capture = \Illuminate\Support\Facades\Crypt::encryptString('{}');
        DB::table('pos_drafts')->where('id', $draftId)->update(['payment_request' => $capture]);
        $this->postJson($url.'/prepare', ['location_id' => 0])->assertUnprocessable()->assertJsonPath('code', 'REQUEST_ACCOUNT_PAYMENT_PENDING');
        $this->assertDatabaseHas('pos_drafts', ['uuid' => $uuid, 'status' => 'cancelled', 'payment_request' => $capture]);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_request_account_recovery_requires_the_assigned_employee(): void
    {
        [$url, $uuid] = $this->prepareAndCloseRequestAccount();
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550002']);
        $this->actingAs($other, 'api')->postJson($url.'/prepare', ['location_id' => 0])->assertUnprocessable();
        $this->assertDatabaseHas('pos_drafts', ['uuid' => $uuid, 'status' => 'cancelled']);
        $this->assertSame(0, DB::table('inventory_audits')->where('action', 'public_request_account_recovered')->count());
    }

    public function test_public_cart_saves_automatically_for_guests_and_accounts(): void
    {
        $this->configure();
        $this->get('/catalogo')->assertOk()->assertDontSee('data-keep-public-cart', false);
        $this->actingAs($this->admin)->get('/catalogo')->assertOk()->assertDontSee('data-keep-public-cart', false)->assertSee('data-cart-save-status', false)->assertSee('data-product-quantity', false);
    }

    public function test_account_public_cart_is_private_and_does_not_require_admin_permissions(): void
    {
        $this->configure();
        $this->getJson('/catalogo/carrito')->assertUnauthorized();
        $role = \App\Models\Role::create(['name' => 'cliente-carrito', 'description' => 'Cliente', 'active' => true, 'permissions_configured' => true]);
        $customer = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550998']);
        $this->actingAs($customer)->withHeader('X-Public-Cart-Owner', (string) $customer->id);
        $payload = ['operation_id' => (string) Str::uuid(), 'action' => 'adjust', 'presentation_id' => $this->presentation, 'delta' => 1, 'price' => '0.01', 'user_id' => $this->admin->id];
        $this->postJson('/catalogo/carrito', $payload)->assertOk()->assertJsonPath('data.items.0.quantity', '1')->assertJsonPath('data.items.0.unit_price', '10.00');
        $this->postJson('/catalogo/carrito', $payload)->assertOk()->assertJsonPath('data.items.0.quantity', '1');
        $this->getJson('/catalogo/carrito')->assertOk()->assertJsonPath('data.owner_id', $customer->id);
        $this->actingAs($this->admin)->getJson('/catalogo/carrito')->assertForbidden();
        $this->withHeader('X-Public-Cart-Owner', (string) $this->admin->id)->getJson('/catalogo/carrito')->assertOk()->assertJsonCount(0, 'data.items');
        $this->assertDatabaseCount('pos_drafts', 0);
        $this->assertDatabaseCount('public_catalog_requests', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_renamed_catalog_product_keeps_its_name_in_the_account_cart_and_quote(): void
    {
        $this->configure();
        DB::table('products')->where('id', $this->product)->update(['catalog_name' => 'Nombre comercial vigente']);
        $this->actingAs($this->admin)->withHeader('X-Public-Cart-Owner', (string) $this->admin->id);
        $this->get('/catalogo')->assertOk()->assertSee('Nombre comercial vigente');
        $operation = ['operation_id' => (string) Str::uuid(), 'action' => 'adjust', 'presentation_id' => $this->presentation, 'delta' => 1];
        $this->postJson('/catalogo/carrito', $operation)->assertOk()->assertJsonPath('data.items.0.name', 'Nombre comercial vigente');
        DB::table('products')->where('id', $this->product)->update(['catalog_name' => 'Segundo nombre comercial']);
        $this->getJson('/catalogo/carrito')->assertOk()->assertJsonPath('data.items.0.name', 'Segundo nombre comercial')->assertJsonPath('data.items.0.quantity', '1')->assertJsonPath('data.items.0.unit_price', '10.00');
        $quote = app(PublicCatalogService::class)->quoteCollaborationItems([['presentation_id' => $this->presentation, 'quantity' => 1]]);
        $this->assertSame('Segundo nombre comercial', $quote[0]['name']);
        $this->assertDatabaseHas('products', ['id' => $this->product, 'name' => 'Artículo autorizado']);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('pos_drafts', 0);
    }

    public function test_public_cart_combines_device_increments_rejects_stale_set_and_consumes_only_submitted_units(): void
    {
        $this->configure();
        $this->actingAs($this->admin)->withHeader('X-Public-Cart-Owner', (string) $this->admin->id);
        $make = fn ($delta) => ['operation_id' => (string) Str::uuid(), 'action' => 'adjust', 'presentation_id' => $this->presentation, 'delta' => $delta];
        $first = $make(1);
        $this->postJson('/catalogo/carrito', $first)->assertOk();
        $this->postJson('/catalogo/carrito', $make(1))->assertJsonPath('data.items.0.quantity', '2');
        $this->postJson('/catalogo/carrito', $first)->assertJsonPath('data.items.0.quantity', '2');
        $this->postJson('/catalogo/carrito', array_replace($first, ['delta' => 2]))->assertConflict();
        $this->postJson('/catalogo/carrito', ['operation_id' => (string) Str::uuid(), 'action' => 'set', 'presentation_id' => $this->presentation, 'quantity' => 7, 'expected_quantity' => 1])->assertConflict();
        $this->postJson('/catalogo/carrito', ['operation_id' => (string) Str::uuid(), 'action' => 'consume', 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]])->assertOk()->assertJsonPath('data.items.0.quantity', '1');
        $this->postJson('/catalogo/carrito', $make(-1))->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_public_cart_validates_quantities_and_refreshes_public_eligibility(): void
    {
        $this->configure();
        $this->actingAs($this->admin)->withHeader('X-Public-Cart-Owner', (string) $this->admin->id);
        $base = ['operation_id' => (string) Str::uuid(), 'action' => 'merge', 'items' => [['presentation_id' => $this->presentation, 'quantity' => 2]]];
        $this->postJson('/catalogo/carrito', array_replace($base, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 0]]]))->assertUnprocessable();
        $this->postJson('/catalogo/carrito', $base)->assertOk()->assertJsonPath('data.items.0.quantity', '2');
        DB::table('public_catalog_entries')->where('product_id', $this->product)->update(['active' => false]);
        $this->getJson('/catalogo/carrito')->assertOk()->assertJsonCount(0, 'data.items')->assertJsonPath('data.removed.0', $this->presentation);
        $this->postJson('/catalogo/carrito', array_replace($base, ['operation_id' => (string) Str::uuid()]))->assertUnprocessable();
    }

    public function test_existing_legacy_request_draft_is_claimed_only_when_explicitly_opened_on_device(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api');
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->assertJsonPath('data.draft_uuid', $uuid);
        $device = (string) Str::uuid();
        $this->withHeader('X-POS-Device', $device)->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->assertJsonPath('data.draft_uuid', $uuid);
        $this->assertDatabaseHas('pos_drafts', ['uuid' => $uuid, 'device_id' => $device]);
        $this->assertDatabaseCount('pos_drafts', 1);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_customer_can_track_only_with_private_link_without_personal_or_internal_data(): void
    {
        $this->configure();
        $result = $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated()->json('data');
        $id = DB::table('public_catalog_requests')->value('id');
        $page = $this->get($result['tracking_url'])->assertOk()->assertSee($result['reference'])->assertSee('Recibimos tu solicitud')->assertHeader('Referrer-Policy', 'no-referrer');
        foreach (['solicitud@example.test', '3125551234', 'Dirección de prueba', 'origin_latitude', 'assigned_to'] as $private) {
            $page->assertDontSee($private);
        }
        app(PublicCatalogService::class)->review($this->admin, $id, ['revision' => 0, 'status' => 'under_review']);
        $this->get($result['tracking_url'])->assertOk()->assertSee('Estamos revisando tu solicitud');
        $this->get(substr($result['tracking_url'], 0, -4).'AAAA')->assertNotFound();
        $this->get('/pedido/'.$id)->assertNotFound();
        $wrong = rtrim(strtr(base64_encode(\Illuminate\Support\Facades\Crypt::encryptString(json_encode(['purpose' => 'otro', 'id' => $id]))), '+/', '-_'), '=');
        $this->get('/pedido/'.$wrong)->assertNotFound();
        $repeat = $this->postJson('/catalogo/solicitudes', $this->body()); // distinct UUID is a separate request
        $repeat->assertCreated()->assertJsonStructure(['data' => ['tracking_url']]);
    }

    public function test_employee_can_change_products_and_quantities_without_admin_checklist(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $original = DB::table('public_catalog_requests')->value('payload_hash');
        DB::table('price_list_items')->update(['price' => 2500]);
        $role = \App\Models\Role::create(['name' => 'captura-solicitudes', 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'sales.record_own']);
        $seller = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550077']);
        $this->actingAs($seller, 'api');
        $body = ['revision' => 0, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 4, 'unit_price' => '1.00']]];
        $this->putJson('/api/cashier/public-requests/'.$id.'/items', $body)->assertOk()->assertJsonPath('data.items.0.quantity', '4')->assertJsonPath('data.items.0.unit_price', '10.00')->assertJsonPath('data.items.0.subtotal', '40.00')->assertJsonPath('data.assigned_to', $seller->id)->assertJsonPath('data.status', 'under_review');
        $this->putJson('/api/cashier/public-requests/'.$id.'/items', $body)->assertUnprocessable()->assertJsonPath('code', 'REQUEST_REVISION_CONFLICT');
        $this->assertSame($original, DB::table('public_catalog_requests')->value('payload_hash'));
        $audit = DB::table('inventory_audits')->where('action', 'public_request_items_updated')->first();
        $this->assertSame('2', Data::json($audit->old_values)['items'][0]['quantity']);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_replacing_a_product_resolves_its_public_price_and_keeps_original_items_in_audit(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $second = Product::findOrFail($this->product)->replicate();
        $second->forceFill(['name' => 'Artículo sustituto', 'catalog_handle' => 'replacement', 'catalog_name' => 'Artículo sustituto', 'sku' => 'REPLACE'])->save();
        $presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($second);
        $price = DB::table('price_list_items')->first();
        Data::insert('price_list_items', ['price_list_id' => $price->price_list_id, 'product_presentetion_id' => $presentation, 'client_type_id' => $price->client_type_id, 'price' => 250, 'currency' => 'MXN']);
        $this->actingAs($this->admin, 'api')->getJson('/api/cashier/public-requests/products?q=sustituto')->assertOk()->assertJsonPath('data.data.0.id', $second->id);
        $this->actingAs($this->admin, 'api')->putJson('/api/cashier/public-requests/'.$id.'/items', ['revision' => 0, 'items' => [['presentation_id' => $presentation, 'quantity' => 3, 'unit_price' => '0.00']]])->assertOk()->assertJsonPath('data.items.0.product_id', $second->id)->assertJsonPath('data.items.0.unit_price', '2.50')->assertJsonPath('data.items.0.subtotal', '7.50');
        $audit = DB::table('inventory_audits')->where('action', 'public_request_items_updated')->first();
        $this->assertSame($this->product, Data::json($audit->old_values)['items'][0]['product_id']);
    }

    public function test_item_changes_require_new_review_and_reject_other_owners_and_closed_requests(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $service = app(PublicCatalogService::class);
        $service->review($this->admin, $id, ['revision' => 0, 'status' => 'under_review']);
        $service->review($this->admin, $id, ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true]);
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550076']);
        $payload = ['revision' => 2, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 5]]];
        $url = '/api/cashier/public-requests/'.$id.'/items';
        $this->actingAs($other, 'api')->putJson($url, $payload)->assertUnprocessable()->assertJsonPath('code', 'REQUEST_ALREADY_ASSIGNED');
        $this->actingAs($this->admin, 'api')->putJson($url, $payload)->assertOk()->assertJsonPath('data.status', 'under_review')->assertJsonPath('data.checklist.0.state', 'pending');
        $this->putJson($url, ['revision' => 3, 'items' => []])->assertUnprocessable();
        $this->postJson('/api/cashier/public-requests/'.$id.'/review', ['revision' => 3, 'status' => 'cancelled'])->assertOk();
        $this->putJson($url, array_replace($payload, ['revision' => 4]))->assertUnprocessable();
    }

    public function test_completing_request_opens_unique_pos_sale_and_only_confirmation_registers_sale(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $url = '/api/cashier/public-requests/'.$id;
        foreach ([['under_review', 0], ['confirmed', 1], ['preparing', 2], ['ready', 3]] as [$status, $revision]) {
            $this->postJson($url.'/review', ['revision' => $revision, 'status' => $status, 'regulatory_reviewed' => true])->assertOk();
        }
        $this->postJson($url.'/review', ['revision' => 4, 'status' => 'completed'])->assertUnprocessable();
        // A previous cart is preserved as suspended before the request's sale is opened.
        $cart = $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertCreated()->json('data');
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->json('data.draft_uuid');
        $this->assertDatabaseHas('pos_drafts', ['uuid' => $cart['uuid'], 'status' => 'suspended']);
        $this->postJson($url.'/prepare', ['location_id' => $this->location])->assertOk()->assertJsonPath('data.draft_uuid', $uuid);
        $this->assertDatabaseCount('sales', 0);
        $this->putJson($url.'/items', ['revision' => 5, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]])->assertUnprocessable();
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->json('data');
        $payment = ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 2000, 'expected_total_cents' => 2000, 'physical_stock_confirmed' => true];
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', $payment)->assertOk();
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', $payment)->assertOk();
        $this->assertDatabaseCount('sales', 1);
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.sale_confirmed', true);
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'public_request_sale_confirmed')->count());
        $revision = DB::table('public_catalog_requests')->where('id', $id)->value('revision');
        $this->postJson($url.'/review', ['revision' => $revision, 'status' => 'cancelled'])->assertUnprocessable();
        // Even a legacy request with an outdated status cannot cancel a confirmed sale.
        DB::table('public_catalog_requests')->where('id', $id)->update(['status' => 'ready']);
        $this->getJson($url)->assertOk()->assertJsonFragment(['status' => 'cancelled', 'label' => 'Cancelar solicitud', 'reason' => 'La solicitud tiene una venta confirmada. La cancelación de la venta se gestiona desde el POS.', 'secondary' => true]);
        $this->postJson($url.'/review', ['revision' => $revision, 'status' => 'cancelled'])->assertUnprocessable();
        $this->assertDatabaseCount('sales', 1);

    }

    public function test_workspace_inbox_search_filters_unread_and_customer_names_are_private(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['name' => 'José Muñoz']))->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $this->get('/cashier/solicitudes')->assertRedirect('/login');
        $this->actingAs($this->admin)->get('/cashier/solicitudes')->assertOk()->assertSee('Solicitudes del catálogo')->assertDontSee('Identificador del empleado');
        $this->actingAs($this->admin, 'api');
        $url = '/api/cashier/public-requests';
        $this->getJson($url.'?group=new&q=Jose')->assertOk()->assertJsonPath('data.requests.total', 1)->assertJsonPath('data.requests.data.0.customer_name', 'José Muñoz')->assertJsonPath('data.requests.data.0.unread', true)->assertJsonPath('data.requests.data.0.employee_name', 'Sin asignar');
        $this->getJson($url.'?q=nadie')->assertOk()->assertJsonPath('data.requests.total', 0);
        $this->getJson($url.'?group=history')->assertOk()->assertJsonPath('data.requests.total', 0);
        $this->getJson($url.'?mine=1')->assertOk()->assertJsonPath('data.requests.total', 0);
        $this->postJson($url.'/'.$id.'/read')->assertOk();
        $this->getJson($url.'?unread=1')->assertOk()->assertJsonPath('data.requests.total', 0)->assertJsonPath('data.unread', 0);
        $this->postJson($url.'/'.$id.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->getJson($url.'?group=review&mine=1&status=under_review')->assertOk()->assertJsonPath('data.requests.total', 1)->assertJsonPath('data.requests.data.0.employee_name', $this->admin->name);
        $this->getJson($url.'?group=invalid')->assertUnprocessable();
        $this->assertDatabaseCount('inventory_audits', 3); // configure, product approval, review; read tracking is not a state transition.
    }

    public function test_workspace_pagination_permission_and_unread_are_scoped_to_employee(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $source = (array) DB::table('public_catalog_requests')->first();
        $id = $source['id'];
        unset($source['id']);
        foreach (range(1, 21) as $index) {
            DB::table('public_catalog_requests')->insert(array_replace($source, ['uuid' => (string) Str::uuid(), 'reference' => 'SOL-PRUEBA-'.$index]));
        }
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550099']);
        $this->actingAs($this->admin, 'api');
        $this->getJson('/api/cashier/public-requests?page=2')->assertOk()->assertJsonPath('data.requests.total', 22)->assertJsonCount(2, 'data.requests.data');
        $this->actingAs($other, 'api')->postJson('/api/cashier/public-requests/'.$id.'/read')->assertOk();
        $this->actingAs($this->admin, 'api')->getJson('/api/cashier/public-requests?unread=1')->assertOk()->assertJsonPath('data.requests.total', 1);
        $role = \App\Models\Role::create(['name' => 'sin-acceso-solicitudes', 'permissions_configured' => true]);
        $denied = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550098']);
        $this->actingAs($denied)->get('/cashier/solicitudes')->assertForbidden();
        $this->actingAs($denied, 'api')->getJson('/api/cashier/public-requests')->assertForbidden();
        $this->getJson('/api/cashier/public-requests/'.$id)->assertForbidden();
        $this->postJson('/api/cashier/public-requests/'.$id.'/read')->assertForbidden();
    }

    public function test_contextual_actions_checklist_and_history_follow_domain_transitions(): void
    {
        $this->configure();
        $p = Product::findOrFail($this->product);
        $p->forceFill(['name' => 'Cañón · Unidad', 'catalog_name' => 'Cañón · Unidad'])->save();
        DB::table('product_presentations')->where('id', $this->presentation)->update(['name' => 'Unidad']);
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api');
        $url = '/api/cashier/public-requests/'.$id;
        $r = $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.display_name', 'Cañón')->assertJsonPath('data.items.0.presentation_label', 'Unidad')->assertJsonPath('data.items.0.subtotal', '20.00')->assertJsonPath('data.checklist.0.state', 'pending');
        $this->assertSame(['under_review', 'rejected', 'cancelled'], array_column($r->json('data.actions'), 'status'));
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'ready'])->assertUnprocessable();
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed'])->assertUnprocessable();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk()->assertJsonPath('data.checklist.0.state', 'completed')->assertJsonPath('data.activity.2.label', 'Revisión confirmada');
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertDatabaseHas('inventory_audits', ['action' => 'public_request_reviewed', 'entity_id' => $id]);
    }

    public function test_assignment_search_and_reassignment_reason_keep_concurrency_checks(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $other = User::factory()->create(['role_id' => 1, 'name' => 'Ángela Instaladora', 'phone' => '3125550088']);
        $this->actingAs($this->admin, 'api');
        $this->getJson('/api/cashier/public-requests/employees?q=Angela')->assertOk()->assertJsonPath('data.0.name', 'Ángela Instaladora')->assertJsonPath('data.0.roles', 'Administrador');
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/assign', ['revision' => 0, 'user_id' => $other->id])->assertOk()->assertJsonPath('data.employee_name', 'Ángela Instaladora');
        $this->postJson($url.'/assign', ['revision' => 1, 'user_id' => $this->admin->id])->assertUnprocessable();
        $this->postJson($url.'/assign', ['revision' => 0, 'user_id' => $this->admin->id, 'reason' => 'Cambio de turno'])->assertUnprocessable();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertUnprocessable()->assertJsonPath('code', 'REQUEST_ALREADY_ASSIGNED');
        $this->postJson($url.'/assign', ['revision' => 1, 'user_id' => $this->admin->id, 'reason' => 'Cambio de turno'])->assertOk();
        $this->assertSame(2, DB::table('inventory_audits')->where('action', 'public_request_assigned')->count());
    }

    public function test_delivery_defaults_off_quotes_radius_snapshot_and_rejects_outside_coverage(): void
    {
        $this->configure(true);
        $input = array_replace($this->body(), ['delivery' => true, 'latitude' => 19.24, 'longitude' => -103.72]);
        $r = $this->postJson('/catalogo/solicitudes', $input)->assertCreated();
        $this->assertStringNotContainsString('origin_latitude', $r->getContent());
        $quote = Data::json(DB::table('public_catalog_requests')->value('delivery_quote'));
        $this->assertSame(8000, $quote['fee_cents']);
        $this->assertFalse($quote['authorized']);
        $this->assertSame('radius', $quote['method']);
        $this->postJson('/catalogo/solicitudes', array_replace($input, ['request_id' => (string) Str::uuid(), 'latitude' => 30]))->assertUnprocessable()->assertJsonPath('code', 'DELIVERY_OUTSIDE_COVERAGE');
        $manual = app(DeliveryFeeService::class)->quote(array_replace($quote['configuration'], ['distance_method' => 'road']), $input);
        $this->assertSame('manual_review', $manual['status']);
        $this->assertNull($manual['fee_cents']);
    }

    public function test_delivery_review_uses_original_tariff_and_requires_independent_authorizations(): void
    {
        $this->configure(true);
        $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['delivery' => true]))->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($this->admin, 'api');
        $url = '/api/cashier/public-requests/'.$id;
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $config = app(PublicCatalogService::class)->settings();
        app(PublicCatalogService::class)->configure($this->admin, array_replace($config, ['revision' => 1, 'minimum_fee' => '300.00']));
        $this->postJson($url.'/delivery', ['revision' => 1, 'reason' => 'Dirección y coordenadas verificadas', 'latitude' => 19.24, 'longitude' => -103.72])->assertOk()->assertJsonPath('data.delivery_quote.fee_cents', 8000)->assertJsonPath('data.delivery_quote.authorized', false);
        $this->postJson($url.'/review', ['revision' => 2, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertConflict();
        $collaboration = app(\App\Services\PublicCatalog\RequestCollaboration::class);
        $proposal = $collaboration->state($id, $this->admin);
        $this->assertSame('80.00', $proposal['draft']['delivery']['fee']);
        $this->assertArrayNotHasKey('configuration', $proposal['draft']['delivery']);
        $collaboration->mutate($id, ['revision' => $proposal['revision'], 'operation_id' => (string) Str::uuid(), 'action' => 'accept', 'proposal_revision' => $proposal['proposal_revision']]);
        $this->postJson($url.'/review', ['revision' => 3, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $this->postJson($url.'/review', ['revision' => 4, 'status' => 'preparing'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 5, 'status' => 'ready'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 6, 'status' => 'authorized_delivery', 'regulatory_reviewed' => true])->assertUnprocessable();
        $this->postJson($url.'/review', ['revision' => 6, 'status' => 'authorized_delivery', 'regulatory_reviewed' => true, 'transport_authorized' => true, 'products_authorized' => true, 'destination_authorized' => true])->assertOk()->assertJsonPath('data.delivery_quote.authorized', true);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_administrator_can_assign_active_employee_with_revision_and_audit(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550002']);
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/public-requests/'.$id.'/assign', ['revision' => 0, 'user_id' => $other->id, 'reason' => 'Atención asignada por administración'])->assertOk()->assertJsonPath('data.assigned_to', $other->id)->assertJsonPath('data.status', 'under_review');
        $this->postJson('/api/cashier/public-requests/'.$id.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertUnprocessable()->assertJsonPath('code', 'REQUEST_ALREADY_ASSIGNED');
        $this->assertDatabaseHas('inventory_audits', ['actor_id' => $this->admin->id, 'action' => 'public_request_assigned', 'entity_id' => $id]);
    }

    public function test_sales_permission_does_not_grant_public_configuration_or_regulatory_confirmation(): void
    {
        $this->configure();
        $this->postJson('/catalogo/solicitudes', $this->body())->assertCreated();
        $role = \App\Models\Role::create(['name' => 'pos-request-reader', 'description' => 'Prueba', 'active' => true, 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'sales.record_own']);
        $seller = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550003']);
        $id = DB::table('public_catalog_requests')->value('id');
        $this->actingAs($seller, 'api')->getJson('/api/cashier/public-requests')->assertOk();
        $this->getJson('/api/cashier/public-requests/configuration')->assertForbidden();
        $this->getJson('/api/cashier/public-requests/employees')->assertForbidden();
        $this->getJson('/api/cashier/public-requests/'.$id)->assertOk()->assertJsonPath('data.can_manage', false);
        $this->actingAs($seller)->get('/cashier/solicitudes')->assertOk();
        $this->actingAs($seller, 'api');
        $this->postJson('/api/cashier/public-requests/'.$id.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson('/api/cashier/public-requests/'.$id.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertForbidden();
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_shipping_request_requires_an_address_and_storefront_keeps_checkout_separate(): void
    {
        $this->configure(true);
        $this->get('/catalogo')->assertOk()->assertSee('data-shop-panel="catalogo"', false)->assertSee('data-shop-panel="carrito"', false)->assertSee('data-shop-panel="datos"', false)->assertSee('Continuar con mis datos')->assertSee('Enviar mi solicitud');
        $this->postJson('/catalogo/solicitudes', array_replace($this->body(), ['delivery' => true, 'address' => '']))->assertUnprocessable()->assertJsonValidationErrors('address');
        $this->assertDatabaseCount('public_catalog_requests', 0);
    }

    public function test_storefront_filters_use_real_families_and_aliases_and_hide_private_options(): void
    {
        $this->configure();
        $second = Product::findOrFail($this->product)->replicate();
        $second->forceFill(['name' => 'Otro producto público', 'catalog_name' => 'Otro producto público', 'catalog_handle' => 'public-second', 'sku' => 'PUBLIC-SECOND'])->save();
        app(PublicCatalogService::class)->approveProduct($this->admin, $second->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Autorización de prueba']);
        $family = Data::insert('product_families', ['name' => 'Luces de celebración', 'normalized' => 'luces de celebracion', 'aliases' => ['Otras luces'], 'active' => true, 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id]);
        Data::insert('product_family_product', ['product_id' => $this->product, 'family_id' => $family, 'created_by' => $this->admin->id]);
        $alias = Data::insert('inventory_product_aliases', ['product_id' => $this->product, 'alias' => 'Nombre conocido', 'normalized' => 'nombre conocido', 'kind' => 'alias', 'active' => true, 'created_by' => $this->admin->id]);
        $private = Product::findOrFail($this->product)->replicate();
        $private->forceFill(['name' => 'No publicado', 'catalog_name' => 'No publicado', 'catalog_handle' => 'private-filter', 'sku' => 'PRIVATE-FILTER', 'active' => false])->save();
        Data::insert('inventory_product_aliases', ['product_id' => $private->id, 'alias' => 'Nombre interno privado', 'normalized' => 'nombre interno privado', 'kind' => 'alias', 'active' => true, 'created_by' => $this->admin->id]);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 2)->assertJsonPath('data.filters.types.0.name', 'Luces de celebración')->assertJsonMissingPath('data.filters.names')->assertDontSee('Nombre interno privado');
        foreach (['tipo='.$family, 'tipo='.$family.'&nombre='.$alias, 'q=Nombre%20conocido'] as $filter) {
            $this->getJson('/catalogo/datos?'.$filter)->assertOk()->assertJsonPath('data.products.total', 1)->assertJsonPath('data.products.data.0.id', $this->product);
        }
        $this->getJson('/catalogo/datos?nombre='.$alias)->assertOk()->assertJsonPath('data.products.total', 2);
        $this->get('/catalogo?tipo='.$family.'&nombre='.$alias)->assertOk()->assertSee('Tipo de producto')->assertDontSee('Otros nombres')->assertDontSee('name="nombre"', false)->assertDontSee('Pasos de tu solicitud')->assertDontSee('data-step-link', false)->assertSee('Limpiar filtros');
    }

    public function test_publication_dates_and_public_category_visibility_never_change_product_data(): void
    {
        $this->configure();
        $original = Product::findOrFail($this->product)->getAttributes();
        DB::table('public_catalog_entries')->where('product_id', $this->product)->update(['visible_from' => now()->addDay()]);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 0);
        $this->postJson('/catalogo/solicitudes', $this->body())->assertUnprocessable();
        DB::table('public_catalog_entries')->where('product_id', $this->product)->update(['visible_from' => null, 'visible_until' => now()->subMinute()]);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 0);
        DB::table('public_catalog_entries')->where('product_id', $this->product)->update(['visible_until' => null]);
        $family = DB::table('product_families')->insertGetId(['name' => 'Tipo oculto', 'normalized' => 'tipo oculto', 'active' => true, 'aliases' => '[]', 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id]);
        DB::table('product_family_product')->insert(['product_id' => $this->product, 'family_id' => $family, 'created_by' => $this->admin->id]);
        $settings = app(\App\Services\Website\WebsiteSettings::class);
        $settings->save($this->admin, \App\Services\Website\WebsiteSettings::DEFAULTS + ['revision' => 0]);
        $data = $settings->read()['configuration'];
        $data['hidden_family_ids'] = [$family];
        $settings->save($this->admin, $data + ['revision' => 1]);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 0);
        $this->postJson('/catalogo/solicitudes', $this->body())->assertUnprocessable();
        $this->assertSame($original, Product::findOrFail($this->product)->getAttributes());
        $this->assertDatabaseHas('product_families', ['id' => $family, 'active' => true]);
    }

    public function test_delivery_modes_use_panel_rates_and_pickup_does_not_require_address(): void
    {
        $this->configure(true);
        $service = app(PublicCatalogService::class);
        $service->configure($this->admin, array_replace($service->settings(), ['revision' => 1]));
        $config = $service->settings();
        $config['rapid_fee'] = '149.90';
        $config['scheduled_fee'] = '55.50';
        $config['revision'] = 2;
        $service->configure($this->admin, $config);
        foreach (['rapid' => 14990, 'scheduled' => 5550, 'pickup' => null] as $method => $fee) {
            $body = $this->body();
            $body['delivery_method'] = $method;
            $body['payment_method'] = 'transfer';
            $body['delivery'] = false;
            if ($method === 'pickup') {
                unset($body['address']);
            }
            $this->postJson('/catalogo/solicitudes', $body)->assertCreated();
            $r = DB::table('public_catalog_requests')->where('uuid', $body['request_id'])->first();
            $customer = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($r->customer), true);
            $this->assertSame($method, $customer['delivery_method']);
            $this->assertSame('transfer', $customer['payment_method']);
            $this->assertSame($fee, $r->delivery_quote ? json_decode($r->delivery_quote, true)['fee_cents'] : null);
        }
        $body = $this->body();
        $body['delivery_method'] = 'rapid';
        unset($body['address']);
        $this->postJson('/catalogo/solicitudes', $body)->assertUnprocessable();
    }

    private function enableMercadoPago(): void
    {
        config(['mercadopago.enabled' => true, 'mercadopago.access_token' => 'synthetic-access-token', 'mercadopago.webhook_secret' => 'synthetic-webhook-secret', 'mercadopago.seller_id' => '12345']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
    }

    public function test_checkout_uses_server_total_and_one_durable_order_and_rejects_fake_return_status(): void
    {
        $this->configure(true);
        $this->enableMercadoPago();
        \Illuminate\Support\Facades\Http::fake(['api.mercadopago.com/v1/orders' => \Illuminate\Support\Facades\Http::response(['id' => 'ORD_TEST', 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD_TEST'])]);
        $body = $this->body();
        $body['delivery_method'] = 'scheduled';
        $body['payment_method'] = 'mercadopago';
        $body['amount_cents'] = 1;
        $result = $this->postJson('/catalogo/solicitudes', $body)->assertCreated()->assertJsonPath('data.checkout_url', 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD_TEST')->json('data');
        $this->postJson('/catalogo/solicitudes', $body)->assertCreated();
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r['total_amount'] === '90.00' && $r['config']['online']['auto_return'] === 'all' && $r->hasHeader('X-Idempotency-Key'));
        $this->assertDatabaseHas('public_request_payments', ['amount_cents' => 9000, 'status' => 'created']);
        $this->get($result['tracking_url'].'?status=approved&collection_status=approved')->assertOk()->assertDontSee('Pago confirmado');
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_checkout_reuses_exact_idempotency_key_after_unknown_response(): void
    {
        $this->configure();
        $this->enableMercadoPago();
        $body = $this->body();
        $body['payment_method'] = 'mercadopago';
        $calls = [];
        \Illuminate\Support\Facades\Http::fake(function ($r) use (&$calls) {
            $calls[] = ['key' => $r->header('X-Idempotency-Key'), 'body' => $r->data()];
            if (count($calls) === 1) {
                throw new \Illuminate\Http\Client\ConnectionException('Synthetic timeout');
            }

            return \Illuminate\Support\Facades\Http::response(['id' => 'ORD_TIMEOUT', 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD_TIMEOUT']);
        });
        $this->postJson('/catalogo/solicitudes', $body)->assertStatus(503);
        $this->postJson('/catalogo/solicitudes', $body)->assertCreated();
        $this->assertSame($calls[0], $calls[1]);
        $this->assertDatabaseCount('public_request_payments', 1);
        $this->assertDatabaseCount('public_catalog_requests', 1);
    }

    public function test_webhook_requires_signature_and_queries_provider_before_confirming_money(): void
    {
        $this->configure();
        $this->enableMercadoPago();
        \Illuminate\Support\Facades\Http::fake(['api.mercadopago.com/v1/orders' => \Illuminate\Support\Facades\Http::response(['id' => 'ORD_SIGNED', 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD_SIGNED'])]);
        $body = $this->body();
        $body['payment_method'] = 'mercadopago';
        $this->postJson('/catalogo/solicitudes', $body)->assertCreated();
        $row = DB::table('public_request_payments')->first();
        $this->postJson('/payments/mercadopago/webhook?data.id=ORD_SIGNED&type=order', ['type' => 'order'])->assertUnauthorized();
        $provider = ['id' => 'ORD_SIGNED', 'external_reference' => $row->uuid, 'user_id' => '12345', 'currency' => 'MXN', 'total_amount' => '20.00', 'total_paid_amount' => '20.00', 'status' => 'processed', 'status_detail' => 'accredited', 'last_updated_date' => now()->toIso8601String()];
        \Illuminate\Support\Facades\Http::fake(['api.mercadopago.com/v1/orders/ORD_SIGNED' => \Illuminate\Support\Facades\Http::response($provider)]);
        $ts = (string) time();
        $rid = 'synthetic-notification';
        $sig = hash_hmac('sha256', 'id:ORD_SIGNED;request-id:'.$rid.';ts:'.$ts.';', 'synthetic-webhook-secret');
        $headers = ['x-request-id' => $rid, 'x-signature' => 'ts='.$ts.',v1='.$sig];
        $this->withHeaders($headers)->postJson('/payments/mercadopago/webhook?data.id=ORD_SIGNED&type=order', ['type' => 'order', 'data' => ['id' => 'FORGED_BODY']])->assertOk();
        $this->withHeaders($headers)->postJson('/payments/mercadopago/webhook?data.id=ORD_SIGNED&type=order', ['type' => 'order'])->assertOk();
        $this->assertDatabaseHas('public_request_payments', ['id' => $row->id, 'status' => 'approved']);
        $this->assertDatabaseCount('public_request_payments', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->assertNotNull(DB::table('public_request_payments')->value('verified_at'));
    }

    public function test_wrong_provider_amount_or_merchant_cannot_mark_a_payment_as_paid(): void
    {
        $this->configure();
        $this->enableMercadoPago();
        \Illuminate\Support\Facades\Http::fake(['api.mercadopago.com/v1/orders' => \Illuminate\Support\Facades\Http::response(['id' => 'ORD_WRONG', 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD_WRONG'])]);
        $body = $this->body();
        $body['payment_method'] = 'mercadopago';
        $this->postJson('/catalogo/solicitudes', $body)->assertCreated();
        $row = DB::table('public_request_payments')->first();
        $provider = ['id' => 'ORD_WRONG', 'external_reference' => $row->uuid, 'user_id' => '12345', 'currency' => 'MXN', 'total_amount' => '20.00', 'total_paid_amount' => '20.00', 'status' => 'processed', 'status_detail' => 'accredited', 'last_updated_date' => now()->toIso8601String()];
        foreach ([['user_id' => 'OTHER'], ['currency' => 'USD'], ['total_amount' => '0.01']] as $invalid) {
            \Illuminate\Support\Facades\Http::fake(['api.mercadopago.com/v1/orders/ORD_WRONG' => \Illuminate\Support\Facades\Http::response(array_replace($provider, $invalid))]);
            try {
                app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->synchronize('ORD_WRONG');
                $this->fail('Payment mismatch accepted');
            } catch (\App\Services\Inventory\InventoryException) {
            }
            $this->assertDatabaseHas('public_request_payments', ['id' => $row->id, 'status' => 'created', 'verified_at' => null]);
        }

    }

    public function test_old_provider_state_cannot_undo_verified_approval(): void
    {
        $this->configure();
        $this->enableMercadoPago();
        \Illuminate\Support\Facades\Http::fake(['api.mercadopago.com/v1/orders' => \Illuminate\Support\Facades\Http::response(['id' => 'ORD_ORDERED', 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD_ORDERED'])]);
        $body = $this->body();
        $body['payment_method'] = 'mercadopago';
        $this->postJson('/catalogo/solicitudes', $body)->assertCreated();
        $payment = DB::table('public_request_payments')->first();
        $provider = ['id' => 'ORD_ORDERED', 'external_reference' => $payment->uuid, 'user_id' => '12345', 'currency' => 'MXN', 'total_amount' => '20.00', 'total_paid_amount' => '20.00', 'status' => 'processed', 'status_detail' => 'accredited', 'last_updated_date' => now()->startOfSecond()->addMilliseconds(900)->toISOString()];
        \Illuminate\Support\Facades\Http::fake(['api.mercadopago.com/v1/orders/ORD_ORDERED' => \Illuminate\Support\Facades\Http::sequence()->push($provider)->push(array_replace($provider, ['status' => 'processing', 'total_paid_amount' => '0.00', 'last_updated_date' => now()->startOfSecond()->addMilliseconds(100)->toISOString()]))]);
        $checkout = app(\App\Services\PublicCatalog\MercadoPagoCheckout::class);
        $checkout->synchronize('ORD_ORDERED');
        $checkout->synchronize('ORD_ORDERED');
        $this->assertDatabaseHas('public_request_payments', ['id' => $payment->id, 'status' => 'approved']);
    }
}
