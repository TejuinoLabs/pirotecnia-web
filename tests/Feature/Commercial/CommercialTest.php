<?php

namespace Tests\Feature\Commercial;

use App\Models\Product;
use App\Models\User;
use App\Services\Commercial\CommercialInterpreter;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommercialTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    private int $account;

    private int $warehouse;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(12, 0));
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin', 'description' => 'Admin'], ['id' => 3, 'name' => 'user', 'description' => 'Distribuidor']]);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Artículo']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3121234567']);
        $this->member = User::factory()->create(['role_id' => 3, 'phone' => '3121234568']);
        $this->actingAs($this->admin, 'api');
        $this->account = $this->postJson('/api/commercial/accounts', $this->accountData())->assertCreated()->json('data.id');
        $this->warehouse = Data::insert('inventory_locations', ['name' => 'Almacén', 'code' => 'MAIN', 'type' => 'warehouse']);
        $p = new Product;
        $p->forceFill(['name' => 'Artículo', 'description' => '', 'unit' => 'pz', 'product_role_id' => 1, 'requires_document_review' => false])->save();
        $this->product = $p->id;
        app(InventoryMovementService::class)->record($p->id, 1000, null, $this->warehouse, 'adjustment_in', $this->admin->id, 'Inicial');
    }

    private function accountData(array $extra = []): array
    {
        return array_replace(['name' => 'Puesto Centro', 'type' => 'stand', 'mode' => 'consignment', 'principal_id' => $this->member->id, 'active' => true, 'authorization' => 'approved'], $extra);
    }

    private function base(): string
    {
        return '/api/commercial/accounts/'.$this->account;
    }

    private function proposal(string $type, array $extra = []): array
    {
        return array_replace(['type' => $type, 'date' => now(config('mobile.event_timezone'))->toDateString(), 'currency' => 'MXN', 'amount' => null, 'method' => null, 'reference' => null, 'notes' => 'Operación revisada', 'location_id' => $this->warehouse, 'related_id' => null, 'document_reviewed' => false, 'duplicate_reviewed' => false, 'items' => []], $extra);
    }

    private function report(array $p, bool $confirm = true, ?User $actor = null, ?int $season = null): array
    {
        $this->actingAs($actor ?? $this->admin, 'api');
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid(), 'text' => 'Captura administrativa', 'season_id' => $season])->assertCreated()->json('data');
        $op = $this->putJson($this->base().'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $p])->assertOk()->json('data');
        $op = $this->postJson($this->base().'/operations/'.$op['id'].'/submit', ['version' => $op['version']])->assertOk()->json('data');
        if ($confirm) {
            $this->actingAs($this->admin, 'api');
            $op = $this->postJson($this->base().'/operations/'.$op['id'].'/confirm', ['version' => $op['version']])->assertOk()->json('data');
        }

        return $op;
    }

    private function delivery(string $quantity = '300', string $price = '100.00'): array
    {
        return $this->report($this->proposal('delivery', ['items' => [['product_id' => $this->product, 'quantity' => $quantity, 'unit_price' => $price, 'unit' => 'pz']]]));
    }

    private function sale(int $line, string $quantity, string $type = 'sale'): array
    {
        return $this->report($this->proposal($type, ['items' => [['delivery_line_id' => $line, 'quantity' => $quantity, 'unit' => 'pz']]]));
    }

    private function payment(string $amount, bool $apply = true): array
    {
        $p = $this->report($this->proposal('payment', ['amount' => $amount, 'method' => 'cash']));
        if ($apply) {
            $this->postJson($this->base().'/operations/'.$p['id'].'/apply', ['request_id' => (string) Str::uuid(), 'amount' => $amount])->assertOk();
        }

        return $p;
    }

    private function statement(): array
    {
        return $this->getJson($this->base())->assertOk()->json('data.statement');
    }

    private function seasonAccount(int $year = 2026): int
    {
        return $this->postJson($this->base().'/seasons', ['year' => $year])->assertCreated()->json('data.id');
    }

    public function test_season_payment_without_evidence_reconciles_goods_returns_and_credit_without_sale_applications(): void
    {
        $season = $this->seasonAccount();
        $delivery = $this->report($this->proposal('delivery', ['items' => [['product_id' => $this->product, 'quantity' => '10', 'unit_price' => '100.00', 'unit' => 'pz']]]), season: $season);
        $this->report($this->proposal('return', ['items' => [['delivery_line_id' => $delivery['lines'][0]['id'], 'quantity' => '4', 'unit' => 'pz']]]), season: $season);
        $payment = $this->report($this->proposal('payment', ['amount' => '800.00', 'method' => 'transfer']), season: $season);
        $url = $this->base().'/seasons/'.$season;
        $this->getJson($url)->assertOk()->assertJsonPath('data.delivered_cents', 100000)->assertJsonPath('data.returned_cents', 40000)->assertJsonPath('data.paid_cents', 80000)->assertJsonPath('data.credit_cents', 20000)->assertJsonPath('data.remaining_cents', 0)->assertJsonPath('data.is_final', false);
        $this->postJson($this->base().'/operations/'.$payment['id'].'/confirm', ['version' => $payment['version']])->assertOk();
        $this->assertDatabaseCount('commercial_applications', 0);
        $this->assertTrue($this->statement()['reconciliation']['financial_matches']);
        $this->postJson($this->base().'/operations/'.$payment['id'].'/apply', ['request_id' => (string) Str::uuid(), 'amount' => '800.00'])->assertStatus(422);
        $this->postJson($this->base().'/operations/'.$payment['id'].'/reverse', ['request_id' => (string) Str::uuid(), 'reason' => 'Importe registrado incorrectamente'])->assertOk()->assertJsonPath('data.season_id', $season);
        $this->getJson($url)->assertOk()->assertJsonPath('data.paid_cents', 0)->assertJsonPath('data.remaining_cents', 60000);
        $this->assertTrue($this->statement()['reconciliation']['financial_matches']);
    }

    public function test_seasons_are_explicit_isolated_and_do_not_inherit_legacy_payments(): void
    {
        $first = $this->seasonAccount();
        $second = $this->seasonAccount(2025);
        $this->payment('123.00', false);
        $this->report($this->proposal('payment', ['amount' => '456.00', 'method' => 'deposit']), season: $first);
        $this->getJson($this->base().'/seasons/'.$second)->assertOk()->assertJsonPath('data.paid_cents', 0);
        $this->getJson($this->base().'/seasons/'.$first)->assertOk()->assertJsonPath('data.paid_cents', 45600);
        $other = $this->postJson('/api/commercial/accounts', $this->accountData(['name' => 'Otra cuenta']))->assertCreated()->json('data.id');
        $this->getJson('/api/commercial/accounts/'.$other.'/seasons/'.$first)->assertNotFound();
        $this->postJson('/api/commercial/accounts/'.$other.'/operations', ['request_id' => (string) Str::uuid(), 'season_id' => $first])->assertNotFound();
        $this->actingAs($this->member, 'api')->postJson($this->base().'/seasons', ['name' => 'No autorizado', 'from_date' => '2026-12-01', 'to_date' => '2026-12-31'])->assertForbidden();
    }

    public function test_season_rejects_wrong_delivery_dates_and_changed_idempotent_request(): void
    {
        $first = $this->seasonAccount();
        $second = $this->seasonAccount(2025);
        $this->putJson($this->base(), $this->accountData(['mode' => 'credit']))->assertOk();
        $delivery = $this->report($this->proposal('delivery', ['items' => [['product_id' => $this->product, 'quantity' => '1', 'unit_price' => '9999999.00', 'unit' => 'pz']]]), season: $first);
        $this->assertSame(999999900, $this->statement()['balance_cents']);
        $id = (string) Str::uuid();
        $op = $this->postJson($this->base().'/operations', ['request_id' => $id, 'season_id' => $second])->assertCreated()->json('data');
        $this->postJson($this->base().'/operations', ['request_id' => $id, 'season_id' => $first])->assertStatus(422);
        $this->putJson($this->base().'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $this->proposal('return', ['items' => [['delivery_line_id' => $delivery['lines'][0]['id'], 'quantity' => '1', 'unit' => 'pz']]])])->assertStatus(422);
        $this->putJson($this->base().'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $this->proposal('payment', ['date' => '2026-11-30', 'amount' => '1.00', 'method' => 'cash'])])->assertStatus(422);
        $this->assertDatabaseCount('commercial_applications', 0);
    }

    public function test_consignation_reconciles_30000_received_18000_sold_12000_paid_2000_returned(): void
    {
        $delivery = $this->delivery();
        $this->assertSame(0, $this->statement()['balance_cents']);
        $this->sale($delivery['lines'][0]['id'], '180');
        $this->payment('12000.00');
        $this->sale($delivery['lines'][0]['id'], '20', 'return');
        $s = $this->statement();
        $this->assertSame(1000000, $s['custody_cents']);
        $this->assertSame(600000, $s['due_cents']);
        $this->assertSame(1200000, $s['paid_cents']);
        $this->assertTrue($s['reconciliation']['physical_matches']);
        $this->assertTrue($s['reconciliation']['financial_matches']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product, 'location_id' => $this->warehouse, 'quantity' => 720]);
    }

    public function test_availability_sums_remaining_consignments_by_delivery_and_source_location(): void
    {
        $service = app(\App\Services\Inventory\InventoryAvailabilityService::class);
        $this->assertEquals(0, $service->context($this->warehouse)['consigned'][$this->product] ?? 0);
        $first = $this->delivery('100');
        $second = $this->delivery('50');
        $this->sale($first['lines'][0]['id'], '20');
        $this->sale($first['lines'][0]['id'], '10');
        $this->sale($second['lines'][0]['id'], '5', 'return');
        $this->report($this->proposal('sale', ['items' => [['delivery_line_id' => $first['lines'][0]['id'], 'quantity' => '7', 'unit' => 'pz']]]), false);

        $context = $service->context($this->warehouse, productIds: [$this->product]);
        $this->assertEquals(115, $context['consigned'][$this->product]);
        $other = Data::insert('inventory_locations', ['name' => 'Otro almacén', 'code' => 'OTHER', 'type' => 'warehouse']);
        $this->assertCount(0, $service->context($other)['consigned']);
        $this->assertCount(0, $service->context($this->warehouse, productIds: [])['consigned']);
        DB::table('inventory_locations')->whereIn('type', ['warehouse', 'stand'])->update(['active' => false]);
        $this->assertCount(0, $service->context(productIds: [$this->product])['consigned']);
    }

    public function test_two_partial_payments_have_independent_receipts_and_explicit_applications(): void
    {
        $this->report($this->proposal('adjustment', ['amount' => '10000.00']));
        $one = $this->payment('3000.00');
        $two = $this->payment('2000.00');
        $this->assertNotSame($one['folio'], $two['folio']);
        $this->assertSame(500000, $this->statement()['due_cents']);
        $this->assertSame(500000, $this->statement()['paid_cents']);
    }

    public function test_pending_photo_is_not_money_and_member_cannot_confirm_payment(): void
    {
        Storage::fake('local');
        $this->actingAs($this->member, 'api');
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid(), 'text' => 'Aboné 2000'])->json('data');
        $op = $this->post($this->base().'/operations/'.$op['id'].'/upload', ['version' => $op['version'], 'file' => UploadedFile::fake()->image('pago.jpg')], ['Accept' => 'application/json'])->assertOk()->json('data');
        $op = $this->putJson($this->base().'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $this->proposal('payment', ['amount' => '2000.00', 'method' => 'transfer'])])->assertOk()->json('data');
        $op = $this->postJson($this->base().'/operations/'.$op['id'].'/submit', ['version' => $op['version']])->assertOk()->json('data');
        $this->postJson($this->base().'/operations/'.$op['id'].'/confirm', ['version' => $op['version']])->assertForbidden();
        $this->assertSame(0, $this->statement()['balance_cents']);
        $this->assertSame(200000, $this->statement()['pending_payments_cents']);
        $this->actingAs($this->admin, 'api')->postJson($this->base().'/operations/'.$op['id'].'/confirm', ['version' => $op['version']])->assertOk();
        $this->assertSame(200000, $this->statement()['unapplied_cents']);
        $this->assertDatabaseCount('commercial_ledger', 0);
    }

    public function test_account_membership_and_documents_are_isolated_and_revocation_takes_effect(): void
    {
        Storage::fake('local');
        $other = User::factory()->create(['role_id' => 3, 'phone' => '3122222222']);
        $second = $this->postJson('/api/commercial/accounts', $this->accountData(['principal_id' => $other->id, 'name' => 'Otra cuenta']))->assertCreated()->json('data.id');
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid(), 'text' => 'Comprobante'])->json('data');
        $op = $this->post($this->base().'/operations/'.$op['id'].'/upload', ['version' => $op['version'], 'file' => UploadedFile::fake()->image('pago.jpg')], ['Accept' => 'application/json'])->assertOk()->json('data');
        $evidence = $op['evidence'][0]['id'];
        $this->actingAs($other, 'api')->getJson($this->base())->assertNotFound();
        $this->getJson('/api/commercial/accounts/'.$second.'/operations/'.$op['id'])->assertNotFound();
        $this->getJson('/api/commercial/accounts/'.$second.'/evidence/'.$evidence)->assertNotFound();
        $this->actingAs($this->member, 'api')->getJson($this->base().'/evidence/'.$evidence)->assertOk();
        DB::table('commercial_members')->where('account_id', $this->account)->where('user_id', $this->member->id)->update(['active' => false]);
        $this->getJson($this->base())->assertNotFound();
        $this->getJson($this->base().'/evidence/'.$evidence)->assertNotFound();
    }

    public function test_multiple_members_share_balances_without_multiplication(): void
    {
        $other = User::factory()->create(['role_id' => 3, 'phone' => '3123333333']);
        $this->postJson($this->base().'/members', ['user_id' => $other->id, 'active' => true, 'can_report' => true, 'can_receive' => true])->assertOk();
        $this->delivery('10');
        $a = $this->actingAs($this->member, 'api')->getJson($this->base())->assertOk()->json('data.statement');
        $b = $this->actingAs($other, 'api')->getJson($this->base())->assertOk()->json('data.statement');
        $this->assertSame($a['custody_cents'], $b['custody_cents']);
        $this->assertSame(100000, $a['custody_cents']);
    }

    public function test_payment_without_sale_stays_unapplied_and_does_not_invent_goods(): void
    {
        $this->payment('2000.00', false);
        $s = $this->statement();
        $this->assertSame(200000, $s['unapplied_cents']);
        $this->assertSame(0, $s['sold_cents']);
        $this->assertSame(0, $s['balance_cents']);
        $this->assertDatabaseCount('commercial_lines', 0);
    }

    public function test_duplicate_confirmation_and_application_are_idempotent(): void
    {
        $p = $this->report($this->proposal('payment', ['amount' => '3000.00', 'method' => 'cash']));
        $this->postJson($this->base().'/operations/'.$p['id'].'/confirm', ['version' => $p['version'] - 1])->assertOk()->assertJsonPath('data.receipt', $p['receipt']);
        $key = (string) Str::uuid();
        $body = ['request_id' => $key, 'amount' => '3000.00'];
        $this->postJson($this->base().'/operations/'.$p['id'].'/apply', $body)->assertOk();
        $this->postJson($this->base().'/operations/'.$p['id'].'/apply', $body)->assertOk();
        $this->postJson($this->base().'/operations/'.$p['id'].'/apply', ['request_id' => $key, 'amount' => '1.00'])->assertStatus(422);
        $this->assertDatabaseCount('commercial_applications', 1);
        $this->assertDatabaseCount('commercial_ledger', 1);
        $this->assertSame(300000, $this->statement()['credit_cents']);
    }

    public function test_historical_prices_survive_catalog_and_account_mode_changes(): void
    {
        $delivery = $this->delivery('10', '100.00');
        Product::whereKey($this->product)->update(['sale_price' => '9999.00']);
        $this->putJson($this->base(), $this->accountData(['mode' => 'credit']))->assertOk();
        $this->sale($delivery['lines'][0]['id'], '3');
        $this->assertSame(30000, $this->statement()['due_cents']);
        $this->assertDatabaseHas('commercial_lines', ['id' => $delivery['lines'][0]['id'], 'unit_price_cents' => 10000]);
    }

    public function test_credit_delivery_charges_once_and_unsold_return_creates_authorized_credit(): void
    {
        $this->putJson($this->base(), $this->accountData(['mode' => 'credit']))->assertOk();
        $delivery = $this->delivery('100');
        $this->assertSame(1000000, $this->statement()['due_cents']);
        $this->sale($delivery['lines'][0]['id'], '40');
        $this->assertSame(1000000, $this->statement()['due_cents']);
        $this->sale($delivery['lines'][0]['id'], '10', 'return');
        $this->assertSame(900000, $this->statement()['due_cents']);
    }

    public function test_payment_reversal_preserves_original_receipt_and_adds_counterentry(): void
    {
        $this->report($this->proposal('adjustment', ['amount' => '10000.00']));
        $payment = $this->payment('3000.00');
        $this->postJson($this->base().'/operations/'.$payment['id'].'/reverse', ['request_id' => (string) Str::uuid(), 'reason' => 'Transferencia rechazada por el banco'])->assertOk();
        $this->postJson($this->base().'/operations/'.$payment['id'].'/reverse', ['request_id' => (string) Str::uuid(), 'reason' => 'Reintento de la misma reversión'])->assertOk();
        $this->assertSame(1000000, $this->statement()['due_cents']);
        $this->assertSame(0, $this->statement()['paid_cents']);
        $this->getJson($this->base().'/operations/'.$payment['id'])->assertJsonPath('data.receipt', $payment['receipt'])->assertJsonPath('data.status', 'reverted');
        $this->assertDatabaseCount('commercial_applications', 1);
        $this->assertDatabaseCount('commercial_ledger', 3);
    }

    public function test_fractional_quantity_allocation_conserves_original_centavo(): void
    {
        $delivery = $this->delivery('1', '0.01');
        $this->sale($delivery['lines'][0]['id'], '0.500');
        $this->sale($delivery['lines'][0]['id'], '0.500');
        $s = $this->statement();
        $this->assertSame(1, $s['sold_cents']);
        $this->assertSame(0, $s['custody_cents']);
        $this->assertSame(1, $s['due_cents']);
        $this->assertTrue($s['reconciliation']['financial_matches']);
    }

    public function test_receiver_reports_difference_without_changing_delivery_or_stock(): void
    {
        $delivery = $this->delivery('5');
        $receipt = $this->report($this->proposal('receipt', ['related_id' => $delivery['id'], 'difference' => true, 'notes' => 'Recibí una cantidad distinta']), false, $this->member);
        $this->actingAs($this->member, 'api')->postJson($this->base().'/operations/'.$receipt['id'].'/confirm', ['version' => $receipt['version']])->assertOk();
        $this->assertSame(1, $this->statement()['open_incidents']);
        $this->actingAs($this->admin, 'api')->postJson($this->base().'/operations/'.$receipt['id'].'/resolve', ['reason' => 'Se conciliaron las cantidades con evidencia'])->assertOk();
        $this->assertSame(0, $this->statement()['open_incidents']);
        $this->assertSame(50000, $this->statement()['custody_cents']);
    }

    public function test_closed_period_preserves_snapshot_and_blocks_backdating(): void
    {
        $this->report($this->proposal('adjustment', ['amount' => '100.00']));
        $date = now(config('mobile.event_timezone'))->toDateString();
        $cut = $this->postJson($this->base().'/cuts', ['from' => $date, 'to' => $date, 'season' => 'Diciembre'])->assertOk()->json('data');
        $this->assertSame(10000, Data::json($cut['snapshot'])['balance_cents']);
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid(), 'text' => 'Abono tardío'])->json('data');
        $op = $this->putJson($this->base().'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $this->proposal('payment', ['amount' => '10.00', 'method' => 'cash'])])->assertOk()->json('data');
        $this->postJson($this->base().'/operations/'.$op['id'].'/submit', ['version' => $op['version']])->assertStatus(422)->assertJsonPath('code', 'COMMERCIAL_PERIOD_CLOSED');
    }

    public function test_linked_inventory_movement_is_not_recorded_or_reversed_twice(): void
    {
        $a = Data::get('commercial_accounts', $this->account);
        $movement = app(InventoryMovementService::class)->record($this->product, 5, $this->warehouse, $a->location_id, 'transfer', $this->admin->id, 'Movimiento autorizado anterior');
        $this->report($this->proposal('delivery', ['items' => [['product_id' => $this->product, 'quantity' => '5', 'unit' => 'pz', 'unit_price' => '100.00', 'inventory_movement_id' => $movement]]]));
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->postJson('/api/inventory/movements/'.$movement.'/reverse', ['reason' => 'Intento de reversión directa'])->assertStatus(422);
    }

    public function test_money_floats_and_foreign_delivery_ids_are_rejected(): void
    {
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid()])->json('data');
        $this->putJson($this->base().'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $this->proposal('payment', ['amount' => 12.34, 'method' => 'cash'])])->assertStatus(422);
        $this->assertDatabaseCount('commercial_ledger', 0);
    }

    public function test_ai_failure_keeps_commercial_draft_and_inventory_api_cannot_read_it(): void
    {
        $this->app->instance(CommercialInterpreter::class, new class implements CommercialInterpreter
        {
            public function interpret(array $conversation, ?array $current, array $evidence): array
            {
                throw new \RuntimeException('Private provider body');
            }
        });
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid(), 'text' => 'Entregué tres mil como abono'])->json('data');
        $this->postJson($this->base().'/operations/'.$op['id'].'/process', ['version' => $op['version']])->assertOk()->assertJsonPath('data.processing_status', 'processing_error')->assertJsonPath('data.conversation.0.text', 'Entregué tres mil como abono');
        $this->getJson('/api/inventory-captures/'.$op['capture_id'])->assertNotFound();
        $this->assertDatabaseCount('commercial_ledger', 0);
    }

    public function test_receive_only_member_can_acknowledge_but_not_report_money(): void
    {
        $delivery = $this->delivery('5');
        DB::table('commercial_members')->where('account_id', $this->account)->where('user_id', $this->member->id)->update(['can_report' => false, 'can_receive' => true]);
        $receipt = $this->report($this->proposal('receipt', ['related_id' => $delivery['id']]), false, $this->member);
        $this->postJson($this->base().'/operations/'.$receipt['id'].'/confirm', ['version' => $receipt['version']])->assertOk();
        $draft = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid()])->assertCreated()->json('data');
        $this->putJson($this->base().'/operations/'.$draft['id'], ['version' => $draft['version'], 'proposal' => $this->proposal('payment', ['amount' => '1.00', 'method' => 'cash'])])->assertForbidden();
    }

    public function test_payment_cannot_be_overapplied_or_bound_to_another_account_charge(): void
    {
        $payment = $this->payment('100.00', false);
        $url = $this->base().'/operations/'.$payment['id'].'/apply';
        $this->postJson($url, ['request_id' => (string) Str::uuid(), 'amount' => '70.00'])->assertOk();
        $this->postJson($url, ['request_id' => (string) Str::uuid(), 'amount' => '31.00'])->assertStatus(422);
        $this->assertSame(3000, $this->statement()['unapplied_cents']);
        $second = $this->postJson('/api/commercial/accounts', $this->accountData(['name' => 'Otra']))->assertCreated()->json('data.id');
        $old = $this->account;
        $this->account = $second;
        $charge = $this->report($this->proposal('adjustment', ['amount' => '10.00']));
        $this->account = $old;
        $this->postJson($url, ['request_id' => (string) Str::uuid(), 'amount' => '1.00', 'charge_id' => $charge['id']])->assertNotFound();
        $this->assertDatabaseCount('commercial_applications', 1);
    }

    public function test_foreign_delivery_and_excess_custody_are_rejected(): void
    {
        $d = $this->delivery('5');
        $second = $this->postJson('/api/commercial/accounts', $this->accountData(['name' => 'Otra']))->assertCreated()->json('data.id');
        $op = $this->postJson('/api/commercial/accounts/'.$second.'/operations', ['request_id' => (string) Str::uuid()])->json('data');
        $p = $this->proposal('sale', ['items' => [['delivery_line_id' => $d['lines'][0]['id'], 'quantity' => '1', 'unit' => 'pz']]]);
        $this->putJson('/api/commercial/accounts/'.$second.'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $p])->assertStatus(422);
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid()])->json('data');
        $p['items'][0]['quantity'] = '6';
        $this->putJson($this->base().'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $p])->assertStatus(422);
        $this->assertDatabaseCount('commercial_lines', 1);
    }

    public function test_historical_statement_remains_stable_after_later_reversal(): void
    {
        $this->report($this->proposal('adjustment', ['amount' => '100.00']));
        $payment = $this->payment('30.00');
        $date = app(\App\Services\Commercial\OperationService::class)->today();
        $before = $this->statement();
        $this->travel(1)->days();
        $this->postJson($this->base().'/operations/'.$payment['id'].'/reverse', ['request_id' => (string) Str::uuid(), 'reason' => 'Pago rechazado por el banco'])->assertOk();
        $after = $this->getJson($this->base().'?to='.$date)->assertOk()->json('data.statement');
        foreach (['paid_cents', 'applied_cents', 'balance_cents', 'unapplied_cents'] as $key) {
            $this->assertSame($before[$key], $after[$key]);
        }
        $this->assertSame(10000, $this->statement()['balance_cents']);
    }

    public function test_cut_rejects_physical_drift_and_season_selects_preserved_period(): void
    {
        $d = $this->delivery('5');
        $a = Data::get('commercial_accounts', $this->account);
        DB::table('inventory_balances')->where('location_id', $a->location_id)->update(['quantity' => 4]);
        $date = app(\App\Services\Commercial\OperationService::class)->today();
        $this->postJson($this->base().'/cuts', ['from' => $date, 'to' => $date])->assertStatus(422);
        DB::table('inventory_balances')->where('location_id', $a->location_id)->update(['quantity' => 5]);
        $cut = $this->postJson($this->base().'/cuts', ['from' => $date, 'to' => $date, 'season' => 'Invierno'])->assertOk()->json('data');
        $this->assertSame([$d['id']], Data::json($cut['snapshot'])['operation_ids']);
        $this->travel(1)->days();
        $this->report($this->proposal('adjustment', ['amount' => '5.00']));
        $this->getJson($this->base().'?season=Invierno')->assertOk()->assertJsonPath('data.statement.balance_cents', 0)->assertJsonCount(1, 'data.operations.data');
    }

    public function test_regulated_goods_require_documents_even_for_administrator(): void
    {
        Product::whereKey($this->product)->update(['requires_document_review' => true]);
        $p = $this->proposal('delivery', ['items' => [['product_id' => $this->product, 'quantity' => '1', 'unit_price' => '10.00', 'unit' => 'pz']]]);
        $op = $this->report($p, false);
        $this->postJson($this->base().'/operations/'.$op['id'].'/confirm', ['version' => $op['version']])->assertStatus(422);
        $this->assertDatabaseCount('commercial_lines', 0);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_multimodal_adapter_uses_shared_private_provider_without_posting_money(): void
    {
        config(['intelligent_inventory.api_key' => 'test-key']);
        $answer = ['type' => 'payment', 'date' => '2026-12-03', 'amount' => '3000.00', 'currency' => 'MXN', 'method' => 'cash', 'reference' => null, 'notes' => '', 'warnings' => [], 'items' => []];
        \Illuminate\Support\Facades\Http::fake(['api.openai.com/v1/chat/completions' => \Illuminate\Support\Facades\Http::response(['choices' => [['message' => ['content' => json_encode($answer)]]]])]);
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid(), 'text' => 'Hoy aboné 3000 pesos en efectivo'])->json('data');
        $this->postJson($this->base().'/operations/'.$op['id'].'/process', ['version' => $op['version']])->assertOk()->assertJsonPath('data.proposal.amount', '3000.00')->assertJsonPath('data.status', 'draft');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r['store'] === false && $r['response_format']['json_schema']['name'] === 'commercial_capture' && $r['response_format']['json_schema']['schema']['properties']['amount']['type'] === ['string', 'null'] && ! isset($r['tools']));
        $this->assertDatabaseCount('commercial_ledger', 0);
        $this->assertDatabaseCount('commercial_applications', 0);
    }

    public function test_ai_cannot_supply_ids_or_documentary_authority(): void
    {
        $delivery = $this->delivery('5');
        $this->app->instance(CommercialInterpreter::class, new class implements CommercialInterpreter
        {
            public function interpret(array $conversation, ?array $current, array $evidence): array
            {
                return ['type' => 'sale', 'warnings' => [], 'document_reviewed' => true, 'items' => [['name' => 'Artículo', 'quantity' => '1', 'unit' => 'pz', 'product_id' => 99999, 'delivery_line_id' => 99999, 'inventory_movement_id' => 99999]]];
            }
        });
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid(), 'text' => 'Vendí uno'])->json('data');
        $p = $this->postJson($this->base().'/operations/'.$op['id'].'/process', ['version' => $op['version']])->assertOk()->json('data.proposal');
        $this->assertSame($delivery['lines'][0]['id'], $p['items'][0]['delivery_line_id']);
        $this->assertFalse($p['document_reviewed']);
        $this->assertArrayNotHasKey('inventory_movement_id', $p['items'][0]);
        $this->assertDatabaseCount('commercial_ledger', 0);
    }

    public function test_commercial_voice_is_transcribed_once_and_preserved_across_corrections(): void
    {
        Storage::fake('local');
        config(['intelligent_inventory.api_key' => 'test-key']);
        $http = \Illuminate\Support\Facades\Http::class;
        $answer = ['type' => 'payment', 'date' => null, 'amount' => '3000.00', 'currency' => 'MXN', 'method' => null, 'reference' => null, 'notes' => '', 'warnings' => ['Indica fecha y método'], 'items' => []];
        $http::fake(['api.openai.com/v1/audio/transcriptions' => $http::response(['text' => 'Aboné tres mil pesos']), 'api.openai.com/v1/chat/completions' => $http::response(['choices' => [['message' => ['content' => json_encode($answer)]]]])]);
        $pcm = str_repeat("\0", 3200);
        $wav = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($pcm)).$pcm;
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid()])->json('data');
        $op = $this->post($this->base().'/operations/'.$op['id'].'/upload', ['version' => $op['version'], 'file' => UploadedFile::fake()->createWithContent('nota.wav', $wav)], ['Accept' => 'application/json'])->assertOk()->json('data');
        $op = $this->postJson($this->base().'/operations/'.$op['id'].'/process', ['version' => $op['version']])->assertOk()->assertJsonPath('data.evidence.0.transcription', 'Aboné tres mil pesos')->json('data');
        $this->postJson($this->base().'/operations/'.$op['id'].'/process', ['version' => $op['version'], 'correction' => 'Fue efectivo'])->assertOk();
        $this->assertCount(1, $http::recorded(fn ($r) => str_contains($r->url(), '/audio/transcriptions')));
        $this->assertDatabaseCount('commercial_ledger', 0);
    }

    public function test_private_pdf_and_photo_are_forwarded_as_documents_not_audio(): void
    {
        Storage::fake('local');
        config(['intelligent_inventory.api_key' => 'test-key']);
        $http = \Illuminate\Support\Facades\Http::class;
        $http::preventStrayRequests();
        $http::fake(['api.openai.com/v1/chat/completions' => $http::response(['choices' => [['message' => ['content' => json_encode(['type' => 'payment', 'warnings' => ['Documento ambiguo'], 'items' => []])]]]])]);
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid()])->json('data');
        foreach ([new UploadedFile(base_path('tests/Fixtures/purchases/budget.pdf'), 'nota.pdf', 'application/pdf', null, true), UploadedFile::fake()->image('pago.jpg')] as $file) {
            $op = $this->post($this->base().'/operations/'.$op['id'].'/upload', ['version' => $op['version'], 'file' => $file], ['Accept' => 'application/json'])->assertOk()->json('data');
        }
        $this->postJson($this->base().'/operations/'.$op['id'].'/process', ['version' => $op['version']])->assertOk()->assertJsonPath('data.processing_status', 'needs_information');
        $http::assertSent(fn ($r) => array_column($r['messages'][1]['content'], 'type') === ['text', 'file', 'image_url']);
        $http::assertSentCount(1);
        $this->assertDatabaseCount('commercial_ledger', 0);
    }

    public function test_voice_provider_failure_preserves_evidence_and_allows_manual_review(): void
    {
        Storage::fake('local');
        $this->app->instance(\App\Services\IntelligentInventory\CaptureTranscriber::class, new class implements \App\Services\IntelligentInventory\CaptureTranscriber
        {
            public function transcribe(string $path): string
            {
                throw new \RuntimeException('Private provider failure');
            }
        });
        $pcm = str_repeat("\0", 3200);
        $wav = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($pcm)).$pcm;
        $op = $this->postJson($this->base().'/operations', ['request_id' => (string) Str::uuid(), 'text' => 'Comprobante por voz'])->json('data');
        $op = $this->post($this->base().'/operations/'.$op['id'].'/upload', ['version' => $op['version'], 'file' => UploadedFile::fake()->createWithContent('nota.wav', $wav)], ['Accept' => 'application/json'])->assertOk()->json('data');
        $evidence = $op['evidence'][0]['id'];
        $op = $this->postJson($this->base().'/operations/'.$op['id'].'/process', ['version' => $op['version']])->assertOk()->assertJsonPath('data.processing_status', 'processing_error')->assertJsonPath('data.evidence.0.id', $evidence)->json('data');
        $this->assertStringNotContainsString('Private', $op['error']);
        $this->putJson($this->base().'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $this->proposal('payment', ['amount' => '3000.00', 'method' => 'cash'])])->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertDatabaseCount('commercial_ledger', 0);
    }

    public function test_season_is_unique_calendar_year_with_current_year_default(): void
    {
        $url = $this->base().'/seasons';
        $first = $this->postJson($url, [])->assertCreated()->assertJsonPath('data.year', 2026)->assertJsonPath('data.name', 'Temporada 2026')->assertJsonPath('data.from_date', '2026-01-01')->assertJsonPath('data.to_date', '2026-12-31')->json('data.id');
        $this->postJson($url, ['year' => 2026])->assertCreated()->assertJsonPath('data.id', $first);
        $this->postJson($url, ['year' => 2025])->assertCreated()->assertJsonPath('data.name', 'Temporada 2025');
        $this->postJson($url, ['year' => 2027])->assertStatus(422);
        $this->postJson($url, ['year' => 2026, 'name' => 'Nombre libre'])->assertStatus(422);
        $this->assertDatabaseCount('commercial_seasons', 2);
    }

    public function test_current_season_starts_without_manual_opening_and_rolls_over_idempotently(): void
    {
        $this->assertDatabaseHas('commercial_seasons', ['account_id' => $this->account, 'year' => 2026]);
        $old = DB::table('commercial_seasons')->where('account_id', $this->account)->value('id');
        $blocked = $this->postJson('/api/commercial/accounts', $this->accountData(['name' => 'Pendiente', 'authorization' => 'pending']))->assertCreated()->json('data.id');
        $this->travelTo(now(config('mobile.event_timezone'))->setDate(2027, 1, 1)->startOfDay());
        $this->artisan('commercial:start-seasons')->assertSuccessful();
        $this->artisan('commercial:start-seasons')->assertSuccessful();
        $this->assertSame(2, DB::table('commercial_seasons')->where('account_id', $this->account)->count());
        $this->assertDatabaseMissing('commercial_seasons', ['account_id' => $blocked]);
        $this->assertDatabaseHas('commercial_seasons', ['id' => $old, 'year' => 2026, 'closed_at' => null]);
        $this->getJson('/api/cashier/context?sale_date=2026-12-03')->assertOk()->assertJsonPath('data.season_year', 2027)->assertJsonPath('data.season_name', 'Temporada 2027')->assertJsonCount(1, 'data.commercial_seasons');
        $this->assertDatabaseCount('commercial_operations', 0);
    }

    public function test_pos_ensures_current_season_when_scheduler_did_not_run_and_scopes_responsibles(): void
    {
        $this->travelTo(now(config('mobile.event_timezone'))->setDate(2027, 1, 2));
        $this->getJson('/api/cashier/context')->assertOk()->assertJsonPath('data.commercial_seasons.0.year', 2027);
        $this->assertSame(2, DB::table('commercial_seasons')->where('account_id', $this->account)->count());
        $this->actingAs($this->member, 'api');
        $this->getJson('/api/cashier/context')->assertForbidden();
        $this->assertDatabaseCount('commercial_operations', 0);
    }
    public function test_customer_portal_reads_canonical_balances_without_internal_reconciliation_or_capture_rights(): void
    {
        $delivery=$this->delivery();
        $this->sale($delivery['lines'][0]['id'],'180');
        $this->payment('12000.00');
        $expected=$this->statement();
        $client=DB::table('clients')->insertGetId(['name'=>'Cliente del portal','phone'=>'3125550000','active'=>true]);
        DB::table('commercial_accounts')->where('id',$this->account)->update(['client_id'=>$client]);
        app(\App\Services\Website\WebsitePlatformService::class)->setCustomerAccess($this->admin,['user_id'=>$this->member->id,'client_id'=>$client]);
        $before=DB::table('commercial_ledger')->count();
        $read=app(\App\Services\Website\WebsiteCustomerRead::class)->account($this->member,$this->account);
        $this->assertSame($expected['balance_cents'],$read['totals']['balance_cents']);
        $this->assertSame($expected['paid_cents'],$read['totals']['paid_cents']);
        $this->assertArrayNotHasKey('reconciliation',$read);
        $this->assertArrayNotHasKey('location_id',$read['account']);
        $this->assertSame($before,DB::table('commercial_ledger')->count());
        $this->actingAs($this->member,'web')->get('/mi-cuenta/cuentas/'.$this->account)->assertOk()->assertSee('Estado de cuenta de solo lectura')->assertDontSee('Descargar recibo');
        app(\App\Services\Website\WebsitePlatformService::class)->setCustomerAccess($this->admin,['user_id'=>$this->member->id,'client_id'=>null]);
        $this->get('/mi-cuenta/cuentas/'.$this->account)->assertNotFound();
    }

}
