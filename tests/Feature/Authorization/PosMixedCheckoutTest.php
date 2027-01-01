<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosMixedCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $location;

    private Product $product;

    private int $season;

    private int $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(12, 0));
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3120000000']);
        $owner = User::factory()->create(['role_id' => 1, 'phone' => '3120000001']);
        $this->actingAs($this->admin, 'api');
        $this->location = Data::insert('inventory_locations', ['name' => 'Origen', 'code' => 'MAIN', 'type' => 'warehouse']);
        $p = new Product;
        $p->forceFill(['name' => 'Artículo', 'description' => '', 'sku' => 'MIX', 'unit' => 'pz', 'sale_price' => '10.00', 'product_role_id' => 1, 'requires_document_review' => false, 'tracks_inventory' => true, 'is_sellable' => true])->save();
        $this->product = $p;
        app(InventoryMovementService::class)->record($p->id, 15, null, $this->location, 'adjustment_in', $this->admin->id, 'Saldo de prueba');
        $this->account = $this->postJson('/api/commercial/accounts', ['name' => 'Cuenta real', 'type' => 'stand', 'mode' => 'consignment', 'principal_id' => $owner->id, 'authorization' => 'approved', 'active' => true])->assertCreated()->json('data.id');
        $this->season = $this->postJson('/api/commercial/accounts/'.$this->account.'/seasons', ['year' => 2026])->assertCreated()->json('data.id');
    }

    private function draft(array $modes = ['cash', 'credit', 'consignment'], ?string $totalWeight = null): array
    {
        $uuid = (string) Str::uuid();
        $d = $this->postJson('/api/cashier/drafts', ['uuid' => $uuid])->assertCreated()->json('data');

        return $this->putJson('/api/cashier/drafts/'.$uuid, ['total_weight_kg' => $totalWeight, 'request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'season_id' => $this->season, 'sale_mode' => count($modes) > 1 ? 'mixed' : $modes[0], 'mode_amounts' => count($modes) > 1 ? array_combine($modes, array_map(fn ($m) => ['cash' => '20.00', 'credit' => '30.00', 'consignment' => '40.00'][$m], $modes)) : [], 'items' => array_map(fn ($mode) => ['line_uuid' => (string) Str::uuid(), 'product_id' => $this->product->id, 'quantity' => ['cash' => '2', 'credit' => '3', 'consignment' => '4'][$mode], 'captured_name' => 'Artículo', 'price_state' => 'registered', 'unit_price' => '10.00', 'reference_price' => '10.00'], $modes)])->assertOk()->json('data');
    }

    private function payment(array $d): array
    {
        return ['revision' => $d['revision'], 'date' => '2026-12-06', 'expected_total_cents' => $d['totals']['known_total_cents'], 'cash_received_cents' => 1500, 'transfer_received_cents' => 500, 'method' => 'mixed', 'physical_stock_confirmed' => true];
    }

    public function test_credit_checkout_without_shipping_records_debt_and_no_payment_idempotently(): void
    {
        $draft = $this->draft(['credit']);
        $body = array_replace($this->payment($draft), ['cash_received_cents' => 0, 'transfer_received_cents' => 0, 'method' => 'cash']);
        $url = '/api/cashier/drafts/'.$draft['uuid'].'/confirm';
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($url, $body)->assertOk()->assertJsonPath('data.receipt.sale_mode', 'credit')
                ->assertJsonPath('data.receipt.amount_cents', 0)->assertJsonPath('data.receipt.totals_by_mode.credit', 3000)
                ->assertJsonPath('data.receipt.cash_received_cents', 0)->assertJsonPath('data.receipt.transfer_received_cents', 0);
        }
        $this->assertDatabaseCount('pos_checkouts', 1);
        $this->assertDatabaseCount('commercial_operations', 1);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->assertSame(0, DB::table('commercial_operations')->where('type', 'payment')->count());
        $this->assertSame(3000, (int) DB::table('commercial_ledger')->sum('amount_cents'));
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $this->location, 'product_id' => $this->product->id, 'quantity' => 12]);
    }

    public function test_credit_reports_the_untracked_article_before_checkout_and_preserves_inventory(): void
    {
        $draft = $this->draft(['credit']);
        DB::table('products')->where('id', $this->product->id)->update(['tracks_inventory' => false]);
        $view = $this->getJson('/api/cashier/drafts/'.$draft['uuid'])->assertOk()->assertJsonPath('data.can_confirm', false)->json('data');
        $this->assertStringContainsString('Artículo', implode(' ', $view['blockers']));
        $this->assertStringContainsString('control de inventario por cantidad', implode(' ', $view['items'][0]['blockers']));
        $body = array_replace($this->payment($draft), ['cash_received_cents' => 0, 'transfer_received_cents' => 0, 'method' => 'cash']);
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertUnprocessable()->assertJsonPath('code', 'DRAFT_BLOCKED');
        $this->assertDatabaseCount('pos_checkouts', 0);
        $this->assertDatabaseCount('commercial_operations', 0);
        $this->assertDatabaseCount('commercial_ledger', 0);
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $this->location, 'product_id' => $this->product->id, 'quantity' => 15]);
    }

    public function test_mixed_checkout_is_atomic_recoverable_and_counts_only_cash_lines_as_received(): void
    {
        $d = $this->draft();
        $body = $this->payment($d);
        $url = '/api/cashier/drafts/'.$d['uuid'].'/confirm';
        $r = $this->postJson($url, $body)->assertOk()->assertJsonPath('data.receipt.amount_cents', 2000)->assertJsonPath('data.receipt.totals_by_mode.credit', 3000)->assertJsonPath('data.receipt.totals_by_mode.consignment', 4000)->json('data');
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.checkout.uuid', $r['checkout']['uuid']);
        $this->assertDatabaseCount('pos_checkouts', 1);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->assertDatabaseCount('commercial_operations', 2);
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $this->location, 'product_id' => $this->product->id, 'quantity' => 6]);
        $this->assertSame(2000, (int) DB::table('commercial_operations')->where('type', 'payment')->whereNotNull('confirmed_at')->sum('amount_cents'));
        $this->assertSame(3000, (int) DB::table('commercial_ledger')->sum('amount_cents'));
        $this->getJson('/api/cashier/checkouts/'.$d['uuid'])->assertOk()->assertJsonPath('data.receipt.delivery_value_cents', 9000);
        $this->get('/api/cashier/checkouts/'.$d['uuid'].'/receipt.pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->getJson('/api/cashier/sales')->assertOk()->assertJsonPath('data.received_cents', 2000);
        $this->getJson('/api/sales/checkouts')->assertOk()->assertJsonPath('data.data.0.uuid', $d['uuid']);
        $this->get('/api/sales/checkouts/'.$d['uuid'].'/receipt.pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_failed_cash_payment_rolls_back_commercial_deliveries_and_keeps_cart_editable(): void
    {
        $d = $this->draft();
        $body = $this->payment($d);
        $body['cash_received_cents'] = 0;
        $body['transfer_received_cents'] = 0;
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $body)->assertStatus(422);
        $this->assertDatabaseCount('pos_checkouts', 0);
        $this->assertDatabaseCount('commercial_operations', 0);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $this->location, 'quantity' => 15]);
        $this->getJson('/api/cashier/drafts/'.$d['uuid'])->assertOk()->assertJsonPath('data.status', 'open');
    }

    public function test_season_abono_has_no_sale_application_and_final_close_is_immutable(): void
    {
        $d = $this->draft(['credit', 'consignment']);
        $body = $this->payment($d);
        $body['cash_received_cents'] = 0;
        $body['transfer_received_cents'] = 0;
        $body['method'] = 'cash';
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $body)->assertOk();
        $pay = ['request_id' => (string) Str::uuid(), 'season_id' => $this->season, 'date' => '2026-12-06', 'amount' => '10.00', 'method' => 'transfer'];
        $this->postJson('/api/cashier/season-payments', $pay)->assertOk();
        $this->postJson('/api/cashier/season-payments', $pay)->assertOk();
        $this->assertDatabaseCount('commercial_applications', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $url = '/api/commercial/accounts/'.$this->account.'/seasons/'.$this->season;
        $this->postJson($url.'/close')->assertOk()->assertJsonPath('data.is_final', true)->assertJsonPath('data.settlement_cents', 6000);
        $this->postJson($url.'/close')->assertOk()->assertJsonPath('data.settlement_cents', 6000);
        $pay['request_id'] = (string) Str::uuid();
        $this->postJson('/api/cashier/season-payments', $pay)->assertStatus(422);
    }

    public function test_completed_cash_sale_allows_customer_completion_and_reprints_pdf_without_changing_money_or_stock(): void
    {
        $data = ['request_id' => (string) Str::uuid(), 'date' => '2026-12-06', 'client_name' => 'Venta al público', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'cash_received_cents' => 2000, 'items' => [['product_id' => $this->product->id, 'quantity' => '2']]];
        $sale = $this->postJson('/api/cashier/sales', $data)->assertCreated()->json('data.sale');
        $before = DB::table('inventory_movements')->count();
        $this->putJson('/api/sales/'.$sale['id'].'/customer', ['client_name' => 'Cliente identificado', 'client_phone' => '3121234567', 'client_address' => 'Dirección actualizada', 'client_permit' => 'Permiso real'])->assertOk()->assertJsonPath('sale.client_name', 'Cliente identificado');
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->assertSame(2000, (int) DB::table('cashier_receipts')->sum('amount_cents'));
        $this->assertDatabaseCount('cashier_customer_revisions', 1);
        $this->getJson('/api/cashier/sales/'.$sale['id'])->assertOk()->assertJsonPath('data.receipt.customer.name', 'Cliente identificado')->assertJsonPath('data.receipt.customer_revision', 1);
        $this->get('/api/sales/'.$sale['id'].'/receipt.pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $full = $this->getJson('/api/sales/'.$sale['id'])->json();
        $payload = $full['sale'];
        $payload['items'] = array_map(fn ($l) => ['product_id' => $l['product_id'], 'quantity' => '99', 'unit_price' => '10.00'], $full['items']);
        $this->putJson('/api/sales/'.$sale['id'], $payload)->assertStatus(422);
        $this->assertDatabaseCount('cashier_customer_revisions', 1);
    }

    public function test_admin_discounts_accumulate_and_allocate_exact_centavos_between_modes(): void
    {
        $d = $this->draft();
        $rules = ['total' => ['type' => 'amount', 'value' => '10.01']];
        $input = ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'season_id' => $this->season, 'discounts' => $rules, 'sale_mode' => 'mixed', 'mode_amounts' => ['cash' => '9.99', 'credit' => '30.00', 'consignment' => '40.00'], 'items' => array_map(fn ($l) => ['line_uuid' => $l['line_uuid'], 'product_id' => $l['product_id'], 'quantity' => (string) (int) $l['quantity'], 'captured_name' => $l['captured_name'], 'unit_price' => '10.00', 'reference_price' => '10.00', 'price_state' => 'registered'], $d['items'])];
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], $input)->assertOk()->assertJsonPath('data.totals.known_total_cents', 7999)->json('data');
        $body = $this->payment($d);
        $body['cash_received_cents'] = 999;
        $body['transfer_received_cents'] = 0;
        $body['method'] = 'cash';
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $body)->assertOk()->assertJsonPath('data.receipt.discount_cents', 1001)->assertJsonPath('data.receipt.amount_cents', 999);
        $this->assertSame(3000, (int) DB::table('commercial_ledger')->sum('amount_cents'));
        $this->assertSame(500000000000, \App\Services\Cashier\PosDiscountService::proportion(1000000000000, 25000000000000, 50000000000000));
    }

    public function test_pending_payment_intent_survives_failure_and_confirmed_payment_recovers_same_receipt(): void
    {
        $payload = ['request_id' => (string) Str::uuid(), 'season_id' => $this->season, 'date' => '2026-12-06', 'amount' => '1.00', 'method' => 'transfer'];
        $r = $this->postJson('/api/cashier/season-payments', $payload)->assertOk()->json('data');
        $this->getJson('/api/cashier/season-payments/current')->assertOk()->assertJsonPath('data.payment.status', 'confirmed')->assertJsonPath('data.payment.receipt.id', $r['id']);
        $this->postJson('/api/cashier/season-payments', $payload)->assertOk()->assertJsonPath('data.id', $r['id']);
        $this->assertDatabaseCount('commercial_operations', 1);
        $payload['amount'] = '2.00';
        $this->postJson('/api/cashier/season-payments', $payload)->assertStatus(422);
    }

    public function test_only_administrator_authorizes_discount_and_full_bonus_can_finish_at_zero(): void
    {
        $d = $this->draft(['cash']);
        $input = ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'discounts' => ['total' => ['type' => 'bonus']], 'items' => array_map(fn ($l) => ['line_uuid' => $l['line_uuid'], 'product_id' => $l['product_id'], 'quantity' => (string) (int) $l['quantity'], 'captured_name' => $l['captured_name'], 'unit_price' => '10.00', 'reference_price' => '10.00', 'price_state' => 'registered'], $d['items'])];
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], $input)->assertOk()->assertJsonPath('data.totals.known_total_cents', 0)->json('data');
        $body = $this->payment($d);
        $body['method'] = 'cash';
        $body['cash_received_cents'] = 0;
        $body['transfer_received_cents'] = 0;
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $body)->assertOk()->assertJsonPath('data.receipt.amount_cents', 0)->assertJsonPath('data.receipt.discount_authorized_by', $this->admin->id);
        DB::table('roles')->insert(['id' => 2, 'name' => 'cashier', 'description' => 'Cajero']);
        $cashier = User::factory()->create(['role_id' => 2, 'phone' => '3120000003']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Services\Cashier\PosDiscountService::class)->authorize($cashier);
    }

    public function test_pos_commercial_stock_shortage_is_nonblocking_and_reconciles_by_two_real_counts(): void
    {
        $p = new Product;
        $p->forceFill(['name' => 'Artículo sin saldo', 'description' => '', 'sku' => 'NO-BOOK', 'unit' => 'pz', 'sale_price' => '10.00', 'product_role_id' => 1, 'requires_document_review' => false, 'tracks_inventory' => true, 'is_sellable' => true])->save();
        $this->product = $p;
        $d = $this->draft(['consignment']);
        $body = $this->payment($d);
        $body['cash_received_cents'] = 0;
        $body['transfer_received_cents'] = 0;
        $body['method'] = 'cash';
        $body['physical_stock_confirmed'] = false;
        $url = '/api/cashier/drafts/'.$d['uuid'].'/confirm';
        $this->postJson($url, $body)->assertOk()->assertJsonCount(1, 'data.stock_reconciliation');
        $this->postJson($url, $body)->assertOk();
        $this->assertDatabaseCount('commercial_stock_reconciliations', 1);
        $this->assertDatabaseCount('inventory_movements', 1);
        $pending = DB::table('commercial_stock_reconciliations')->first();
        $this->getJson('/api/inventory?location_id='.$this->location.'&stock_state=reconciliation')->assertOk()->assertJsonPath('data.0.pending_commercial_stock', 4);
        $base = '/api/commercial/accounts/'.$this->account;
        $this->postJson($base.'/seasons/'.$this->season.'/close')->assertStatus(422);
        $this->postJson($base.'/stock-reconciliation/'.$pending->id.'/count', ['place' => 'source', 'expected_quantity' => '0', 'quantity' => '0', 'notes' => 'Conteo real posterior a entrega'])->assertOk();
        $this->postJson($base.'/stock-reconciliation/'.$pending->id.'/count', ['place' => 'destination', 'expected_quantity' => '0', 'quantity' => '4', 'notes' => 'Conteo real de la mercancía en custodia'])->assertOk();
        $this->assertDatabaseHas('commercial_stock_reconciliations', ['id' => $pending->id, 'status' => 'reconciled']);
        $this->getJson('/api/inventory?location_id='.$this->location.'&stock_state=reconciliation')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $pending->destination_location_id, 'product_id' => $p->id, 'quantity' => 4]);
        $this->postJson($base.'/seasons/'.$this->season.'/close')->assertOk()->assertJsonPath('data.settlement_cents', 4000);
    }

    public static function shippingForReturns(): array
    {
        return ['without shipping' => ['0.00'], 'with separately collected shipping' => ['70.00']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shippingForReturns')]
    public function test_general_allocation_returns_goods_once_and_conserves_credit_on_full_return(string $shipping): void
    {
        $d = $this->draft();
        if ($shipping !== '0.00') {
            $rows = array_map(fn ($l) => ['line_uuid' => $l['line_uuid'], 'product_id' => $l['product_id'], 'quantity' => (string) (int) $l['quantity'], 'captured_name' => $l['captured_name'], 'unit_price' => $l['unit_price'], 'reference_price' => $l['reference_price'], 'price_state' => 'registered'], $d['items']);
            $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'season_id' => $this->season, 'sale_mode' => 'mixed', 'mode_amounts' => ['cash' => '90.00', 'credit' => '30.00', 'consignment' => '40.00'], 'shipping_cost' => $shipping, 'items' => $rows])->assertOk()->json('data');
        }
        $payment = $this->payment($d);
        $payment['cash_received_cents'] += \App\Services\Commercial\Fixed::parse($shipping);
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $payment)->assertOk();
        $delivery = DB::table('commercial_operations')->where('pos_checkout_id', DB::table('pos_checkouts')->value('id'))->where('type', 'delivery')->first();
        $lines = DB::table('commercial_lines')->where('operation_id', $delivery->id)->get();
        $base = '/api/commercial/accounts/'.$this->account;
        $op = $this->postJson($base.'/operations', ['request_id' => (string) Str::uuid(), 'season_id' => $this->season])->assertCreated()->json('data');
        $p = ['type' => 'return', 'date' => '2026-12-06', 'currency' => 'MXN', 'location_id' => $this->location, 'document_reviewed' => false, 'items' => $lines->map(fn ($l) => ['delivery_line_id' => $l->id, 'quantity' => \App\Services\Commercial\Fixed::quantity($l->quantity_milli), 'unit' => 'pz'])->all()];
        $op = $this->putJson($base.'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $p])->assertOk()->json('data');
        $op = $this->postJson($base.'/operations/'.$op['id'].'/submit', ['version' => $op['version']])->assertOk()->json('data');
        $this->postJson($base.'/operations/'.$op['id'].'/confirm', ['version' => $op['version']])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $this->location, 'product_id' => $this->product->id, 'quantity' => 15]);
        $this->assertSame(-2000, (int) DB::table('commercial_ledger')->sum('amount_cents'));
        $this->postJson($base.'/seasons/'.$this->season.'/close')->assertOk()->assertJsonPath('data.credit_cents', 2000);
        $this->assertTrue($this->getJson($base)->json('data.statement.reconciliation.financial_matches'));
    }

    public function test_general_amounts_must_match_net_total_and_product_modalities_are_rejected(): void
    {
        $d = $this->draft();
        $rows = array_map(fn ($l) => ['line_uuid' => $l['line_uuid'], 'product_id' => $l['product_id'], 'quantity' => (string) (int) $l['quantity'], 'captured_name' => $l['captured_name'], 'unit_price' => '10.00', 'reference_price' => '10.00', 'price_state' => 'registered'], $d['items']);
        $input = ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'season_id' => $this->season, 'sale_mode' => 'mixed', 'mode_amounts' => ['cash' => '20.00', 'credit' => '30.00', 'consignment' => '0.00'], 'items' => $rows];
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], $input)->assertOk()->assertJsonPath('data.can_confirm', false)->json('data');
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $this->payment($d))->assertStatus(422);
        $this->assertDatabaseCount('commercial_operations', 0);
        $input['request_id'] = (string) Str::uuid();
        $input['revision'] = $d['revision'];
        $input['items'][0]['commercial_mode'] = 'credit';
        $this->putJson('/api/cashier/drafts/'.$d['uuid'], $input)->assertStatus(422);
    }

    public function test_general_discounts_accumulate_without_any_product_control(): void
    {
        $d = $this->draft(['cash']);
        $rows = array_map(fn ($l) => ['line_uuid' => $l['line_uuid'], 'product_id' => $l['product_id'], 'quantity' => (string) (int) $l['quantity'], 'captured_name' => $l['captured_name'], 'unit_price' => '10.00', 'reference_price' => '10.00', 'price_state' => 'registered'], $d['items']);
        $input = ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'sale_mode' => 'cash', 'discounts' => ['total' => [['type' => 'percent', 'value' => '50.00'], ['type' => 'amount', 'value' => '0.01']]], 'items' => $rows];
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], $input)->assertOk()->assertJsonPath('data.totals.known_total_cents', 999)->json('data');
        $body = $this->payment($d);
        $body['cash_received_cents'] = 999;
        $body['transfer_received_cents'] = 0;
        $body['method'] = 'cash';
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $body)->assertOk()->assertJsonPath('data.receipt.discount_cents', 1001)->assertJsonPath('data.receipt.amount_cents', 999);
    }

    public function test_draft_assigns_current_season_without_manual_selection_and_rolls_responsible_forward(): void
    {
        $uuid = (string) Str::uuid();
        $this->postJson('/api/cashier/drafts', ['uuid' => $uuid])->assertCreated();
        $url = '/api/cashier/drafts/'.$uuid;
        $body = ['request_id' => (string) Str::uuid(), 'revision' => 0, 'date' => '2026-12-06', 'location_id' => $this->location, 'sale_mode' => 'credit', 'items' => []];
        $this->putJson($url, $body)->assertOk()->assertJsonPath('data.season_id', $this->season);
        $this->travelTo(now(config('mobile.event_timezone'))->setDate(2027, 1, 1));
        $body = array_replace($body, ['request_id' => (string) Str::uuid(), 'revision' => 1, 'date' => '2027-01-01', 'season_id' => $this->season]);
        $id = $this->putJson($url, $body)->assertOk()->assertJsonPath('data.commercial_account_id', $this->account)->json('data.season_id');
        $this->assertNotEquals($this->season, $id);
        $body = array_replace($body, ['request_id' => (string) Str::uuid(), 'revision' => 2, 'date' => '2026-12-06']);
        $r = $this->putJson($url, $body)->assertOk()->assertJsonPath('data.can_confirm', false);
        $this->assertContains('La fecha de la venta debe corresponder a la temporada actual.', $r->json('data.blockers'));
        $this->assertDatabaseHas('commercial_seasons', ['id' => $id, 'account_id' => $this->account, 'year' => 2027]);
        $this->assertDatabaseCount('commercial_operations', 0);
    }

    public function test_unpriced_consignment_keeps_nulls_and_deferred_valuation_does_not_repeat_stock_or_payments(): void
    {
        $d = $this->draft(['consignment']);
        $lines = array_map(fn ($l) => ['line_uuid' => $l['line_uuid'], 'product_id' => $l['product_id'], 'captured_name' => $l['captured_name'], 'quantity' => (string) (int) $l['quantity'], 'unit_price' => null, 'price_state' => 'pending'], $d['items']);
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'season_id' => $this->season, 'sale_mode' => 'consignment', 'client_name' => 'Responsable identificado', 'items' => $lines])->assertOk()->assertJsonPath('data.pricing_status', 'pending')->assertJsonPath('data.can_confirm', true)->json('data');
        $payment = array_replace($this->payment($d), ['cash_received_cents' => 0, 'transfer_received_cents' => 0, 'method' => 'cash']);
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $payment)->assertOk()->assertJsonPath('data.receipt.pricing_status', 'pending')->assertJsonPath('data.items.0.unit_price', null)->assertJsonPath('data.items.0.subtotal', null);
        $op = DB::table('commercial_operations')->where('type', 'delivery')->first();
        $line = DB::table('commercial_lines')->where('operation_id', $op->id)->first();
        $this->assertNull($line->unit_price_cents);
        $moves = DB::table('inventory_movements')->count();
        $body = ['request_id' => (string) Str::uuid(), 'revision' => 0, 'reason' => 'Precio negociado con responsable', 'items' => [['id' => $line->id, 'unit_price' => '12.50']]];
        $url = '/api/cashier/consignments/'.$op->id.'/prices';
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.pricing_status', 'valued')->assertJsonPath('data.amount_cents', 5000);
        $this->postJson($url, $body)->assertOk();
        $this->getJson('/api/cashier/checkouts/'.$d['uuid'])->assertOk()->assertJsonPath('data.valuation_summary.status', 'valued')->assertJsonPath('data.valuation_summary.known_amount_cents', 5000)->assertJsonPath('data.receipt.pricing_status', 'pending');
        $this->assertSame($moves, DB::table('inventory_movements')->count());
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'sale_price' => '10.00']);
        $this->assertDatabaseCount('commercial_ledger', 0);
        $this->getJson('/api/commercial/accounts/'.$this->account.'/seasons/'.$this->season)->assertOk()->assertJsonPath('data.delivered_cents', 5000)->assertJsonPath('data.pending_valuation_count', 0);
    }

    public function test_partial_valuation_keeps_season_payments_and_marks_statements_provisional(): void
    {
        $d = $this->draft(['cash', 'consignment']);
        $lines = array_map(fn ($l, $i) => ['line_uuid' => $l['line_uuid'], 'product_id' => $l['product_id'], 'captured_name' => $l['captured_name'], 'quantity' => '2', 'unit_price' => $i === 0 ? '10.00' : null, 'price_state' => $i === 0 ? 'registered' : 'pending', 'reference_price' => '10.00'], $d['items'], array_keys($d['items']));
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'season_id' => $this->season, 'sale_mode' => 'consignment', 'client_name' => 'Responsable identificado', 'items' => $lines])->assertOk()->assertJsonPath('data.pricing_status', 'partial')->json('data');
        $pay = array_replace($this->payment($d), ['cash_received_cents' => 0, 'transfer_received_cents' => 0, 'method' => 'cash']);
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $pay)->assertOk()->assertJsonPath('data.receipt.delivery_value_cents', 2000);
        $this->postJson('/api/cashier/season-payments', ['request_id' => (string) Str::uuid(), 'season_id' => $this->season, 'date' => '2026-12-06', 'amount' => '5.00', 'method' => 'cash'])->assertOk();
        $seasonUrl = '/api/commercial/accounts/'.$this->account.'/seasons/'.$this->season;
        $this->getJson($seasonUrl)->assertJsonPath('data.amounts_are_partial', true)->assertJsonPath('data.paid_cents', 500)->assertJsonPath('data.settlement_cents', 1500);
        $op = DB::table('commercial_operations')->where('type', 'delivery')->first();
        $line = DB::table('commercial_lines')->where('operation_id', $op->id)->whereNull('unit_price_cents')->first();
        $this->getJson('/api/commercial/accounts/'.$this->account)->assertOk()->assertJsonPath('data.statement.amounts_are_partial', true);
        $this->postJson('/api/cashier/consignments/'.$op->id.'/prices', ['request_id' => (string) Str::uuid(), 'revision' => 0, 'reason' => 'Precio acordado posteriormente', 'items' => [['id' => $line->id, 'unit_price' => '12.50']]])->assertOk()->assertJsonPath('data.amount_cents', 4500);
        $this->getJson($seasonUrl)->assertJsonPath('data.amounts_are_partial', false)->assertJsonPath('data.paid_cents', 500)->assertJsonPath('data.settlement_cents', 4000);
        $this->assertDatabaseCount('pos_checkouts', 1);
    }

    public function test_unpriced_cash_or_unidentified_consignment_cannot_confirm(): void
    {
        $d = $this->draft(['consignment']);
        $line = $d['items'][0];
        foreach (['cash', 'credit', 'mixed', 'consignment'] as $mode) {
            $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'season_id' => $this->season, 'sale_mode' => $mode, 'items' => [['line_uuid' => $line['line_uuid'], 'product_id' => $line['product_id'], 'captured_name' => 'Artículo identificado', 'quantity' => '1', 'unit_price' => null, 'price_state' => 'pending']]])->assertOk()->assertJsonPath('data.can_confirm', false)->json('data');
            $pay = array_replace($this->payment($d), ['cash_received_cents' => 0, 'transfer_received_cents' => 0, 'method' => 'cash']);
            $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $pay)->assertUnprocessable();
        }
        $this->assertDatabaseCount('commercial_operations', 0);
        $this->assertDatabaseCount('pos_checkouts', 0);
    }

    private function scopedOperator(): void
    {
        $this->seed(\Database\Seeders\MissingRolesSeeder::class);
        $this->admin->forceFill(['authorization_version' => 2])->save();
        DB::table('authorization_role_assignments')->insert(['user_id' => $this->admin->id, 'role_id' => Role::where('canonical_key', 'root')->value('id'), 'scope_type' => 'global', 'scope_id' => null, 'granted_by' => $this->admin->id, 'reason' => 'Fixture fase 5', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('0', 64)]);
        $register = $this->postJson('/api/cashier/registers', ['name' => 'Caja acotada', 'location_id' => $this->location])->assertOk()->json('data');
        $this->postJson('/api/cashier/shifts', ['uuid' => (string) Str::uuid(), 'register_id' => $register['id'], 'opening_cents' => 5000])->assertOk();
    }

    public function test_scoped_mixed_checkout_reuses_the_same_ledger_and_counts_cash_once_in_its_shift(): void
    {
        $this->scopedOperator();
        $draft = $this->draft();
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $this->payment($draft))->assertOk();
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $this->payment($draft))->assertOk();
        $this->assertDatabaseCount('pos_shift_documents', 1);
        $this->assertSame(1500, (int) DB::table('pos_shift_documents')->sum('cash_cents'));
        $this->assertSame(500, (int) DB::table('pos_shift_documents')->sum('transfer_cents'));
        $this->assertSame(2000, (int) DB::table('commercial_operations')->where('type', 'payment')->whereNotNull('confirmed_at')->sum('amount_cents'));
    }

    public function test_scoped_reported_payment_requires_a_different_reviewer_and_does_not_post_twice(): void
    {
        $this->scopedOperator();
        $payload = ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'season_id' => $this->season, 'date' => '2026-12-06', 'amount' => '15.00', 'method' => 'cash'];
        $reported = $this->postJson('/api/cashier/season-payments', $payload)->assertOk()->assertJsonPath('data.status', 'pending_review')->json('data');
        $this->postJson('/api/cashier/season-payments', $payload)->assertOk()->assertJsonPath('data.id', $reported['id']);
        $this->assertSame(0, (int) DB::table('commercial_operations')->where('type', 'payment')->whereNotNull('confirmed_at')->count());
        $this->postJson('/api/cashier/payments/'.$reported['id'].'/approve', ['reason' => 'No aprobar mi propio abono'])->assertForbidden();
        $reviewer = User::factory()->create(['role_id' => 1, 'phone' => '3125555888']);
        $this->actingAs($reviewer, 'api')->postJson('/api/cashier/payments/'.$reported['id'].'/approve', ['reason' => 'Comprobante de abono revisado'])->assertOk();
        $this->postJson('/api/cashier/payments/'.$reported['id'].'/approve', ['reason' => 'Comprobante de abono revisado'])->assertOk();
        $this->assertDatabaseCount('pos_shift_documents', 1);
        $this->assertSame(1500, (int) DB::table('commercial_operations')->where('type', 'payment')->whereNotNull('confirmed_at')->sum('amount_cents'));
    }

    public function test_consignment_shipping_is_collected_once_and_does_not_become_inventory(): void
    {
        $d = $this->draft(['consignment']);
        $line = $d['items'][0];
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-06', 'location_id' => $this->location, 'season_id' => $this->season, 'sale_mode' => 'consignment', 'shipping_cost' => '70.00', 'items' => [['line_uuid' => $line['line_uuid'], 'product_id' => $line['product_id'], 'quantity' => (string) (int) $line['quantity'], 'captured_name' => 'Artículo', 'price_state' => 'registered', 'unit_price' => '10.00', 'reference_price' => '10.00']]])->assertOk()->assertJsonPath('data.allocations.cash', 7000)->assertJsonPath('data.allocations.consignment', 4000)->assertJsonPath('data.totals.known_total_cents', 11000)->json('data');
        $payment = $this->payment($d);
        $payment['cash_received_cents'] = 7000;
        $payment['transfer_received_cents'] = 0;
        $payment['method'] = 'cash';
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $payment)->assertOk()->assertJsonPath('data.receipt.shipping_cents', 7000)->assertJsonPath('data.receipt.amount_cents', 7000);
        $this->postJson('/api/cashier/drafts/'.$d['uuid'].'/confirm', $payment)->assertOk();
        $this->assertSame(0, (int) DB::table('commercial_ledger')->sum('amount_cents'));
        $this->assertSame(7000, (int) DB::table('commercial_operations')->where('type', 'payment')->sum('amount_cents'));
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'location_id' => $this->location, 'quantity' => 11]);
    }

    public function test_credit_receipt_preserves_the_decimal_weight_of_the_entire_sale(): void
    {
        $draft = $this->draft(['credit'], '3.125');
        $this->assertSame('3.125', $draft['total_weight_kg']);
        $payment = array_replace($this->payment($draft), ['cash_received_cents' => 0, 'transfer_received_cents' => 0, 'method' => 'cash']);
        $url = '/api/cashier/drafts/'.$draft['uuid'].'/confirm';
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.total_weight_kg', '3.125');
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.total_weight_kg', '3.125');
        $this->assertDatabaseCount('pos_checkouts', 1);
    }

    public function test_draft_confirmation_forwards_external_card_and_cash_without_losing_either_component(): void
    {
        $draft = $this->draft(['cash']);
        $payment = $this->payment($draft);
        $payment = array_replace($payment, ['method' => 'multiple', 'cash_received_cents' => 1500, 'transfer_received_cents' => 0, 'card_received_cents' => 1000, 'card_reference' => 'DRAFT-SYNTHETIC-APPROVED', 'card_payment_confirmed' => true]);
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $payment)->assertOk()
            ->assertJsonPath('data.receipt.card_cents', 1000)
            ->assertJsonPath('data.receipt.payment_breakdown.cash_cents', 1000)
            ->assertJsonPath('data.receipt.change_cents', 500);
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $payment)->assertOk();
        $this->assertDatabaseCount('cashier_receipts', 1);
    }
}
