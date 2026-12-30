<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosAccountsTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected int $location;

    protected array $products = [];

    protected string $device;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pos.accounts.enabled' => true]);
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $this->seller = User::factory()->create(['role_id' => $adminRole->id, 'phone' => '3125550900']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->seller, 'api');
        $this->device = (string) Str::uuid();
        $this->withHeader('X-POS-Device', $this->device);
        $this->location = Data::insert('inventory_locations', ['name' => 'Cuentas sintéticas', 'code' => 'MULTI', 'type' => 'warehouse']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        foreach (['100.00', '200.00', '50.00', '500.00'] as $i => $price) {
            $p = new Product;
            $p->forceFill(['name' => 'Artículo '.($i + 1), 'sku' => 'MULTI-'.$i, 'description' => '', 'unit' => 'pza', 'product_role_id' => 1, 'sale_price' => $price, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false])->save();
            $this->products[] = $p;
            app(\App\Services\Inventory\InventoryMovementService::class)->record($p->id, 1000, null, $this->location, 'adjustment_in', $this->seller->id, 'Fixture de cuentas');
        }
    }

    protected function account(array $extra = []): array
    {
        return $this->postJson('/api/cashier/accounts', $extra + ['request_id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertOk()->json('data');
    }

    protected function payload(array $a, int $product = 0, string $quantity = '2'): array
    {
        $p = $this->products[$product];

        return ['request_id' => (string) Str::uuid(), 'revision' => $a['revision'], 'date' => now()->toDateString(), 'location_id' => $this->location, 'client_type_id' => $a['client_type_id'], 'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $p->id, 'price_tier' => 'unit', 'captured_name' => $p->name, 'quantity' => $quantity, 'unit_price' => $p->sale_price, 'reference_price' => $p->sale_price, 'price_state' => 'registered']]];
    }

    protected function saveAccount(array $a, array $body): array
    {
        return $this->putJson('/api/cashier/accounts/'.$a['uuid'], $body)->assertOk()->json('data');
    }

    public function test_four_independent_accounts_and_a_single_checkout(): void
    {
        $accounts = [];
        foreach (['2', '3', '5', '1'] as $i => $quantity) {
            $a = $this->account();
            $accounts[] = $this->saveAccount($a, $this->payload($a, $i, $quantity));
        }
        $this->assertSame([20000, 60000, 25000, 50000], array_column(array_column($accounts, 'totals'), 'known_total_cents'));
        $this->assertSame(4, DB::table('pos_drafts')->where('is_account', true)->count());
        $this->assertSame(0, DB::table('sales')->count());
        $a = $accounts[1];
        $body = ['revision' => $a['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 60000, 'expected_total_cents' => 60000, 'physical_stock_confirmed' => true];
        $r = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', $body)->assertOk()->json('data');
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', $body)->assertOk();
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(3, DB::table('pos_drafts')->where('is_account', true)->where('status', 'open')->count());
        foreach ([0, 2, 3] as $i) {
            $this->getJson('/api/cashier/accounts/'.$accounts[$i]['uuid'])->assertOk()->assertJsonPath('data.totals.known_total_cents', $accounts[$i]['totals']['known_total_cents']);
        }
    }

    public function test_creation_is_idempotent_and_alias_does_not_create_a_customer(): void
    {
        $v = ['request_id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'alias' => 'Camisa roja'];
        $a = $this->account($v);
        $b = $this->account($v);
        $this->assertSame($a['uuid'], $b['uuid']);
        $this->assertSame('Camisa roja', $a['account']['alias']);
        $this->assertSame(0, DB::table('clients')->count());
        $this->assertSame(1, DB::table('pos_drafts')->count());
    }

    public function test_another_device_can_read_own_account_but_stale_updates_are_rejected(): void
    {
        $a = $this->account();
        $body = $this->payload($a);
        $saved = $this->saveAccount($a, $body);
        $this->withHeader('X-POS-Device', (string) Str::uuid());
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertOk();
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['quantity'] = '9';
        $this->putJson('/api/cashier/accounts/'.$a['uuid'], $body)->assertConflict();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertJsonPath('data.items.0.quantity', '2.000');
    }

    public function test_legacy_carts_are_adopted_once_without_changing_their_lines(): void
    {
        $d = $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertCreated()->json('data');
        $d = $this->putJson('/api/cashier/drafts/'.$d['uuid'], $this->payload($d))->assertOk()->json('data');
        $id = DB::table('pos_draft_items')->value('id');
        $this->getJson('/api/cashier/accounts/bootstrap')->assertOk()->assertJsonPath('data.enabled', true);
        $this->getJson('/api/cashier/accounts/bootstrap')->assertOk();
        $this->assertSame($id, DB::table('pos_draft_items')->value('id'));
        $this->assertSame(1, DB::table('pos_drafts')->where('is_account', true)->count());
    }

    public function test_other_user_and_closed_account_cannot_be_modified(): void
    {
        $a = $this->account();
        $b = $this->payload($a);
        $this->actingAs(User::factory()->create(['phone' => '3125550901']), 'api');
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertNotFound();
        $this->actingAs($this->seller, 'api');
        $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/cancel', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk();
        $this->putJson('/api/cashier/accounts/'.$a['uuid'], $b)->assertConflict();
    }

    public function test_ready_account_is_frozen_for_edits_but_can_be_checked_out(): void
    {
        $a = $this->account();
        $a = $this->saveAccount($a, $this->payload($a));
        $a = $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/ready', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->assertJsonPath('data.account.state', 'READY_FOR_CHECKOUT')->json('data');
        $this->putJson('/api/cashier/accounts/'.$a['uuid'], $this->payload($a))->assertUnprocessable();
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', ['revision' => $a['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true])->assertOk();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertOk()->assertJsonPath('data.account.state', 'COMPLETED');
    }

    public function test_ready_checkout_captures_free_customer_details_once_without_unlocking_the_cart(): void
    {
        $a = $this->account();
        $a = $this->saveAccount($a, $this->payload($a));
        $a = $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/ready', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->json('data');
        $url = '/api/cashier/drafts/'.$a['uuid'].'/confirm';
        $payment = ['revision' => $a['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 25000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true,
            'customer_details' => ['name' => 'Cliente al cobrar', 'phone' => '3125551234', 'address' => 'Domicilio de prueba', 'email' => 'cliente@example.test', 'permit' => 'PG-TEST']];
        $this->postJson($url, array_replace($payment, ['customer_details' => ['name' => 'Cliente', 'phone' => '3125551234', 'client_type_id' => 99]]))->assertUnprocessable();
        $this->postJson($url, array_replace($payment, ['customer_details' => ['name' => 'Cliente', 'email' => 'correo incorrecto']]))->assertUnprocessable();
        $receipt = $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.customer.name', 'Cliente al cobrar')->assertJsonPath('data.receipt.customer.phone', '3125551234')->assertJsonPath('data.receipt.change_cents', 5000)->json('data.receipt');
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.folio', $receipt['folio']);
        $this->postJson($url, array_replace($payment, ['customer_details' => ['name' => 'Otro nombre']]))->assertConflict();
        $this->assertDatabaseHas('sales', ['client_name' => 'Cliente al cobrar', 'client_phone' => '3125551234']);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseCount('clients', 0);
    }

    public function test_checkout_contact_details_cannot_replace_a_registered_customer_or_edit_an_open_cart(): void
    {
        $a = $this->account();
        $a = $this->saveAccount($a, $this->payload($a));
        $url = '/api/cashier/drafts/'.$a['uuid'].'/confirm';
        $payment = ['revision' => $a['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true,
            'customer_details' => ['name' => 'Nombre no autorizado', 'phone' => '9999999999']];
        $this->postJson($url, $payment)->assertUnprocessable();
        $a = $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/ready', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk()->json('data');
        $client = Data::insert('clients', ['name' => 'Cliente registrado', 'phone' => '3125556789', 'email' => 'registered@example.test']);
        DB::table('pos_drafts')->where('uuid', $a['uuid'])->update(['customer_id' => $client, 'client_name' => 'Cliente registrado']);
        $this->postJson($url, array_replace($payment, ['revision' => $a['revision']]))->assertUnprocessable();
        $this->assertDatabaseHas('clients', ['id' => $client, 'name' => 'Cliente registrado', 'phone' => '3125556789']);
        $this->assertDatabaseHas('pos_drafts', ['uuid' => $a['uuid'], 'client_name' => 'Cliente registrado', 'status' => 'open']);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
    }

    public function test_move_preview_is_read_only_and_commit_is_atomic_and_idempotent(): void
    {
        $a = $this->account();
        $a = $this->saveAccount($a, $this->payload($a, 0, '5'));
        $b = $this->account();
        $v = ['request_id' => (string) Str::uuid(), 'operation' => 'move', 'sources' => [['uuid' => $a['uuid'], 'revision' => $a['revision'], 'lines' => [$a['items'][0]['line_uuid'] => 2]]], 'target_uuid' => $b['uuid'], 'target_revision' => $b['revision'], 'new_target' => false, 'price_policy' => 'catalog', 'promotion_policy' => 'target', 'reason' => 'Separar compra', 'preview' => true];
        $preview = $this->postJson('/api/cashier/accounts/reorganize', $v)->assertOk()->json('data');
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertJsonPath('data.totals.known_total_cents', 50000);
        $this->assertSame(0, DB::table('pos_account_links')->count());
        $v['preview'] = false;
        $v['preview_hash'] = $preview['preview_hash'];
        $this->postJson('/api/cashier/accounts/reorganize', $v)->assertOk();
        $this->postJson('/api/cashier/accounts/reorganize', $v)->assertOk();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertJsonPath('data.totals.known_total_cents', 30000);
        $this->getJson('/api/cashier/accounts/'.$b['uuid'])->assertJsonPath('data.totals.known_total_cents', 20000);
        $this->assertSame(1, DB::table('pos_account_links')->count());
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_split_prorates_fixed_discounts_without_duplicating_them(): void
    {
        $a = $this->account();
        $body = $this->payload($a, 0, '3');
        $body['discounts'] = ['total' => [['type' => 'amount', 'value' => '10.00']]];
        $a = $this->saveAccount($a, $body);
        $v = ['request_id' => (string) Str::uuid(), 'operation' => 'split', 'sources' => [['uuid' => $a['uuid'], 'revision' => $a['revision'], 'lines' => [$a['items'][0]['line_uuid'] => 1]]], 'target_uuid' => (string) Str::uuid(), 'new_target' => true, 'price_policy' => 'catalog', 'promotion_policy' => 'target', 'reason' => 'Dividir descuento', 'preview' => true];
        $p = $this->postJson('/api/cashier/accounts/reorganize', $v)->assertOk()->json('data');
        $this->assertSame(29000, array_sum(array_column($p['after'], 'total_cents')));
        $this->assertSame(1000, array_sum(array_column($p['after'], 'discount_cents')));
        $this->assertSame(1, DB::table('pos_drafts')->count());
        $v['preview'] = false;
        $v['preview_hash'] = $p['preview_hash'];
        $this->postJson('/api/cashier/accounts/reorganize', $v)->assertOk();
        $this->assertSame(2, DB::table('pos_drafts')->count());
    }

    public function test_merge_keeps_source_history_and_rejects_stale_preview(): void
    {
        $a = $this->account();
        $a = $this->saveAccount($a, $this->payload($a));
        $b = $this->account();
        $b = $this->saveAccount($b, $this->payload($b, 1));
        $v = ['request_id' => (string) Str::uuid(), 'operation' => 'merge', 'sources' => [['uuid' => $a['uuid'], 'revision' => $a['revision']]], 'target_uuid' => $b['uuid'], 'target_revision' => $b['revision'], 'new_target' => false, 'price_policy' => 'catalog', 'promotion_policy' => 'target', 'reason' => 'Unir compras', 'preview' => true];
        $p = $this->postJson('/api/cashier/accounts/reorganize', $v)->assertOk()->json('data');
        $v['preview'] = false;
        $v['preview_hash'] = str_repeat('0', 64);
        $this->postJson('/api/cashier/accounts/reorganize', $v)->assertConflict();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertJsonPath('data.account.state', 'OPEN');
        $v['preview_hash'] = $p['preview_hash'];
        $this->postJson('/api/cashier/accounts/reorganize', $v)->assertOk();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertJsonPath('data.account.state', 'MERGED')->assertJsonCount(1, 'data.items');
        $this->getJson('/api/cashier/accounts/'.$b['uuid'])->assertJsonPath('data.totals.known_total_cents', 60000);
    }

    public function test_pending_account_public_link_is_a_private_authorized_immutable_snapshot(): void
    {
        $a = $this->account();
        $body = $this->payload($a);
        $body['shipping_cost'] = '70.00';
        $a = $this->saveAccount($a, $body);
        $url = $this->postJson('/api/cashier/receipt-share', ['type' => 'account', 'id' => $a['uuid']])->assertOk()->assertJsonPath('data.pending', true)->json('data.url');
        $stored = DB::table('pos_receipt_shares')->first();
        $this->assertStringNotContainsString('Artículo', $stored->snapshot);
        $page = $this->get($url)->assertOk()->assertSee('PENDIENTE DE PAGO')->assertSee('270.00')->assertSee('Envío incluido')->assertDontSee('Cobrado:')->assertDontSee('3125550900');
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $next = $this->payload($a, 0, '1');
        $next['shipping_cost'] = '0.00';
        $this->saveAccount($a, $next);
        $this->get($url)->assertOk()->assertSee('270.00')->assertSee('La cuenta cambió');
        $other = $this->actingAs(User::factory()->create(['phone' => '3125550720']), 'api');
        $this->postJson('/api/cashier/receipt-share', ['type' => 'account', 'id' => $a['uuid']])->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk();
        $this->get($url.'tampered')->assertForbidden();
        $this->travel(31)->days();
        $this->get($url)->assertForbidden();
    }

    public function test_sale_uses_current_mexico_day_and_retry_after_midnight_keeps_its_original_date(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-22 01:00:00', 'UTC'));
        $a = $this->account();
        $body = $this->payload($a);
        $body['date'] = '2025-01-01';
        $a = $this->saveAccount($a, $body);
        $payment = ['revision' => $a['revision'], 'date' => '2025-01-01', 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true];
        $result = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', $payment)->assertOk()->json('data');
        $this->assertSame('2026-12-21', substr($result['sale']['date'], 0, 10));
        $this->travel(1)->days();
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', $payment)->assertOk()->assertJsonPath('data.sale.id', $result['sale']['id']);
        $this->assertDatabaseCount('sales', 1);
        $this->assertSame('2026-12-21', substr(DB::table('sales')->value('date'), 0, 10));
    }

    public function test_receipt_can_be_shared_publicly_but_not_with_tampered_or_expired_link(): void
    {
        $a = $this->account();
        $a = $this->saveAccount($a, $this->payload($a));
        $sale = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', ['revision' => $a['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true])->assertOk()->json('data');
        $url = $this->postJson('/api/cashier/receipt-share', ['type' => 'sale', 'id' => (string) $sale['sale']['id']])->assertOk()->json('data.url');
        $visitor = User::factory()->create(['phone' => '3125550888']);
        $this->actingAs($visitor, 'web')->withSession(['access_context.'.$visitor->id => 'personal'])->get($url)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk()->assertSee('Nota de venta')->assertDontSee('stock_reconciliation')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $this->get($url.'changed')->assertForbidden();
        $this->travel(31)->days();
        $this->get($url)->assertForbidden();
    }

    public function test_tokens_are_reusable_and_cannot_be_assigned_twice(): void
    {
        config(['pos.accounts.tokens_enabled' => true]);
        $tokens = $this->postJson('/api/cashier/accounts/tokens', ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'from' => 1, 'to' => 2])->assertOk()->json('data.data');
        $token = $tokens[0];
        $a = $this->account();
        $b = $this->account();
        $assign = ['request_id' => (string) Str::uuid(), 'action' => 'assign', 'uuid' => $a['uuid'], 'revision' => $a['revision']];
        $a = $this->postJson('/api/cashier/accounts/tokens/'.$token['id'], $assign)->assertOk()->assertJsonPath('data.account.token.number', 1)->json('data');
        $this->postJson('/api/cashier/accounts/tokens/'.$token['id'], $assign)->assertOk();
        $this->postJson('/api/cashier/accounts/tokens/'.$token['id'], ['request_id' => (string) Str::uuid(), 'action' => 'assign', 'uuid' => $b['uuid'], 'revision' => $b['revision']])->assertUnprocessable();
        $this->postJson('/api/cashier/accounts/tokens/scan', ['code' => 'PSR-POS-TOKEN:'.$token['code']])->assertOk()->assertJsonPath('data.uuid', $a['uuid']);
        $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/cancel', ['request_id' => (string) Str::uuid(), 'revision' => $a['revision']])->assertOk();
        $this->postJson('/api/cashier/accounts/tokens/scan', ['code' => 'PSR-POS-TOKEN:'.$token['code']])->assertOk()->assertJsonPath('data.state', 'available');
        $this->postJson('/api/cashier/accounts/tokens/'.$token['id'], ['request_id' => (string) Str::uuid(), 'action' => 'assign', 'uuid' => $b['uuid'], 'revision' => $b['revision']])->assertOk();
        $this->assertSame(2, DB::table('pos_account_token_assignments')->where('token_id', $token['id'])->count());
        $this->assertSame(1, DB::table('pos_account_token_assignments')->where('token_id', $token['id'])->whereNull('released_at')->count());
        $this->get('/api/cashier/accounts/tokens/pdf?location_id='.$this->location.'&from=1&to=2')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_token_disablement_and_cross_account_visibility_are_enforced(): void
    {
        config(['pos.accounts.tokens_enabled' => true]);
        $token = $this->postJson('/api/cashier/accounts/tokens', ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'from' => 10, 'to' => 10])->assertOk()->json('data.data.0');
        $this->postJson('/api/cashier/accounts/tokens/'.$token['id'], ['request_id' => (string) Str::uuid(), 'action' => 'disable'])->assertOk();
        $this->postJson('/api/cashier/accounts/tokens/scan', ['code' => 'PSR-POS-TOKEN:'.$token['code']])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['phone' => '3125550992']), 'api');
        $this->postJson('/api/cashier/accounts/tokens/scan', ['code' => 'PSR-POS-TOKEN:'.$token['code']])->assertNotFound();
        $this->getJson('/api/cashier/accounts/tokens?location_id='.$this->location)->assertForbidden();
    }

    public function test_soft_commitments_never_change_physical_stock(): void
    {
        $a = $this->account();
        $a = $this->saveAccount($a, $this->payload($a, 0, '3'));
        $b = $this->account();
        $b = $this->saveAccount($b, $this->payload($b, 0, '4'));
        $count = DB::table('inventory_movements')->count();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'].'/inventory')->assertOk()->assertJsonPath('data.commitments.0.committed_milli', '7000');
        $this->assertSame($count, DB::table('inventory_movements')->count());
    }

    public function test_feature_flag_blocks_new_accounts_but_existing_ones_remain_recoverable(): void
    {
        $a = $this->account();
        config(['pos.accounts.enabled' => false]);
        $this->getJson('/api/cashier/accounts/bootstrap')->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.can_create', false);
        $this->postJson('/api/cashier/accounts', ['request_id' => (string) Str::uuid(), 'uuid' => $a['uuid'], 'location_id' => $this->location])->assertOk()->assertJsonPath('data.uuid', $a['uuid']);
        $this->postJson('/api/cashier/accounts', ['request_id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertConflict();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertOk();
    }

    public function test_managed_consignment_delivery_closes_only_its_account_and_releases_token(): void
    {
        config(['pos.accounts.tokens_enabled' => true]);
        $type = Data::insert('client_types', ['name' => 'Público general', 'description' => 'Tarifa sintética']);
        $client = Data::insert('clients', ['name' => 'Cliente consignación', 'phone' => '3125550994', 'client_type_id' => $type, 'active' => true]);
        $season = $this->postJson('/api/cashier/consignment-accounts', ['request_id' => (string) Str::uuid(), 'client_id' => $client, 'location_id' => $this->location, 'kind' => 'person', 'year' => (int) date('Y'), 'name' => 'Temporada sintética'])->assertOk()->json('data.summary.id');
        $cash = $this->account();
        $cash = $this->saveAccount($cash, $this->payload($cash, 1));
        $a = $this->account();
        $body = $this->payload($a);
        $body['customer_id'] = $client;
        $a = $this->saveAccount($a, $body);
        $token = $this->postJson('/api/cashier/accounts/tokens', ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'from' => 1, 'to' => 1])->assertOk()->json('data.data.0');
        $a = $this->postJson('/api/cashier/accounts/tokens/'.$token['id'], ['request_id' => (string) Str::uuid(), 'action' => 'assign', 'uuid' => $a['uuid'], 'revision' => $a['revision']])->assertOk()->json('data');
        $intent = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/consignment-intent', ['request_id' => (string) Str::uuid(), 'season_id' => $season, 'revision' => $a['revision']])->assertOk()->json('data');
        $request = ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'draft_uuid' => $a['uuid'], 'revision' => $intent['revision']];
        $this->postJson('/api/cashier/consignment-accounts/'.$season.'/delivery', $request)->assertOk();
        $this->postJson('/api/cashier/consignment-accounts/'.$season.'/delivery', $request)->assertOk();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertOk()->assertJsonPath('data.account.state', 'COMPLETED')->assertJsonPath('data.account.token', null);
        $this->getJson('/api/cashier/accounts/'.$cash['uuid'])->assertOk()->assertJsonPath('data.account.state', 'OPEN')->assertJsonPath('data.totals.known_total_cents', 40000);
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(1, DB::table('pos_account_token_assignments')->whereNotNull('released_at')->count());
    }

    public function test_customer_type_prices_and_manual_price_stay_in_their_account(): void
    {
        $public = Data::insert('client_types', ['name' => 'Público general', 'description' => 'Tarifa sintética']);
        $wholesale = Data::insert('client_types', ['name' => 'Mayoreo', 'description' => 'Tarifa sintética']);
        foreach ([[$public, '100.00'], [$wholesale, '75.00']] as [$type,$price]) {
            app(\App\Services\Cashier\PosPriceService::class)->saveMissing($this->products[0], $type, ['price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => $price]);
        }
        $a = $this->account();
        $pa = $this->payload($a, 0, '1');
        $pa['client_type_id'] = $public;
        $a = $this->saveAccount($a, $pa);
        $b = $this->account();
        $pb = $this->payload($b, 0, '2');
        $pb['client_type_id'] = $wholesale;
        $pb['items'][0]['unit_price'] = '60.00';
        $pb['items'][0]['reference_price'] = '75.00';
        $pb['items'][0]['price_state'] = 'manual';
        $pb['items'][0]['notes'] = 'Precio autorizado para este cliente';
        $b = $this->saveAccount($b, $pb);
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertOk()->assertJsonPath('data.client_type_id', $public)->assertJsonPath('data.totals.known_total_cents', 10000)->assertJsonPath('data.items.0.unit_price', '100.00');
        $this->getJson('/api/cashier/accounts/'.$b['uuid'])->assertOk()->assertJsonPath('data.client_type_id', $wholesale)->assertJsonPath('data.totals.known_total_cents', 12000)->assertJsonPath('data.items.0.unit_price', '60.00')->assertJsonPath('data.items.0.price_state', 'manual');
    }

    public function test_account_with_products_closes_without_reason_without_creating_a_sale(): void
    {
        $a = $this->account();
        $body = $this->payload($a);
        $saved = $this->putJson('/api/cashier/accounts/'.$a['uuid'], $body)->assertOk()->json('data');
        $before = DB::table('inventory_movements')->count();
        $close = ['request_id' => (string) Str::uuid(), 'revision' => $saved['revision']];
        $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/cancel', $close)->assertOk()->assertJsonPath('data.account.state', 'CANCELLED');
        $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/cancel', $close)->assertOk();
        $this->assertDatabaseCount('sales', 0);
        $this->assertSame($before, DB::table('inventory_movements')->count());
    }

    public function test_ordinary_account_saves_and_prints_when_hybrid_schema_is_not_installed(): void
    {
        \Illuminate\Support\Facades\Schema::table('pos_drafts', fn (\Illuminate\Database\Schema\Blueprint $table) => $table->dropConstrainedForeignId('consignment_season_id'));
        $a = $this->account();
        $this->saveAccount($a, $this->payload($a));
        $pdf = $this->get('/api/cashier/accounts/'.$a['uuid'].'/receipt.pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $text = (new \Smalot\PdfParser\Parser)->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('PENDIENTE DE PAGO', $text);
        $this->assertStringContainsString('200.00', $text);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_shipping_is_persisted_per_account_and_in_pending_pdf_without_recording_a_payment(): void
    {
        $a = $this->account();
        $body = $this->payload($a);
        $body['shipping_cost'] = '70.00';
        $saved = $this->putJson('/api/cashier/accounts/'.$a['uuid'], $body)->assertOk()->assertJsonPath('data.shipping_cost', '70.00')->assertJsonPath('data.totals.known_total_cents', 27000)->json('data');
        $pdf = $this->get('/api/cashier/accounts/'.$a['uuid'].'/receipt.pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $text = (new \Smalot\PdfParser\Parser)->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('PENDIENTE DE PAGO', $text);
        $this->assertStringContainsString('270.00', $text);
        $this->assertStringContainsString('70.00', $text);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->assertDatabaseCount('sales', 0);
        $this->postJson('/api/cashier/accounts/'.$a['uuid'].'/ready', ['request_id' => (string) Str::uuid(), 'revision' => $saved['revision']])->assertOk();
        $this->get('/api/cashier/accounts/'.$a['uuid'].'/receipt.pdf')->assertOk();
        $b = $this->account();
        $this->assertSame('0.00', $b['shipping_cost']);
        $this->actingAs(User::factory()->create(['phone' => '3125550812']), 'api');
        $this->getJson('/api/cashier/accounts/'.$a['uuid'].'/receipt.pdf')->assertNotFound();
    }

    public function test_shipping_is_included_in_confirmed_sale_and_payment_validation(): void
    {
        $a = $this->account();
        $body = $this->payload($a);
        $body['shipping_cost'] = '70.00';
        $saved = $this->putJson('/api/cashier/accounts/'.$a['uuid'], $body)->assertOk()->json('data');
        $payment = ['revision' => $saved['revision'], 'date' => now()->toDateString(), 'expected_total_cents' => 27000, 'cash_received_cents' => 27000, 'physical_stock_confirmed' => true];
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', $payment)->assertOk()->assertJsonPath('data.receipt.amount_cents', 27000)->assertJsonPath('data.receipt.shipping_cents', 7000);
        $this->assertSame('270.00', number_format((float) DB::table('sales')->value('total'), 2, '.', ''));
        $this->assertSame('70.00', number_format((float) DB::table('sales')->value('shipping_cost'), 2, '.', ''));
    }

    public function test_product_photo_uses_authenticated_non_expiring_route_and_missing_files_stay_private(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $id = (string) Str::uuid();
        $path = 'admin-media/'.$id.'.png';
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6cAAAAABJRU5ErkJggg=='));
        DB::table('admin_media')->insert(['id' => $id, 'path' => $path, 'kind' => 'image', 'mime_type' => 'image/png', 'size' => 68, 'created_by' => $this->seller->id, 'created_at' => now(), 'updated_at' => now()]);
        $p = $this->products[0];
        $p->forceFill(['image_url' => url('/admin/media/'.$id).'?expires=1&signature=expired'])->save();
        $context = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->json('data.products.data');
        $card = collect($context)->firstWhere('id', $p->id);
        $this->assertSame(url('/cashier/products/'.$p->id.'/image'), $card['image_url']);
        $this->actingAs($this->seller, 'web');
        $this->get('/cashier/products/'.$p->id.'/image')->assertOk()->assertHeader('content-type', 'image/png');
        \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
        $this->get('/cashier/products/'.$p->id.'/image')->assertNotFound();
        auth('web')->logout();
        $this->get('/cashier/products/'.$p->id.'/image')->assertRedirect('/login');
    }

    public function test_catalog_editor_and_pos_share_the_same_product_photo_source(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $root = $this->products[0];
        $inactive = $root->replicate();
        $inactive->forceFill(['sku' => 'PHOTO-INACTIVE', 'catalog_parent_id' => $root->id, 'active' => false, 'image_url' => 'https://example.test/inactive.png'])->save();
        $media = app(\App\Services\Admin\AdminMediaService::class)->upload(\Illuminate\Http\UploadedFile::fake()->image('reference.png', 10, 10), 'image', $this->seller->id);
        $child = $root->replicate();
        $child->forceFill(['sku' => 'PHOTO-CHILD', 'catalog_parent_id' => $root->id, 'image_url' => $media['url']])->save();
        $later = $root->replicate();
        $later->forceFill(['sku' => 'PHOTO-LATER', 'catalog_parent_id' => $root->id, 'image_url' => 'https://example.test/later.png'])->save();

        $catalog = $this->getJson('/api/products/admin-table')->assertOk()->json('data');
        $card = collect($catalog)->firstWhere('id', $root->id);
        $this->assertSame('/admin/media/'.$media['id'], parse_url($card['image_url'], PHP_URL_PATH));
        $editor = app(\App\Services\Products\ProductAuthoringService::class)->project($this->seller, $root->id);
        $this->assertSame('/admin/media/'.$media['id'], parse_url($editor['preview_url'], PHP_URL_PATH));
        $this->assertNull($editor['sections']['general']['image_url']);
        $pos = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->json('data.products.data');
        $this->assertSame(url('/cashier/products/'.$root->id.'/image'), collect($pos)->firstWhere('id', $root->id)['image_url']);
        $this->actingAs($this->seller, 'web');
        $download = $this->get('/cashier/products/'.$root->id.'/image')->assertOk();
        $this->assertSame(\Illuminate\Support\Facades\Storage::disk('local')->path(DB::table('admin_media')->where('id', $media['id'])->value('path')), $download->baseResponse->getFile()->getPathname());

        $root->forceFill(['image_url' => 'https://example.test/principal.png'])->save();
        $this->actingAs($this->seller, 'api');
        $catalog = $this->getJson('/api/products/admin-table')->assertOk()->json('data');
        $pos = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->json('data.products.data');
        $this->assertSame($root->image_url, collect($catalog)->firstWhere('id', $root->id)['image_url']);
        $this->assertSame($root->image_url, collect($pos)->firstWhere('id', $root->id)['image_url']);
        $this->assertSame($root->image_url, app(\App\Services\Products\ProductAuthoringService::class)->project($this->seller, $root->id)['preview_url']);
    }

    public function test_pos_photo_is_compressed_cached_and_keeps_the_private_original(): void
    {
        [$url, $path, $bytes] = $this->largeProductPhoto();
        $this->actingAs($this->seller, 'web');
        $response = $this->get($url)->assertOk()->assertHeader('content-type', 'image/webp')->assertHeader('cache-control', 'no-store, private');
        $optimized = file_get_contents($response->baseResponse->getFile()->getPathname());
        $dimensions = getimagesizefromstring($optimized);
        $this->assertSame([640, 320], array_slice($dimensions, 0, 2));
        $this->assertLessThan(strlen($bytes), strlen($optimized));
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $this->assertSame($bytes, $disk->get($path));
        $this->assertCount(1, $disk->allFiles('admin-media/thumbnails'));
        $again = $this->get($url)->assertOk();
        $this->assertSame($optimized, file_get_contents($again->baseResponse->getFile()->getPathname()));
        $this->assertCount(1, $disk->allFiles('admin-media/thumbnails'));
        $disk->delete($path);
        $this->get($url)->assertNotFound(); // An old derivative cannot bypass a removed original.
    }

    public function test_compressed_photo_respects_portrait_exif_orientation(): void
    {
        [$url] = $this->largeProductPhoto(6);
        $this->actingAs($this->seller, 'web');
        $response = $this->get($url)->assertOk()->assertHeader('content-type', 'image/webp');
        $dimensions = getimagesize($response->baseResponse->getFile()->getPathname());
        $this->assertSame([240, 480], array_slice($dimensions, 0, 2));
    }

    private function largeProductPhoto(int $orientation = 1): array
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $image = imagecreatetruecolor(1600, 800);
        for ($x = 0; $x < 1600; $x += 8) {
            for ($y = 0; $y < 800; $y += 8) {
                imagefilledrectangle($image, $x, $y, $x + 7, $y + 7, imagecolorallocate($image, ($x * 13 + $y) % 256, ($x + $y * 7) % 256, ($x * 3 + $y * 11) % 256));
            }
        }
        ob_start();
        imagejpeg($image, null, 95);
        $bytes = ob_get_clean();
        if ($orientation !== 1) {
            $exif = "Exif\0\0II".pack('vVv', 42, 8, 1).pack('vvVv', 0x0112, 3, 1, $orientation)."\0\0".pack('V', 0);
            $bytes = substr($bytes, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($bytes, 2);
        }
        $id = (string) Str::uuid();
        $path = 'admin-media/'.$id.'.jpg';
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, $bytes);
        DB::table('admin_media')->insert(['id' => $id, 'path' => $path, 'kind' => 'image', 'mime_type' => 'image/jpeg', 'size' => strlen($bytes), 'created_by' => $this->seller->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->products[0]->forceFill(['image_url' => url('/admin/media/'.$id).'?expires=1&signature=expired'])->save();

        return ['/cashier/products/'.$this->products[0]->id.'/image', $path, $bytes];
    }

    public function test_verified_online_payment_finishes_without_collecting_cash_twice(): void
    {
        $a = $this->account();
        $body = $this->payload($a);
        $body['shipping_cost'] = '70.00';
        $d = $this->putJson('/api/cashier/accounts/'.$a['uuid'], $body)->assertOk()->json('data');
        $draftId = DB::table('pos_drafts')->where('uuid', $a['uuid'])->value('id');
        $request = Data::insert('public_catalog_requests', ['uuid' => (string) Str::uuid(), 'reference' => 'SOL-ONLINE-TEST', 'payload_hash' => str_repeat('a', 64), 'customer' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['name' => 'Cliente', 'phone' => '3125551234'])), 'items' => [], 'draft_id' => $draftId, 'status' => 'ready']);
        $paymentId = DB::table('public_request_payments')->insertGetId(['request_id' => $request, 'uuid' => (string) Str::uuid(), 'provider_id' => 'ORD_PAID', 'status' => 'created', 'amount_cents' => 27000, 'currency' => 'MXN', 'snapshot_hash' => str_repeat('b', 64), 'provider_request' => \Illuminate\Support\Facades\Crypt::encryptString('{}'), 'created_at' => now(), 'updated_at' => now()]);
        $payment = ['revision' => $d['revision'], 'date' => now()->toDateString(), 'expected_total_cents' => 27000, 'cash_received_cents' => 0, 'physical_stock_confirmed' => true];
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', $payment)->assertUnprocessable();
        DB::table('public_request_payments')->where('id', $paymentId)->update(['status' => 'approved', 'verified_at' => now()]);
        $edit = $body;
        $edit['request_id'] = (string) Str::uuid();
        $edit['revision'] = $d['revision'];
        $edit['items'][0]['quantity'] = '3';
        $this->putJson('/api/cashier/accounts/'.$a['uuid'], $edit)->assertUnprocessable();
        $result = $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', $payment)->assertOk()->assertJsonPath('data.receipt.method', 'mercadopago')->assertJsonPath('data.receipt.other_cents', 27000)->assertJsonPath('data.receipt.cash_received_cents', 0)->assertJsonPath('data.receipt.change_cents', 0)->json('data');
        $this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm', $payment)->assertOk();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertSame(27000, (int) $result['receipt']['amount_cents']);
    }

    public function test_merging_accounts_carries_both_shipping_charges_once(): void
    {
        $a = $this->account();
        $body = $this->payload($a);
        $body['shipping_cost'] = '70.00';
        $a = $this->saveAccount($a, $body);
        $b = $this->account();
        $body = $this->payload($b, 1);
        $body['shipping_cost'] = '120.00';
        $b = $this->saveAccount($b, $body);
        $operation = ['request_id' => (string) Str::uuid(), 'operation' => 'merge', 'sources' => [['uuid' => $a['uuid'], 'revision' => $a['revision']]], 'target_uuid' => $b['uuid'], 'target_revision' => $b['revision'], 'new_target' => false, 'price_policy' => 'catalog', 'promotion_policy' => 'target', 'reason' => 'Unir compras con envío', 'preview' => true];
        $preview = $this->postJson('/api/cashier/accounts/reorganize', $operation)->assertOk()->json('data');
        $this->assertSame('190.00', $preview['after'][0]['shipping_cost']);
        $operation['preview'] = false;
        $operation['preview_hash'] = $preview['preview_hash'];
        $this->postJson('/api/cashier/accounts/reorganize', $operation)->assertOk();
        $this->postJson('/api/cashier/accounts/reorganize', $operation)->assertOk();
        $this->getJson('/api/cashier/accounts/'.$b['uuid'])->assertOk()->assertJsonPath('data.shipping_cost', '190.00')->assertJsonPath('data.totals.known_total_cents', 79000);
    }

    public function test_account_can_be_split_into_three_and_merged_without_sales_or_inventory_changes(): void
    {
        $original = $this->account();
        $original = $this->saveAccount($original, $this->payload($original, 0, '6'));
        $parts = [];
        foreach ([2, 1] as $quantity) {
            $operation = ['request_id' => (string) Str::uuid(), 'operation' => 'split',
                'sources' => [['uuid' => $original['uuid'], 'revision' => $original['revision'], 'lines' => [$original['items'][0]['line_uuid'] => $quantity]]],
                'target_uuid' => (string) Str::uuid(), 'new_target' => true, 'price_policy' => 'catalog', 'promotion_policy' => 'target', 'reason' => 'Separar cuentas del carrito', 'preview' => true];
            $preview = $this->postJson('/api/cashier/accounts/reorganize', $operation)->assertOk()->json('data');
            $operation['preview'] = false;
            $operation['preview_hash'] = $preview['preview_hash'];
            $this->postJson('/api/cashier/accounts/reorganize', $operation)->assertOk();
            $parts[] = $this->getJson('/api/cashier/accounts/'.$operation['target_uuid'])->assertOk()->json('data');
            $original = $this->getJson('/api/cashier/accounts/'.$original['uuid'])->assertOk()->json('data');
        }
        $this->assertDatabaseCount('pos_drafts', 3);
        $this->assertSame(60000, $original['totals']['known_total_cents'] + array_sum(array_column(array_column($parts, 'totals'), 'known_total_cents')));
        $merge = ['request_id' => (string) Str::uuid(), 'operation' => 'merge',
            'sources' => array_map(fn ($part) => ['uuid' => $part['uuid'], 'revision' => $part['revision']], $parts),
            'target_uuid' => $original['uuid'], 'target_revision' => $original['revision'], 'new_target' => false,
            'price_policy' => 'catalog', 'promotion_policy' => 'target', 'reason' => 'Reunir tres cuentas en una', 'preview' => true];
        $preview = $this->postJson('/api/cashier/accounts/reorganize', $merge)->assertOk()->json('data');
        $merge['preview'] = false;
        $merge['preview_hash'] = $preview['preview_hash'];
        $this->postJson('/api/cashier/accounts/reorganize', $merge)->assertOk();
        $this->postJson('/api/cashier/accounts/reorganize', $merge)->assertOk();
        $merged = $this->getJson('/api/cashier/accounts/'.$original['uuid'])->assertOk()->assertJsonPath('data.totals.known_total_cents', 60000)->json('data');
        $this->assertEquals(6, array_sum(array_column($merged['items'], 'quantity')));
        foreach ($parts as $part) {
            $this->getJson('/api/cashier/accounts/'.$part['uuid'])->assertOk()->assertJsonPath('data.account.state', 'MERGED');
        }
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->products[0]->id, 'location_id' => $this->location, 'quantity' => 1000]);
    }

    public function test_catalog_rename_is_used_in_cart_without_overwriting_original_captured_name(): void
    {
        $product = $this->products[0];
        DB::table('products')->where('id', $product->id)->update(['catalog_handle' => 'renamed-cart-product']);
        $account = $this->account();
        $account = $this->saveAccount($account, $this->payload($account));
        $editor = app(\App\Services\Products\ProductAuthoringService::class);
        $context = $editor->project($this->seller, $product->id);
        $data = $context['sections']['general'];
        $data['name'] = 'Nombre vigente en catálogo';
        $editor->saveSection($this->seller, $product->id, 'general', ['request_id' => (string) Str::uuid(), 'expected_version' => $context['versions']['general'], 'data' => $data]);
        $this->getJson('/api/cashier/accounts/'.$account['uuid'])->assertOk()
            ->assertJsonPath('data.items.0.product.name', 'Nombre vigente en catálogo')
            ->assertJsonPath('data.items.0.display_name', 'Nombre vigente en catálogo')
            ->assertJsonPath('data.items.0.captured_name', $product->name)
            ->assertJsonPath('data.totals.known_total_cents', 20000);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'name' => $product->name, 'catalog_name' => 'Nombre vigente en catálogo']);
        $this->assertDatabaseHas('pos_draft_items', ['draft_id' => DB::table('pos_drafts')->where('uuid', $account['uuid'])->value('id'), 'captured_name' => $product->name]);
    }

    public function test_variant_cart_uses_parent_catalog_name_and_keeps_the_physical_reference(): void
    {
        $root = $this->products[0];
        $physical = $this->products[1];
        DB::table('products')->where('id', $root->id)->update(['catalog_handle' => 'grouped-cart-product', 'catalog_name' => 'Nombre de familia actualizado']);
        DB::table('products')->where('id', $physical->id)->update(['catalog_parent_id' => $root->id]);
        $presentation = Data::insert('product_presentations', ['product_id' => $root->id, 'inventory_product_id' => $physical->id,
            'name' => 'Caja', 'sku' => 'RENAMED-BOX', 'barcode' => '', 'price' => '200.00', 'multiplier_to_base' => 1, 'is_active' => true]);
        $account = $this->account();
        $body = $this->payload($account, 1);
        $body['items'][0]['presentation_id'] = $presentation;
        $saved = $this->saveAccount($account, $body);
        $this->assertSame('Nombre de familia actualizado', $saved['items'][0]['product']['name']);
        $this->assertSame($physical->id, $saved['items'][0]['product_id']);
        $this->assertSame($presentation, $saved['items'][0]['presentation_id']);
        $this->assertSame($physical->name, $saved['items'][0]['captured_name']);
    }

    public function test_renaming_the_catalog_does_not_rewrite_a_completed_cart_or_receipt(): void
    {
        $account = $this->account();
        $account = $this->saveAccount($account, $this->payload($account));
        $payment = ['revision' => $account['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 20000,
            'expected_total_cents' => 20000, 'physical_stock_confirmed' => true];
        $receipt = $this->postJson('/api/cashier/drafts/'.$account['uuid'].'/confirm', $payment)->assertOk()->json('data.receipt');
        DB::table('products')->where('id', $this->products[0]->id)->update(['catalog_name' => 'Nombre posterior a la venta']);
        $this->getJson('/api/cashier/accounts/'.$account['uuid'])->assertOk()
            ->assertJsonPath('data.items.0.product.name', $this->products[0]->name)
            ->assertJsonPath('data.items.0.captured_name', $this->products[0]->name);
        $this->postJson('/api/cashier/drafts/'.$account['uuid'].'/confirm', $payment)->assertOk()->assertJsonPath('data.receipt', $receipt);
    }

    public function test_total_sale_weight_survives_saving_recovery_and_checkout_without_multiplying_by_quantity(): void
    {
        $account = $this->account();
        $body = $this->payload($account);
        $body['total_weight_kg'] = '2.75';
        $account = $this->saveAccount($account, $body);
        $this->assertSame('2.750', $account['total_weight_kg']);
        $this->getJson('/api/cashier/accounts/'.$account['uuid'])->assertOk()->assertJsonPath('data.total_weight_kg', '2.750');
        $pending = app(\App\Services\Cashier\PosAccountService::class)->receipt($this->seller, $account['uuid']);
        $this->assertSame('2.750', $pending['receipt']['total_weight_kg']);
        $payment = ['revision' => $account['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true];
        $url = '/api/cashier/drafts/'.$account['uuid'].'/confirm';
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.total_weight_kg', '2.750');
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.total_weight_kg', '2.750');
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
    }

    public function test_ready_account_accepts_a_decimal_total_weight_and_freezes_it_in_the_same_payment(): void
    {
        $account = $this->account();
        $account = $this->saveAccount($account, $this->payload($account));
        $account = $this->postJson('/api/cashier/accounts/'.$account['uuid'].'/ready', ['request_id' => (string) Str::uuid(), 'revision' => $account['revision']])->assertOk()->json('data');
        $payment = ['revision' => $account['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true, 'total_weight_kg' => '0.125'];
        $url = '/api/cashier/drafts/'.$account['uuid'].'/confirm';
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.total_weight_kg', '0.125');
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('data.receipt.total_weight_kg', '0.125');
        $this->postJson($url, array_replace($payment, ['total_weight_kg' => '9.999']))->assertConflict();
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_invalid_total_weights_do_not_modify_a_draft_or_create_a_sale(): void
    {
        $account = $this->account();
        $account = $this->saveAccount($account, $this->payload($account));
        foreach (['-1', '1.1234', 'NaN', '100000', '1e2'] as $weight) {
            $body = $this->payload($account);
            $body['total_weight_kg'] = $weight;
            $this->putJson('/api/cashier/accounts/'.$account['uuid'], $body)->assertUnprocessable()->assertJsonValidationErrors('total_weight_kg');
            $this->postJson('/api/cashier/drafts/'.$account['uuid'].'/confirm', ['revision' => $account['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true, 'total_weight_kg' => $weight])->assertUnprocessable()->assertJsonValidationErrors('total_weight_kg');
        }
        $this->getJson('/api/cashier/accounts/'.$account['uuid'])->assertOk()->assertJsonPath('data.total_weight_kg', null);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_reorganizing_accounts_clears_the_manual_total_weight_so_it_can_be_recaptured(): void
    {
        $source = $this->account();
        $body = $this->payload($source);
        $body['total_weight_kg'] = '3.750';
        $source = $this->saveAccount($source, $body);
        $target = $this->account();
        $body = $this->payload($target);
        $body['total_weight_kg'] = '1.250';
        $target = $this->saveAccount($target, $body);
        $operation = ['request_id' => (string) Str::uuid(), 'operation' => 'split', 'sources' => [['uuid' => $source['uuid'], 'revision' => $source['revision'], 'lines' => [$source['items'][0]['line_uuid'] => 1]]], 'target_uuid' => $target['uuid'], 'target_revision' => $target['revision'], 'new_target' => false, 'price_policy' => 'catalog', 'promotion_policy' => 'target', 'reason' => 'Separar y volver a pesar', 'preview' => true];
        $preview = $this->postJson('/api/cashier/accounts/reorganize', $operation)->assertOk()->json('data');
        $operation['preview'] = false;
        $operation['preview_hash'] = $preview['preview_hash'];
        $this->postJson('/api/cashier/accounts/reorganize', $operation)->assertOk();
        $this->getJson('/api/cashier/accounts/'.$source['uuid'])->assertOk()->assertJsonPath('data.total_weight_kg', null);
        $this->getJson('/api/cashier/accounts/'.$target['uuid'])->assertOk()->assertJsonPath('data.total_weight_kg', null);
        $this->assertDatabaseCount('sales', 0);
    }
}
