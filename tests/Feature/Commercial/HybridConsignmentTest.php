<?php

namespace Tests\Feature\Commercial;

use App\Models\Product;
use App\Models\User;
use App\Services\Commercial\ConsignmentService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class HybridConsignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $reviewer;

    private int $warehouse;

    private int $product;

    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 20));
        $role = Data::insert('roles', ['name' => 'admin']);
        $this->operator = User::factory()->create(['role_id' => $role, 'phone' => (string) random_int(3125550000, 3125559999)]);
        $this->reviewer = User::factory()->create(['role_id' => $role, 'phone' => (string) random_int(3125550000, 3125559999)]);
        $this->warehouse = Data::insert('inventory_locations', ['name' => 'Matriz', 'code' => 'HYB-M', 'type' => 'warehouse']);
        foreach ([$this->operator, $this->reviewer] as $person) {
            $reg = app(\App\Services\Cashier\PosShiftService::class)->registers($person, ['location_id' => $this->warehouse, 'name' => 'Caja '.$person->id]);
            app(\App\Services\Cashier\PosShiftService::class)->open($person, ['uuid' => (string) Str::uuid(), 'register_id' => $reg['id'], 'opening_cents' => 0]);
        }
        $this->client = Data::insert('clients', ['name' => 'Puesto sintético', 'phone' => '3125550100', 'active' => true]);
        $pr = Data::insert('product_roles', ['name' => 'Mercancía']);
        $p = new Product;
        $p->forceFill(['name' => 'Producto sintético', 'description' => 'Producto de prueba', 'unit' => 'pza', 'product_role_id' => $pr, 'sale_price' => '100.00', 'requires_document_review' => false, 'tracks_inventory' => true, 'is_sellable' => true])->save();
        $this->product = $p->id;
        app(InventoryMovementService::class)->record($p->id, 1000, null, $this->warehouse, 'adjustment_in', $this->operator->id, 'Stock sintético');
    }

    private function create(string $kind = 'stand'): int
    {
        return $this->actingAs($this->operator, 'api')->postJson('/api/cashier/consignment-accounts', ['request_id' => (string) Str::uuid(), 'client_id' => $this->client, 'location_id' => $this->warehouse, 'kind' => $kind, 'year' => 2026, 'name' => 'Diciembre 2026'])->assertOk()->json('data.summary.id');
    }

    private function command(int $s, string $action, array $extra = [], ?User $actor = null): array
    {
        return $this->actingAs($actor ?? $this->operator, 'api')->postJson('/api/cashier/consignment-accounts/'.$s.'/'.$action, array_replace(['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'reason' => 'Operación sintética revisada'], $extra))->assertOk()->json('data');
    }

    private function delivery(int $s, string $quantity, string $price = '100.00'): array
    {
        return $this->command($s, 'delivery', ['items' => [['product_id' => $this->product, 'quantity' => $quantity, 'unit_price' => $price]]]);
    }

    private function payment(int $s, string $amount): array
    {
        $p = $this->command($s, 'payment', ['amount' => $amount, 'method' => 'cash', 'overpay_confirmed' => true]);

        return $this->command($s, 'approve', ['operation_id' => $p['operation_id']], $this->reviewer);
    }

    public function test_real_passport_tokens_preserve_account_access_and_revocation(): void
    {
        $season = $this->create();
        $directory = sys_get_temp_dir().'/psr-hybrid-passport-'.Str::uuid();
        mkdir($directory, 0700);
        $previousKeys = \Laravel\Passport\Passport::$keyPath;
        \Laravel\Passport\Passport::loadKeysFrom($directory);
        config(['passport.private_key' => null, 'passport.public_key' => null]);
        try {
            // Generate fixture keys with native OpenSSL, keeping its state inside this directory.
            $configuration = $directory.'/openssl.cnf';
            file_put_contents($configuration, 'RANDFILE = '.$directory.'/random-state'.PHP_EOL);
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $configuration]);
            $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
            $this->assertTrue(openssl_pkey_export($key, $privateKey, null, ['config' => $configuration]));
            file_put_contents($directory.'/oauth-private.key', $privateKey);
            file_put_contents($directory.'/oauth-public.key', openssl_pkey_get_details($key)['key']);
            chmod($directory.'/oauth-private.key', 0600);
            chmod($directory.'/oauth-public.key', 0600);
            // The setup request used actingAs; rebuild its guard with the fixture keys.
            $this->app->forgetInstance(\League\OAuth2\Server\ResourceServer::class);
            $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);
            auth()->forgetGuards();
            // Keep the application's existing integer client IDs; no OAuth schema conversion.
            DB::table('oauth_clients')->insert(['secret' => \Illuminate\Support\Facades\Hash::make(Str::random(40)), 'name' => 'Consignación sintética', 'provider' => 'users', 'redirect' => '', 'personal_access_client' => true, 'password_client' => false, 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);
            $token = $this->operator->createToken('Aceptación aislada');
            auth()->forgetGuards();
            $this->withToken($token->accessToken)->getJson('/api/cashier/consignment-accounts/'.$season)
                ->assertOk()->assertJsonPath('data.summary.id', $season);
            $other = User::factory()->create(['phone' => '3125550315']);
            $otherToken = $other->createToken('Otra cuenta sintética');
            auth()->forgetGuards();
            $this->withToken($otherToken->accessToken)->getJson('/api/cashier/consignment-accounts/'.$season)->assertNotFound();
            $token->token->revoke();
            auth()->forgetGuards();
            $this->withToken($token->accessToken)->getJson('/api/cashier/consignment-accounts/'.$season)->assertUnauthorized();
        } finally {
            \Laravel\Passport\Passport::$keyPath = $previousKeys;
            foreach (glob($directory.'/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function test_required_stand_example_refund_and_final_settlement_without_double_stock_or_cash(): void
    {
        $s = $this->create();
        $d = $this->delivery($s, '50');
        $line = $d['account']['goods'][0]['id'];
        $this->payment($s, '3000.00');
        $this->delivery($s, '40');
        $this->payment($s, '5000.00');
        $this->delivery($s, '60');
        $this->payment($s, '10000.00');
        $r = $this->command($s, 'return', ['closed_goods' => true, 'items' => [['line_id' => $line, 'quantity' => '30']]]);
        $r = $this->command($s, 'approve', ['operation_id' => $r['operation_id']], $this->reviewer);
        $summary = $r['account']['summary'];
        $this->assertSame(1500000, $summary['delivered_cents']);
        $this->assertSame(300000, $summary['returned_cents']);
        $this->assertSame(1800000, $summary['paid_cents']);
        $this->assertSame(-600000, $summary['balance_cents']);
        $this->assertTrue($summary['financial_matches']);
        $refund = $this->command($s, 'refund', ['amount' => '6000.00']);
        $this->command($s, 'approve', ['operation_id' => $refund['operation_id']], $this->reviewer);
        $done = $this->command($s, 'refund_execute', ['operation_id' => $refund['operation_id'], 'method' => 'cash']);
        $this->assertSame(0, $done['account']['summary']['balance_cents']);
        $this->assertDatabaseCount('pos_shift_documents', 4);
        $compat = app(\App\Services\Commercial\SeasonService::class)->statement($done['account']['account']['id'], $s, $this->operator);
        $this->assertSame(0, $compat['settlement_cents']);
        $this->assertSame(600000, $compat['refunded_cents']);
        $this->assertSame('open', $done['account']['summary']['state']);
        $before = DB::table('inventory_movements')->count();
        $kept = array_map(fn ($l) => ['line_id' => $l['id'], 'sold' => '0', 'kept' => \App\Services\Commercial\Fixed::quantity($l['remaining_milli'])], $done['account']['goods']);
        $partial = $this->command($s, 'partial_cut', ['items' => $kept]);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->assertSame('open', $partial['account']['summary']['state']);
        $sold = array_map(fn ($l) => ['line_id' => $l['id'], 'sold' => \App\Services\Commercial\Fixed::quantity($l['remaining_milli']), 'kept' => '0'], $done['account']['goods']);
        $final = $this->command($s, 'final_cut', ['items' => $sold]);
        $this->assertSame('settled', $final['account']['summary']['state']);
        $this->assertSame(0, $final['account']['summary']['balance_cents']);
        $this->assertSame(0, DB::table('sales')->count()); // No duplicate ordinary sale; final commercial sale records the disposition.
        $this->assertSame('880.000', number_format((float) DB::table('inventory_balances')->where('product_id', $this->product)->where('location_id', $this->warehouse)->value('quantity'), 3, '.', ''));
        $this->actingAs($this->operator, 'api')->postJson('/api/cashier/consignment-accounts/'.$s.'/payment', ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'amount' => '1', 'method' => 'cash'])->assertUnprocessable();
    }

    public function test_person_overpayment_reserves_pending_payments_and_independent_review(): void
    {
        $s = $this->create('person');
        $this->delivery($s, '50');
        $p = $this->command($s, 'payment', ['amount' => '4000', 'method' => 'cash']);
        $url = '/api/cashier/consignment-accounts/'.$s;
        $this->postJson($url.'/payment', ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'amount' => '1000.01', 'method' => 'cash'])->assertUnprocessable();
        $this->postJson($url.'/approve', ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'reason' => 'Intento propio', 'operation_id' => $p['operation_id']])->assertUnprocessable();
        $this->command($s, 'approve', ['operation_id' => $p['operation_id']], $this->reviewer);
        $this->assertSame(100000, app(ConsignmentService::class)->summary($s)['balance_cents']);
    }

    public function test_historical_prices_specific_delivery_and_duplicate_request_keys(): void
    {
        $s = $this->create();
        $one = $this->delivery($s, '10', '100');
        $two = $this->delivery($s, '10', '200');
        $line = $two['account']['goods'][1]['id'];
        $body = ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'closed_goods' => true, 'items' => [['line_id' => $line, 'quantity' => '5']]];
        $url = '/api/cashier/consignment-accounts/'.$s.'/return';
        $r = $this->postJson($url, $body)->assertOk()->json('data');
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.operation_id', $r['operation_id']);
        $this->postJson($url, array_replace($body, ['items' => [['line_id' => $line, 'quantity' => '6']]]))->assertUnprocessable();
        $approved = $this->command($s, 'approve', ['operation_id' => $r['operation_id']], $this->reviewer);
        $this->assertSame(100000, $approved['receipt']['amount_cents']);
        $this->assertSame(200000, $approved['account']['summary']['balance_cents']);
        $this->postJson($url, ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'closed_goods' => true, 'items' => [['line_id' => $line, 'quantity' => '6']]])->assertUnprocessable();
    }

    public function test_pending_price_is_not_zero_and_blocks_final_settlement(): void
    {
        $s = $this->create();
        $d = $this->command($s, 'delivery', ['items' => [['product_id' => $this->product, 'quantity' => '10', 'unit_price' => null]]]);
        $line = $d['account']['goods'][0]['id'];
        $this->assertTrue($d['account']['summary']['provisional']);
        $this->assertNull($d['account']['goods'][0]['unit_price_cents']);
        $cut = $this->command($s, 'final_cut', ['items' => [['line_id' => $line, 'sold' => '10', 'kept' => '0']]]);
        $this->assertSame('pending_settlement', $cut['account']['summary']['state']);
        $p = $this->command($s, 'price', ['items' => [['line_id' => $line, 'unit_price' => '100']]]);
        $this->assertSame(100000, $p['account']['summary']['balance_cents']);
        $this->assertFalse($p['account']['summary']['provisional']);
        $this->assertTrue($p['account']['summary']['financial_matches']);
    }

    public function test_unrelated_user_cannot_discover_or_mutate_accounts(): void
    {
        $s = $this->create();
        $this->delivery($s, '10');
        $role = Data::insert('roles', ['name' => 'website_customer']);
        $outsider = User::factory()->create(['role_id' => $role, 'phone' => (string) random_int(3125550000, 3125559999)]);
        $this->actingAs($outsider, 'api')->getJson('/api/cashier/consignment-accounts')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/cashier/consignment-accounts/'.$s)->assertNotFound();
        $this->postJson('/api/cashier/consignment-accounts/'.$s.'/payment', ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'amount' => '10', 'method' => 'cash'])->assertForbidden();
    }

    public function test_partial_cut_allows_restock_and_final_cut_with_debt_stays_pending(): void
    {
        $s = $this->create();
        $d = $this->delivery($s, '10');
        $line = $d['account']['goods'][0]['id'];
        $partial = $this->command($s, 'partial_cut', ['items' => [['line_id' => $line, 'sold' => '3', 'kept' => '7']]]);
        $snapshot = $partial['receipt']['snapshot'];
        $next = $this->delivery($s, '5');
        $this->assertSame(150000, $next['account']['summary']['balance_cents']);
        $this->assertSame(100000, $snapshot['delivered_cents']);
        $cut = $this->command($s, 'final_cut', ['items' => []]);
        $this->assertSame('pending_settlement', $cut['account']['summary']['state']);
        $this->assertFalse($cut['receipt']['finalized']);
    }

    public function test_payment_reversal_is_compensating_and_original_receipt_remains(): void
    {
        $s = $this->create();
        $this->delivery($s, '10');
        $p = $this->payment($s, '500');
        $original = DB::table('commercial_operations')->where('id', $p['operation_id'])->value('receipt');
        $r = $this->command($s, 'reverse', ['operation_id' => $p['operation_id']], $this->reviewer);
        $this->assertSame(100000, $r['account']['summary']['balance_cents']);
        $this->assertSame($original, DB::table('commercial_operations')->where('id', $p['operation_id'])->value('receipt'));
        $this->assertSame(1, DB::table('commercial_operations')->where('reverses_id', $p['operation_id'])->count());
        $this->assertTrue($r['account']['summary']['financial_matches']);
    }

    public function test_returns_are_reserved_and_reversal_restores_exact_quantities(): void
    {
        $s = $this->create();
        $d = $this->delivery($s, '10');
        $line = $d['account']['goods'][0]['id'];
        $r = $this->command($s, 'return', ['closed_goods' => true, 'items' => [['line_id' => $line, 'quantity' => '7']]]);
        $this->postJson('/api/cashier/consignment-accounts/'.$s.'/return', ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'closed_goods' => true, 'items' => [['line_id' => $line, 'quantity' => '4']]])->assertUnprocessable();
        $this->command($s, 'approve', ['operation_id' => $r['operation_id']], $this->reviewer);
        $reverse = $this->command($s, 'reverse', ['operation_id' => $r['operation_id']], $this->reviewer);
        $this->assertSame(10000, $reverse['account']['goods'][0]['returnable_milli']);
        $this->assertSame(100000, $reverse['account']['summary']['balance_cents']);
    }

    public function test_scope_and_cash_link_are_real_and_card_is_separate_from_cash(): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->operator->forceFill(['authorization_version' => 2])->save();
        foreach (['consignments.view', 'consignments.create', 'consignments.deliver', 'consignments.restock', 'consignments.payment', 'sales.shift.own', 'sales.record_own', 'prices.view'] as $p) {
            DB::table('authorization_permission_assignments')->insert(['user_id' => $this->operator->id, 'permission' => $p, 'scope_type' => 'sale_location', 'scope_id' => $this->warehouse, 'granted_by' => $this->reviewer->id, 'reason' => 'Prueba de ámbito', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('0', 64)]);
        }
        $shift = app(\App\Services\Cashier\PosShiftService::class)->state($this->operator)['shift'];
        $s = $this->create();
        $this->delivery($s, '10');
        $p = $this->command($s, 'payment', ['amount' => '100', 'method' => 'card', 'reference' => 'TARJETA-PRUEBA']);
        $this->command($s, 'approve', ['operation_id' => $p['operation_id']], $this->reviewer);
        $cut = app(\App\Services\Cashier\PosShiftService::class)->show($this->operator, $shift['id']);
        $this->assertSame(0, $cut['expected_now_cents']);
        $this->assertSame(10000, $cut['card_cents']);
        $this->assertSame(1, DB::table('pos_shift_documents')->where('document_type', 'consignment')->where('document_id', $p['operation_id'])->count());
        $foreign = Data::insert('inventory_locations', ['name' => 'Ajena', 'code' => 'HYB-A', 'type' => 'warehouse']);
        $this->actingAs($this->operator, 'api')->postJson('/api/cashier/consignment-accounts', ['request_id' => (string) Str::uuid(), 'client_id' => $this->client, 'location_id' => $foreign, 'kind' => 'stand', 'year' => 2026, 'name' => 'Cuenta ajena'])->assertForbidden();
    }

    public function test_closed_package_equivalence_does_not_change_commercial_price(): void
    {
        Product::whereKey($this->product)->update(['inventory_pack_size' => 10, 'units_package' => 20, 'price_package' => '500']);
        $s = $this->create();
        $d = $this->command($s, 'delivery', ['items' => [['product_id' => $this->product, 'quantity' => '3', 'price_tier' => 'package', 'unit_price' => '500']]]);
        $g = $d['account']['goods'][0];
        $this->assertSame(3000, $g['commercial_quantity_milli']);
        $this->assertSame(6000, $g['quantity_milli']);
        $this->assertSame(150000, $d['account']['summary']['delivered_cents']);
        $r = $this->command($s, 'return', ['closed_goods' => true, 'items' => [['line_id' => $g['id'], 'quantity' => '1']]]);
        $r = $this->command($s, 'approve', ['operation_id' => $r['operation_id']], $this->reviewer);
        $this->assertSame(50000, $r['receipt']['amount_cents']);
    }

    public function test_receipts_and_calendar_seasons_do_not_leak_to_another_member(): void
    {
        $s = $this->create();
        $d = $this->delivery($s, '1');
        $this->get('/api/cashier/consignment-accounts/'.$s.'/receipts/'.$d['operation_id'])->assertOk()->assertSee('Entrega a consignación');
        $csv = $this->get('/api/cashier/consignment-accounts/report.csv')->assertOk();
        $this->assertStringContainsString('Saldo', $csv->streamedContent());
        $this->postJson('/api/commercial/accounts/'.$d['account']['account']['id'].'/operations', ['request_id' => (string) Str::uuid()])->assertUnprocessable();
        $other = Data::insert('clients', ['name' => 'Otro cliente', 'phone' => '3125550111', 'active' => true]);
        $next = $this->postJson('/api/cashier/consignment-accounts', ['request_id' => (string) Str::uuid(), 'client_id' => $other, 'location_id' => $this->warehouse, 'kind' => 'person', 'year' => 2026, 'name' => 'Otra cuenta'])->assertOk()->json('data.summary.id');
        $this->get('/api/cashier/consignment-accounts/'.$next.'/receipts/'.$d['operation_id'])->assertNotFound();
    }

    public function test_saved_pos_cart_is_bound_to_account_and_cannot_be_charged_as_cash(): void
    {
        $type = Data::insert('client_types', ['name' => 'Público general', 'description' => 'Tarifa de prueba']);
        DB::table('clients')->where('id', $this->client)->update(['client_type_id' => $type]);
        $s = $this->create();
        $uuid = (string) Str::uuid();
        $d = $this->postJson('/api/cashier/drafts', ['uuid' => $uuid, 'location_id' => $this->warehouse])->assertCreated()->json('data');
        $d = $this->putJson('/api/cashier/drafts/'.$uuid, ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'date' => '2026-12-20', 'location_id' => $this->warehouse, 'customer_id' => $this->client, 'client_type_id' => $type, 'client_name' => 'Puesto sintético', 'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->product, 'quantity' => '2', 'unit_price' => '100.00', 'reference_price' => '100.00', 'price_tier' => 'unit', 'price_state' => 'registered', 'captured_name' => 'Producto sintético']]])->assertOk()->json('data');
        $intent = $this->postJson('/api/cashier/drafts/'.$uuid.'/consignment-intent', ['request_id' => (string) Str::uuid(), 'revision' => $d['revision'], 'season_id' => $s])->assertOk()->json('data');
        $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', ['revision' => $intent['revision'], 'date' => '2026-12-20', 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true])->assertUnprocessable();
        $request = ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'draft_uuid' => $uuid, 'revision' => $intent['revision']];
        $url = '/api/cashier/consignment-accounts/'.$s.'/delivery';
        $response = $this->postJson($url, $request);
        $this->assertSame(200, $response->status(), $response->getContent());
        $delivered = $response->json('data');
        $this->postJson($url, $request)->assertOk()->assertJsonPath('data.operation_id', $delivered['operation_id']);
        $this->assertSame('consigned', DB::table('pos_drafts')->where('uuid', $uuid)->value('status'));
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(20000, $delivered['account']['summary']['balance_cents']);
    }

    public function test_return_after_person_payment_requires_credit_authority_and_explicit_refund(): void
    {
        $s = $this->create('person');
        $d = $this->delivery($s, '10');
        $this->payment($s, '1000');
        $r = $this->command($s, 'return', ['closed_goods' => true, 'items' => [['line_id' => $d['account']['goods'][0]['id'], 'quantity' => '2']]]);
        DB::table('user_permission_denials')->insert(['user_id' => $this->reviewer->id, 'permission' => 'consignments.return.credit']);
        $this->actingAs($this->reviewer, 'api')->postJson('/api/cashier/consignment-accounts/'.$s.'/approve', ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'operation_id' => $r['operation_id'], 'reason' => 'Revisión responsable'])->assertForbidden();
        DB::table('user_permission_denials')->where('user_id', $this->reviewer->id)->delete();
        $accepted = $this->command($s, 'approve', ['operation_id' => $r['operation_id']], $this->reviewer);
        $this->assertSame(-20000, $accepted['account']['summary']['balance_cents']);
        $this->assertSame(100000, $accepted['account']['summary']['paid_cents']);
    }

    public function test_regulated_delivery_requires_real_private_document_not_a_checkbox(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        Product::whereKey($this->product)->update(['requires_document_review' => true]);
        $s = $this->create();
        $v = ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'reference' => 'Permiso sintético', 'document_reviewed' => true, 'items' => [['product_id' => $this->product, 'quantity' => '1', 'unit_price' => '100']]];
        $this->postJson('/api/cashier/consignment-accounts/'.$s.'/delivery', $v)->assertUnprocessable();
        $proof = $this->postJson('/api/cashier/consignment-accounts/'.$s.'/documents', ['request_id' => (string) Str::uuid(), 'file' => \Illuminate\Http\UploadedFile::fake()->image('permiso.png')])->assertOk()->json('data.document_id');
        $this->postJson('/api/cashier/consignment-accounts/'.$s.'/delivery', $v + ['document_id' => $proof])->assertOk();
        $this->assertSame(1, DB::table('inventory_capture_evidence')->count());
    }

    public function test_preview_and_identifier_resolution_never_move_stock_or_money(): void
    {
        Product::whereKey($this->product)->update(['sku' => 'HYB-SCAN']);
        $s = $this->create();
        $d = $this->delivery($s, '10', '200');
        $line = $d['account']['goods'][0]['id'];
        $moves = DB::table('inventory_movements')->count();
        $ops = DB::table('commercial_operations')->count();
        $this->postJson('/api/cashier/consignment-accounts/'.$s.'/preview', ['action' => 'return', 'items' => [['line_id' => $line, 'quantity' => '2']]])->assertOk()->assertJsonPath('data.before_cents', 200000)->assertJsonPath('data.amount_cents', 40000)->assertJsonPath('data.after_cents', 160000);
        $this->getJson('/api/cashier/consignment-accounts/'.$s.'/scan?scan_code=HYB-SCAN')->assertOk()->assertJsonPath('data.status', 'recognized')->assertJsonPath('data.lines.0.id', $line);
        $this->assertSame($moves, DB::table('inventory_movements')->count());
        $this->assertSame($ops, DB::table('commercial_operations')->count());
    }

    public function test_verified_client_link_reads_only_own_hybrid_account_and_cannot_export(): void
    {
        $s = $this->create();
        $d = $this->delivery($s, '10');
        $role = Data::insert('roles', ['name' => 'website_customer']);
        $customer = User::factory()->create(['role_id' => $role, 'phone' => '3125550133']);
        Data::insert('website_customer_links', ['user_id' => $customer->id, 'client_id' => $this->client, 'granted_by' => $this->operator->id]);
        $this->actingAs($customer, 'api')->getJson('/api/cashier/consignment-accounts')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/cashier/consignment-accounts/'.$s)->assertOk()->assertJsonPath('data.permissions.payment', false);
        $this->get('/api/cashier/consignment-accounts/'.$s.'/receipts/'.$d['operation_id'])->assertOk();
        $this->getJson('/api/cashier/consignment-accounts/report.csv')->assertForbidden();
        DB::table('user_permission_denials')->insert(['user_id' => $customer->id, 'permission' => 'consignments.view']);
        $this->getJson('/api/cashier/consignment-accounts/'.$s)->assertNotFound();
        $this->postJson('/api/cashier/consignment-accounts/'.$s.'/payment', ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'amount' => '1', 'method' => 'cash'])->assertForbidden();
    }

    public function test_reopen_requires_another_authorized_identity_and_a_reason(): void
    {
        $s = $this->create();
        $this->command($s, 'final_cut', ['items' => []]);
        $this->postJson('/api/cashier/consignment-accounts/'.$s.'/reopen', ['request_id' => (string) Str::uuid(), 'date' => '2026-12-20', 'reason' => 'Reapertura por mi mismo'])->assertUnprocessable();
        $opened = $this->command($s, 'reopen', [], $this->reviewer);
        $this->assertSame('open', $opened['account']['summary']['state']);
        $this->delivery($s, '1');
    }

    public function test_reversing_a_valued_pending_delivery_compensates_valuation_without_editing_history(): void
    {
        $s = $this->create();
        $d = $this->command($s, 'delivery', ['items' => [['product_id' => $this->product, 'quantity' => '10', 'unit_price' => null]]]);
        $line = $d['account']['goods'][0]['id'];
        $this->command($s, 'price', ['items' => [['line_id' => $line, 'unit_price' => '100']]]);
        $original = DB::table('commercial_operations')->where('id', $d['operation_id'])->value('receipt');
        $r = $this->command($s, 'reverse', ['operation_id' => $d['operation_id']], $this->reviewer);
        $this->assertSame(0, $r['account']['summary']['balance_cents']);
        $this->assertTrue($r['account']['summary']['financial_matches']);
        $this->assertSame(0, $r['account']['goods'][0]['remaining_milli']);
        $this->assertSame($original, DB::table('commercial_operations')->where('id', $d['operation_id'])->value('receipt'));
    }

    public function test_multiple_stands_for_one_client_never_share_money_or_goods(): void
    {
        $first = $this->create();
        $this->delivery($first, '10');
        $second = $this->postJson('/api/cashier/consignment-accounts', ['request_id' => (string) Str::uuid(), 'client_id' => $this->client, 'location_id' => $this->warehouse, 'kind' => 'stand', 'year' => 2026, 'name' => 'Diciembre', 'account_name' => 'Puesto Norte', 'separate_account' => true])->assertOk()->json('data.summary.id');
        $this->assertNotSame($first, $second);
        $this->delivery($second, '2');
        $this->assertSame(100000, app(ConsignmentService::class)->summary($first)['balance_cents']);
        $this->assertSame(20000, app(ConsignmentService::class)->summary($second)['balance_cents']);
        $this->getJson('/api/cashier/consignment-accounts?client_id='.$this->client)->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson('/api/cashier/consignment-accounts?q=Norte')->assertOk()->assertJsonPath('data.total', 1);
        $this->assertSame(1, DB::table('clients')->count());
    }
}
