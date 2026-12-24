<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Cashier\PosAccess;
use App\Services\Cashier\PosAuthorizationService;
use App\Services\Inventory\InventoryData;
use Database\Seeders\MissingRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosScopedAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $root;

    private User $carlos;

    private User $reviewer;

    private int $matriz;

    private int $branch;

    private int $foreign;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MissingRolesSeeder::class);
        $this->root = User::factory()->create(['phone' => '3125555000', 'role_id' => Role::where('name', 'root')->value('id')]);
        $this->carlos = User::factory()->create(['phone' => '3125555001', 'role_id' => Role::where('name', 'cashier')->value('id'), 'authorization_version' => 2]);
        $this->reviewer = User::factory()->create(['phone' => '3125555002', 'role_id' => Role::where('name', 'general_admin')->value('id'), 'authorization_version' => 2]);
        $this->matriz = InventoryData::insert('inventory_locations', ['name' => 'Matriz ficticia', 'code' => 'F5-M', 'type' => 'warehouse']);
        $this->branch = InventoryData::insert('inventory_locations', ['name' => 'Sucursal ficticia 2', 'code' => 'F5-S2', 'type' => 'stand']);
        $this->foreign = InventoryData::insert('inventory_locations', ['name' => 'Sucursal ajena', 'code' => 'F5-S3', 'type' => 'stand']);
        $this->grant($this->carlos, 'cashier', $this->matriz);
        $this->grant($this->carlos, 'cashier', $this->branch);
        $this->grant($this->carlos, 'branch_manager', $this->matriz);
        $this->grant($this->carlos, 'sales.discounts.apply', $this->matriz, ['discount_bps' => 2000]);
        $this->grant($this->reviewer, 'general_admin', null);
        $role = DB::table('product_roles')->insertGetId(['name' => 'Mercancía']);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Artículo ficticio', 'description' => 'Fixture fase 5', 'unit' => 'pza', 'sku' => 'F5-001', 'sale_price' => '100.00', 'product_role_id' => $role, 'is_sellable' => true, 'tracks_inventory' => false, 'requires_document_review' => false, 'purchase_cost' => '77.33'])->save();
        $this->actingAs($this->carlos, 'api');
    }

    private function grant(User $user, string $key, ?int $location, array $limits = []): void
    {
        $role = Role::where('canonical_key', $key)->first();
        DB::table('authorization_'.($role ? 'role' : 'permission').'_assignments')->insert([
            'user_id' => $user->id, ...($role ? ['role_id' => $role->id] : ['permission' => $key]),
            'scope_type' => $location ? 'sale_location' : 'global', 'scope_id' => $location,
            'limits' => json_encode($limits), 'granted_by' => $this->root->id, 'reason' => 'Concesión ficticia fase 5', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('0', 64),
        ]);
    }

    private function draft(string $discount = '0', ?int $location = null): array
    {
        $location ??= $this->matriz;
        $draft = $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid(), 'location_id' => $location])->assertCreated()->json('data');

        return $this->putJson('/api/cashier/drafts/'.$draft['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $draft['revision'], 'date' => now()->toDateString(), 'location_id' => $location, 'client_name' => 'Cliente sintético',
            'discounts' => $discount === '0' ? (object) [] : ['total' => [['type' => 'percent', 'value' => $discount]]],
            'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->product->id, 'price_tier' => 'unit', 'captured_name' => 'Artículo', 'quantity' => '1', 'unit_price' => '100.00', 'reference_price' => '100.00', 'price_state' => 'registered']]])->assertOk()->json('data');
    }

    private function openShift(): array
    {
        $register = $this->actingAs($this->root, 'api')->postJson('/api/cashier/registers', ['location_id' => $this->matriz, 'name' => 'Caja 1'])->assertOk()->json('data');

        return $this->actingAs($this->carlos, 'api')->postJson('/api/cashier/shifts', ['uuid' => (string) Str::uuid(), 'register_id' => $register['id'], 'opening_cents' => 5000])->assertOk()->json('data');
    }

    public function test_cashier_can_sell_without_stock_exception_grant_or_physical_confirmation(): void
    {
        $this->openShift();
        $this->product->forceFill(['tracks_inventory' => true])->save();
        $this->assertFalse(app(PosAccess::class)->allows($this->carlos, 'sales.stock.exception'));
        $draft = $this->draft();
        $this->assertTrue($draft['can_confirm']);
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', [
            'revision' => $draft['revision'], 'date' => now()->toDateString(),
            'cash_received_cents' => 10000, 'expected_total_cents' => 10000,
        ])->assertOk()->assertJsonPath('data.receipt.amount_cents', 10000)
            ->assertJsonPath('data.receipt.physical_stock_confirmed', false);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $this->product->id, 'quantity' => 1, 'status' => 'pending']);
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $this->product->id]);
    }

    public function test_carlos_uses_two_branches_but_only_his_complete_grant_authorizes_a_discount(): void
    {
        $this->getJson('/api/cashier/context?location_id='.$this->matriz)->assertOk()->assertDontSee('77.33');
        $this->getJson('/api/cashier/context?location_id='.$this->branch)->assertOk();
        $this->getJson('/api/cashier/context?location_id='.$this->foreign)->assertForbidden();
        $access = app(PosAccess::class);
        foreach ([1999, 2000] as $bps) {
            $this->assertTrue($access->limited($this->carlos, 'sales.discounts.apply', $this->matriz, ['discount_bps' => $bps, 'discount_cents' => 2000]));
        }
        $this->assertFalse($access->limited($this->carlos, 'sales.discounts.apply', $this->matriz, ['discount_bps' => 2001, 'discount_cents' => 2001]));
        $this->assertFalse($access->limited($this->carlos, 'sales.discounts.apply', $this->branch, ['discount_bps' => 1000, 'discount_cents' => 1000]));
        $contract = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertNotContains('sales.record_own', $contract['permissions']);
        $this->assertContains('cashier', array_column(collect($contract['contexts'])->firstWhere('id', 'global')['modules'], 'id'));
        $this->actingAs($this->carlos, 'web')->get('/cashier')->assertOk()->assertSee('Punto de venta');
    }

    public function test_cart_survives_missing_authorization_and_self_review_is_denied(): void
    {
        $draft = $this->draft('21');
        $this->assertFalse($draft['can_confirm']);
        $this->assertSame('sales.discounts.authorize', $draft['required_authorizations'][0]['permission']);
        $request = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/authorizations', ['uuid' => (string) Str::uuid(), 'permission' => 'sales.discounts.authorize', 'reason' => 'Descuento especial solicitado'])->assertOk()->json('data');
        $this->postJson('/api/cashier/authorizations/'.$request['id'], ['decision' => 'approve', 'reason' => 'No debe aprobarse a sí mismo'])->assertForbidden();
        $this->actingAs($this->reviewer, 'api')->postJson('/api/cashier/authorizations/'.$request['id'], ['decision' => 'approve', 'reason' => 'Autorización independiente'])->assertOk();
        $this->actingAs($this->carlos, 'api')->getJson('/api/cashier/drafts/'.$draft['uuid'])->assertOk()->assertJsonPath('data.can_confirm', true);
        DB::table('pos_drafts')->where('uuid', $draft['uuid'])->update(['status' => 'suspended', 'revision' => $draft['revision'] + 1]);
        $this->getJson('/api/cashier/drafts/'.$draft['uuid'])->assertOk()->assertJsonPath('data.can_confirm', true);
        DB::table('authorization_role_assignments')->where('user_id', $this->reviewer->id)->update(['revoked_at' => now()]);
        $this->getJson('/api/cashier/drafts/'.$draft['uuid'])->assertOk()->assertJsonPath('data.can_confirm', false)->assertJsonCount(1, 'data.items');
    }

    public function test_changed_cart_invalidates_approval_and_mixed_modes_require_both_permissions(): void
    {
        $draft = $this->draft('25');
        $request = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/authorizations', ['uuid' => (string) Str::uuid(), 'permission' => 'sales.discounts.authorize', 'reason' => 'Solicitud para matriz'])->assertOk()->json('data');
        DB::table('pos_draft_items')->where('draft_id', DB::table('pos_drafts')->where('uuid', $draft['uuid'])->value('id'))->update(['quantity' => '2']);
        $this->actingAs($this->reviewer, 'api')->postJson('/api/cashier/authorizations/'.$request['id'], ['decision' => 'approve', 'reason' => 'La venta ya cambió'])->assertConflict();
        $saved = DB::table('pos_drafts')->where('uuid', $draft['uuid'])->first();
        $saved->sale_mode = 'mixed';
        $saved->mode_amounts = json_encode(['cash' => '30', 'credit' => '30', 'consignment' => '40']);
        $needs = app(PosAuthorizationService::class)->requirements($this->carlos, $saved, [], ['gross_cents' => 10000, 'discount_cents' => 0]);
        $this->assertContains('sales.credit', array_column($needs, 'permission'));
        $this->assertContains('sales.consignment', array_column($needs, 'permission'));
    }

    public function test_shift_ownership_cut_and_export_are_scoped_and_collections_are_not_duplicated(): void
    {
        $shift = $this->openShift();
        $draft = $this->draft();
        $body = ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 12000, 'expected_total_cents' => 10000, 'physical_stock_confirmed' => true];
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertOk();
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', $body)->assertOk();
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseCount('pos_shift_documents', 1);
        $this->actingAs($this->reviewer, 'api')->postJson('/api/cashier/shifts/'.$shift['id'].'/close', ['counted_cents' => 15000])->assertForbidden();
        $this->actingAs($this->carlos, 'api')->postJson('/api/cashier/shifts/'.$shift['id'].'/close', ['counted_cents' => 15000])->assertOk()->assertJsonPath('data.expected_cents', 15000)->assertJsonPath('data.difference_cents', 0);
        $this->postJson('/api/cashier/shifts/'.$shift['id'].'/review', ['action' => 'validate', 'reason' => 'Mi propio corte'])->assertForbidden();
        $this->getJson('/api/cashier/shifts/export?location_id='.$this->matriz)->assertForbidden();
        $this->actingAs($this->reviewer, 'api')->postJson('/api/cashier/shifts/'.$shift['id'].'/review', ['action' => 'validate', 'reason' => 'Corte revisado independientemente'])->assertOk()->assertJsonPath('data.status', 'validated');
        $this->get('/api/cashier/shifts/export?location_id='.$this->matriz)->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_a_sale_without_own_open_shift_rolls_back_and_never_erases_the_cart(): void
    {
        $draft = $this->draft();
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 10000, 'expected_total_cents' => 10000, 'physical_stock_confirmed' => true])->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
        $this->getJson('/api/cashier/drafts/'.$draft['uuid'])->assertOk()->assertJsonCount(1, 'data.items');
    }

    public function test_public_customer_creation_cannot_edit_existing_clients_or_assign_preferential_types(): void
    {
        $type = DB::table('client_types')->insertGetId(['name' => 'Público general', 'description' => 'Tarifa pública de prueba']);
        $preferred = DB::table('client_types')->insertGetId(['name' => 'Mayoreo', 'description' => 'Tarifa preferencial de prueba']);
        $payload = ['request_id' => (string) Str::uuid(), 'name' => 'Cliente sintético', 'phone' => '3125555999', 'client_type_id' => $preferred, 'active' => true, 'location_id' => $this->matriz];
        $this->postJson('/api/cashier/customers', $payload)->assertForbidden();
        $payload['client_type_id'] = $type;
        $this->postJson('/api/cashier/customers', $payload)->assertOk();
        $id = DB::table('clients')->where('phone', '3125555999')->value('id');
        $this->putJson('/api/cashier/customers/'.$id, $payload)->assertForbidden();
        $this->assertDatabaseHas('clients', ['id' => $id, 'client_type_id' => $type]);
    }

    public function test_projection_never_exposes_costs_profit_or_payroll_to_a_cashier(): void
    {
        $request = \Illuminate\Http\Request::create('/api/cashier/context');
        $request->setUserResolver(fn () => $this->carlos);
        $data = ['data' => ['products' => [['name' => 'Artículo', 'unit_price' => '100', 'purchase_cost' => '77.33', 'cost_cents' => 7733, 'profit_cents' => 2267, 'margin_percent' => 22]], 'employee' => ['salary' => '500']]];
        $response = app(\App\Http\Middleware\PosProjection::class)->handle($request, fn () => response()->json($data));
        $visible = $response->getData(true)['data'];
        $this->assertSame(['name' => 'Artículo', 'unit_price' => '100'], $visible['products'][0]);
        $this->assertArrayNotHasKey('salary', $visible['employee']);
        $request->setUserResolver(fn () => $this->reviewer);
        $response = app(\App\Http\Middleware\PosProjection::class)->handle($request, fn () => response()->json($data));
        $this->assertSame('77.33', $response->getData(true)['data']['products'][0]['purchase_cost']);
    }

    public function test_selected_branch_and_revocation_apply_to_the_next_call_even_for_multirole_users(): void
    {
        $this->withHeader('X-Access-Context', 'sale_location:'.$this->matriz)->getJson('/api/cashier/context?location_id='.$this->branch)->assertForbidden();
        $this->flushHeaders();
        DB::table('authorization_role_assignments')->where('user_id', $this->carlos->id)->where('scope_id', $this->branch)->update(['revoked_at' => now()]);
        $this->getJson('/api/cashier/context?location_id='.$this->branch)->assertForbidden();
        $this->getJson('/api/cashier/context?location_id='.$this->matriz)->assertOk();
    }

    public function test_cost_permission_denial_is_not_bypassed_by_product_management_or_purchase_view(): void
    {
        $this->actingAs($this->reviewer, 'api')->getJson('/api/products/'.$this->product->id)->assertOk()->assertSee('77.33');
        DB::table('user_permission_denials')->insert(['user_id' => $this->reviewer->id, 'permission' => 'finance.costs.view']);
        $this->getJson('/api/products/'.$this->product->id)->assertOk()->assertDontSee('77.33');
        $this->getJson('/api/products')->assertOk()->assertDontSee('77.33');
    }

    public function test_receipt_identifies_the_independent_discount_reviewer_instead_of_the_seller(): void
    {
        $this->openShift();
        $draft = $this->draft('21');
        $request = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/authorizations', ['uuid' => (string) Str::uuid(), 'permission' => 'sales.discounts.authorize', 'reason' => 'Descuento que requiere revisión'])->assertOk()->json('data');
        $this->actingAs($this->reviewer, 'api')->postJson('/api/cashier/authorizations/'.$request['id'], ['decision' => 'approve', 'reason' => 'Descuento autorizado por otra persona'])->assertOk();
        $this->actingAs($this->carlos, 'api')->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 10000, 'expected_total_cents' => 7900, 'physical_stock_confirmed' => true])->assertOk()->assertJsonPath('data.receipt.discount_authorized_by', $this->reviewer->id)->assertJsonPath('data.receipt.received_by', $this->carlos->id);
    }

    public function test_branch_manager_reads_other_operators_only_in_the_branch_he_manages(): void
    {
        $payload = ['date' => now()->toDateString(), 'client_name' => 'Venta de otro operador', 'method' => 'cash', 'cash_received_cents' => 10000, 'physical_stock_confirmed' => true, 'items' => [['product_id' => $this->product->id, 'quantity' => '1']]];
        $this->actingAs($this->root, 'api');
        $matriz = $this->postJson('/api/cashier/sales', $payload + ['request_id' => (string) Str::uuid(), 'warehouse_location_id' => $this->matriz])->assertCreated()->json('data.sale.id');
        $otherBranch = $this->postJson('/api/cashier/sales', $payload + ['request_id' => (string) Str::uuid(), 'warehouse_location_id' => $this->branch])->assertCreated()->json('data.sale.id');
        $rows = $this->actingAs($this->carlos, 'api')->getJson('/api/cashier/sales')->assertOk()->json('data.sales.data');
        $this->assertContains($matriz, array_column($rows, 'id'));
        $this->assertNotContains($otherBranch, array_column($rows, 'id'));
        $this->getJson('/api/cashier/sales/'.$matriz)->assertOk();
        $this->getJson('/api/cashier/sales/'.$otherBranch)->assertNotFound();
    }

    public function test_a_saved_cart_approval_cannot_be_borrowed_by_a_direct_sale_with_different_contents(): void
    {
        $this->openShift();
        $draft = $this->draft();
        $draft = $this->putJson('/api/cashier/drafts/'.$draft['uuid'], ['request_id' => (string) Str::uuid(), 'revision' => $draft['revision'], 'date' => now()->toDateString(), 'location_id' => $this->matriz, 'client_name' => 'Cliente sintético', 'items' => [['line_uuid' => $draft['items'][0]['line_uuid'], 'product_id' => $this->product->id, 'price_tier' => 'unit', 'captured_name' => 'Artículo', 'quantity' => '1', 'unit_price' => '50.00', 'reference_price' => '100.00', 'price_state' => 'manual']]])->assertOk()->json('data');
        $authorization = $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/authorizations', ['uuid' => (string) Str::uuid(), 'permission' => 'sales.price.override', 'reason' => 'Precio especial únicamente para esta venta'])->assertOk()->json('data');
        $this->actingAs($this->reviewer, 'api')->postJson('/api/cashier/authorizations/'.$authorization['id'], ['decision' => 'approve', 'reason' => 'Se revisó este producto e importe'])->assertOk();
        $this->actingAs($this->carlos, 'api')->postJson('/api/cashier/sales', ['request_id' => $draft['uuid'], 'date' => now()->toDateString(), 'client_name' => 'Otra operación', 'warehouse_location_id' => $this->matriz, 'method' => 'cash', 'cash_received_cents' => 10000, 'physical_stock_confirmed' => true, 'items' => [['product_id' => $this->product->id, 'quantity' => '2', 'price_override' => true, 'entered_price' => '50.00', 'expected_unit_price' => '100.00']]])->assertForbidden();
        $this->assertDatabaseCount('sales', 0);
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 5000, 'expected_total_cents' => 5000, 'physical_stock_confirmed' => true])->assertOk();
        $this->assertEquals(100, $this->product->fresh()->sale_price);
    }
    public function test_ready_account_can_be_charged_by_an_authorized_cashier_and_original_seller_can_read_receipt(): void
    {
        config(['pos.accounts.enabled'=>true]);
        $device=(string) Str::uuid();$this->withHeader('X-POS-Device',$device);
        $a=$this->postJson('/api/cashier/accounts',['request_id'=>(string)Str::uuid(),'uuid'=>(string)Str::uuid(),'location_id'=>$this->matriz])->assertOk()->json('data');
        $a=$this->putJson('/api/cashier/accounts/'.$a['uuid'],['request_id'=>(string)Str::uuid(),'revision'=>$a['revision'],'date'=>now()->toDateString(),'location_id'=>$this->matriz,'client_name'=>'Cliente de cuenta','items'=>[['line_uuid'=>(string)Str::uuid(),'product_id'=>$this->product->id,'price_tier'=>'unit','captured_name'=>'Artículo','quantity'=>'1','unit_price'=>'100.00','reference_price'=>'100.00','price_state'=>'registered']]])->assertOk()->json('data');
        $a=$this->postJson('/api/cashier/accounts/'.$a['uuid'].'/ready',['request_id'=>(string)Str::uuid(),'revision'=>$a['revision']])->assertOk()->json('data');
        $second=User::factory()->create(['phone'=>'3125555997','role_id'=>Role::where('canonical_key','cashier')->value('id'),'authorization_version'=>2]);$this->grant($second,'cashier',$this->matriz);
        $register=$this->actingAs($this->root,'api')->postJson('/api/cashier/registers',['location_id'=>$this->matriz,'name'=>'Segunda caja de cuentas'])->assertOk()->json('data');
        $this->actingAs($second,'api')->postJson('/api/cashier/shifts',['uuid'=>(string)Str::uuid(),'register_id'=>$register['id'],'opening_cents'=>0])->assertOk();
        $this->getJson('/api/cashier/accounts?scope=authorized&state=READY_FOR_CHECKOUT')->assertOk()->assertJsonPath('data.total',1);
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertOk();
        $sale=$this->postJson('/api/cashier/drafts/'.$a['uuid'].'/confirm',['revision'=>$a['revision'],'date'=>now()->toDateString(),'cash_received_cents'=>10000,'expected_total_cents'=>10000,'physical_stock_confirmed'=>true])->assertOk()->json('data');
        $this->actingAs($this->carlos,'api')->getJson('/api/cashier/sales/'.$sale['sale']['id'])->assertOk();
        $this->getJson('/api/cashier/accounts/'.$a['uuid'])->assertJsonPath('data.account.state','COMPLETED');
        $foreign=User::factory()->create(['phone'=>'3125555998','role_id'=>$second->role_id,'authorization_version'=>2]);$this->grant($foreign,'cashier',$this->foreign);
        $this->actingAs($foreign,'api')->getJson('/api/cashier/accounts/'.$a['uuid'])->assertNotFound();
        $this->getJson('/api/cashier/accounts?scope=authorized')->assertOk()->assertJsonPath('data.total',0);
    }

}
