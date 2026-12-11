<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Products\ProductCatalogGrouping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashierResolutionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $location;

    private Product $priced;

    private Product $missing;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3120000000']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin, 'api');
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Punto autorizado', 'code' => 'RESOLVE', 'type' => 'warehouse']);
        $this->priced = $this->product('P1', '10.00');
        $this->missing = $this->product('P2', '0.00');
        app(InventoryMovementService::class)->record($this->priced->id, 3, null, $this->location, 'adjustment_in', $this->admin->id, 'Saldo real de la prueba');
    }

    private function product(string $sku, string $price): Product
    {
        $p = new Product;
        $p->forceFill(['name' => 'Producto '.$sku, 'description' => '', 'sku' => $sku, 'unit' => 'caja', 'product_role_id' => 1, 'requires_document_review' => false, 'is_sellable' => true, 'tracks_inventory' => true, 'sale_price' => $price])->save();

        return $p;
    }

    private function sale(Product $p, array $line = []): array
    {
        return ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [array_replace(['product_id' => $p->id, 'quantity' => '5'], $line)]];
    }

    private function price(Product $p, array $extra = []): array
    {
        return array_replace(['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'product_id' => $p->id, 'price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => '7.50'], $extra);
    }

    private function grouped(): int
    {
        $items = [];
        foreach ([$this->priced, $this->missing] as $p) {
            InventoryData::insert('product_csv_variants', ['product_id' => $p->id, 'reference' => $p->sku, 'handle' => 'grouped', 'base_name' => 'Producto', 'sold_by_weight' => false, 'options' => [['name' => 'Presentación', 'value' => $p->sku]], 'barcode' => 'BAR-'.$p->sku, 'position' => $p->id]);
            $items[] = ['handle' => 'grouped', 'base_name' => 'Producto', 'ref' => $p->sku, 'options' => [['name' => 'Presentación', 'value' => $p->sku]]];
        }
        app(ProductCatalogGrouping::class)->attach($items, [$this->priced->sku => $this->priced->id, $this->missing->sku => $this->missing->id]);

        return DB::table('product_presentations')->where('inventory_product_id', $this->missing->id)->value('id');
    }

    public function test_existing_products_can_be_sold_without_manually_changing_documentary_flags(): void
    {
        $this->priced->forceFill(['requires_document_review' => true])->save();
        $this->grouped();
        $cards = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->json('data.products.data');
        $option = collect($cards[0]['price_options'])->firstWhere('product_id', $this->priced->id);
        $this->assertTrue($option['can_sell']);
        $this->assertSame([], $option['sale_blockers']);
        $this->assertArrayNotHasKey('requires_document_review', $option);
        $this->postJson('/api/cashier/sales', $this->sale($this->priced))->assertCreated();
        $this->assertDatabaseHas('products', ['id' => $this->priced->id, 'requires_document_review' => true]);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $this->priced->id, 'quantity' => 2, 'status' => 'pending']);
    }

    public function test_creating_an_active_presentation_is_enough_to_sell_it_without_classification_permission(): void
    {
        $this->priced->forceFill(['requires_document_review' => true])->save();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'inventory.capture.regulated']);
        $data = $this->postJson('/api/products/'.$this->priced->id.'/presentations', ['name' => 'c/25', 'sku' => 'NEW-25', 'price' => '95.00', 'unit' => 'c/25', 'is_active' => true])->assertOk()->json();
        $presentation = collect($data['presentations'])->firstWhere('sku', 'NEW-25');
        $product = Product::findOrFail($presentation['inventory_product_id']);
        $this->assertTrue((bool) $product->requires_document_review);
        $cards = $this->getJson('/api/cashier/context?location_id='.$this->location.'&q=NEW-25')->assertOk()->json('data.products.data');
        $this->assertTrue(collect($cards[0]['price_options'])->firstWhere('presentation_id', $presentation['id'])['can_sell']);
        $this->postJson('/api/cashier/sales', $this->sale($product, ['presentation_id' => $presentation['id'], 'quantity' => '1']))->assertCreated();
    }

    public function test_missing_price_can_be_saved_and_sold_without_documentary_review(): void
    {
        $this->missing->forceFill(['requires_document_review' => true])->save();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'inventory.capture.regulated']);
        $this->postJson('/api/cashier/prices', $this->price($this->missing))->assertOk();
        $this->postJson('/api/cashier/sales', $this->sale($this->missing, ['quantity' => '1']))->assertCreated();
        $this->assertDatabaseHas('products', ['id' => $this->missing->id, 'requires_document_review' => true]);
    }

    public function test_removing_manual_review_preserves_inactive_unsellable_and_individual_asset_restrictions(): void
    {
        $this->grouped();
        foreach ([['is_sellable' => false], ['tracks_individual_assets' => true], ['active' => false]] as $restriction) {
            $this->priced->forceFill(array_replace(['requires_document_review' => true, 'is_sellable' => true, 'tracks_individual_assets' => false, 'active' => true], $restriction));
            $this->priced->save();
            $this->postJson('/api/cashier/sales', $this->sale($this->priced, ['quantity' => '1']))->assertUnprocessable();
        }
        $this->priced->forceFill(['active' => true])->save();
        DB::table('product_presentations')->where('inventory_product_id', $this->priced->id)->update(['is_active' => false]);
        $this->postJson('/api/cashier/sales', $this->sale($this->priced, ['quantity' => '1']))->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_cash_payment_validates_received_amount_and_retries_the_same_receipt(): void
    {
        $body = $this->sale($this->priced, ['quantity' => '2']);
        $body['cash_received_cents'] = 1999;
        $this->postJson('/api/cashier/sales', $body)->assertUnprocessable()->assertJsonPath('code', 'CASH_INSUFFICIENT');
        $this->assertDatabaseCount('sales', 0);
        $body['request_id'] = (string) Str::uuid();
        $body['cash_received_cents'] = 5000;
        $response = $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt.cash_received_cents', 5000)->assertJsonPath('data.receipt.change_cents', 3000);
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt', $response->json('data.receipt'));
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
    }

    public function test_category_filter_and_category_name_search_keep_authorized_products(): void
    {
        $category = InventoryData::insert('categories', ['name' => 'Categoría de búsqueda', 'code' => 'SEARCH']);
        $this->priced->forceFill(['category_id' => $category])->save();
        $this->getJson('/api/cashier/context?location_id='.$this->location.'&category_id='.$category)->assertOk()->assertJsonCount(1, 'data.products.data')->assertJsonPath('data.products.data.0.id', $this->priced->id);
        $this->getJson('/api/cashier/context?location_id='.$this->location.'&q='.urlencode('Categoría de búsqueda'))->assertOk()->assertJsonCount(1, 'data.products.data');
        $this->getJson('/api/cashier/context?category_id=9999999')->assertUnprocessable();
    }

    public function test_catalog_includes_missing_price_missing_balance_and_every_price_tier(): void
    {
        $data = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->assertJsonCount(2, 'data.products.data')->json('data');
        $card = collect($data['products']['data'])->firstWhere('id', $this->missing->id);
        $offer = $card['price_options'][0];
        $this->assertTrue($card['can_sell']);
        $this->assertCount(4, $card['price_options']);
        $this->assertTrue($offer['requires_price']);
        $this->assertFalse($offer['inventory_registered']);
        $this->assertEquals(0, $offer['available_units']);
        $this->assertTrue($data['can_save_prices']);
        $this->assertTrue($data['can_request_stock']);
    }

    public function test_insufficient_stock_is_reconciled_without_fictitious_entries(): void
    {
        $this->postJson('/api/cashier/sales', $this->sale($this->priced))->assertCreated()->assertJsonPath('data.receipt.amount_cents', 5000);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->priced->id, 'quantity' => 0]);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $this->priced->id, 'quantity' => 2, 'status' => 'pending']);
        $this->assertSame(1, DB::table('inventory_movements')->where('movement_type', 'adjustment_in')->count());
    }

    public function test_manual_price_without_stock_changes_only_sale_and_audits_exact_context(): void
    {
        $data = $this->postJson('/api/cashier/sales', $this->sale($this->missing, ['entered_price' => '7.50']))->assertCreated()->assertJsonPath('data.receipt.amount_cents', 3750)->json('data');
        $this->assertEquals(0, $this->missing->fresh()->sale_price);
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $this->missing->id]);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $this->missing->id, 'quantity' => 5]);
        $audit = DB::table('inventory_audits')->where('action', 'pos_price_entered')->first();
        $v = json_decode($audit->new_values, true);
        $this->assertSame($data['sale']['id'], $v['sale_id']);
        $this->assertSame($this->location, $v['location_id']);
        $this->assertSame('0.00', $v['previous_price']);
        $this->assertSame('sale_only', $v['type']);
    }

    public function test_unresolved_price_is_rejected_but_explicit_zero_requires_authorization(): void
    {
        $this->postJson('/api/cashier/sales', $this->sale($this->missing))->assertUnprocessable();
        $this->postJson('/api/cashier/sales', $this->sale($this->missing, ['entered_price' => '0.00']))->assertCreated()->assertJsonPath('data.receipt.amount_cents', 0);
        $this->postJson('/api/cashier/sales', $this->sale($this->priced, ['price_pending' => true]))->assertUnprocessable();
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_saving_a_specific_presentation_is_idempotent_and_leaves_siblings_and_stock_intact(): void
    {
        $id = $this->grouped();
        $payload = $this->price($this->missing, ['presentation_id' => $id]);
        $before = DB::table('inventory_movements')->count();
        $this->postJson('/api/cashier/prices', $payload)->assertOk();
        $this->postJson('/api/cashier/prices', $payload)->assertOk();
        $this->assertDatabaseHas('product_presentations', ['id' => $id, 'price' => 7.50]);
        $this->assertEquals(10, $this->priced->fresh()->sale_price);
        $this->assertEquals(7.50, $this->missing->fresh()->sale_price);
        $this->assertDatabaseCount('products', 2);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'pos_catalog_price_saved')->count());
    }

    public function test_saving_one_legacy_tariff_does_not_change_other_prices(): void
    {
        $this->postJson('/api/cashier/prices', $this->price($this->priced, ['price_tier' => 'package']))->assertOk();
        $p = $this->priced->fresh();
        $this->assertEquals(10, $p->sale_price);
        $this->assertEquals(7.50, $p->price_package);
        $this->assertNull($p->price_distributor);
    }

    public function test_catalog_updates_reject_stale_prices_and_wrong_presentation_ownership(): void
    {
        $id = $this->grouped();
        $this->postJson('/api/cashier/prices', $this->price($this->priced, ['presentation_id' => $id]))->assertUnprocessable();
        $this->postJson('/api/cashier/prices', $this->price($this->priced, ['expected_price' => '9.00']))->assertUnprocessable();
        $this->assertEquals(10, $this->priced->fresh()->sale_price);
    }

    public function test_cashier_can_override_only_sale_but_cannot_save_catalog_prices_or_request_adjustments(): void
    {
        $cashier = User::factory()->create(['role_id' => Role::where('name', 'cashier')->value('id'), 'phone' => '3120000001']);
        DB::table('authorization_scopes')->insert(['user_id' => $cashier->id, 'kind' => 'sale_location', 'resource_id' => $this->location]);
        $this->actingAs($cashier, 'api');
        $this->postJson('/api/cashier/prices', $this->price($this->missing))->assertForbidden();
        $this->postJson('/api/cashier/sales', $this->sale($this->priced, ['entered_price' => '5.00', 'price_override' => true, 'expected_unit_price' => '10.00']))->assertCreated();
        $this->postJson('/api/cashier/stock-requests', ['location_id' => $this->location])->assertForbidden();
        $this->assertDatabaseCount('sales', 1);
        $this->assertEquals(10, $this->priced->fresh()->sale_price);
    }

    public function test_authorized_temporary_override_has_compare_and_swap_and_never_changes_catalog(): void
    {
        $body = $this->sale($this->priced, ['entered_price' => '8.00', 'price_override' => true, 'expected_unit_price' => '10.00']);
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 4000);
        $this->assertEquals(10, $this->priced->fresh()->sale_price);
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['expected_unit_price'] = '9.00';
        $this->postJson('/api/cashier/sales', $body)->assertUnprocessable();
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_regularization_creates_an_independently_reviewed_request_without_stock_changes(): void
    {
        $before = DB::table('inventory_movements')->count();
        $body = ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'product_id' => $this->missing->id, 'quantity' => '5', 'expected_quantity' => '0', 'purpose' => 'correction', 'notes' => 'Conteo físico real del punto'];
        $this->postJson('/api/cashier/stock-requests', $body)->assertOk();
        $this->postJson('/api/cashier/stock-requests', $body)->assertOk();
        $this->assertDatabaseCount('inventory_adjustment_requests', 1);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $this->missing->id]);
    }

    public function test_search_and_barcode_keep_products_visible_without_price_or_inventory(): void
    {
        $this->grouped();
        foreach (['P2', 'BAR-P2', 'Producto'] as $q) {
            $this->getJson('/api/cashier/context?location_id='.$this->location.'&q='.urlencode($q))->assertOk()->assertJsonCount(1, 'data.products.data');
        }
    }

    public function test_stock_metadata_respects_authorized_pack_factors_and_loose_pool(): void
    {
        $this->priced->forceFill(['inventory_pack_size' => 10, 'units_package' => 10])->save();
        DB::table('pos_open_stock')->insert(['product_id' => $this->priced->id, 'location_id' => $this->location, 'quantity' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $cards = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->json('data.products.data');
        $card = collect($cards)->firstWhere('id', $this->priced->id);
        $this->assertEquals(32, $card['price_options'][0]['available_units']);
        $this->assertEquals(10, $card['price_options'][1]['units']);
        $this->assertEquals(32, $card['price_options'][1]['available_units']);
    }

    public function test_consignments_are_not_treated_as_stock_of_the_point_of_sale(): void
    {
        $member = User::factory()->create(['role_id' => 1, 'phone' => '3120000009']);
        $account = $this->postJson('/api/commercial/accounts', ['name' => 'Cuenta de prueba', 'type' => 'stand', 'mode' => 'consignment', 'principal_id' => $member->id, 'active' => true, 'authorization' => 'approved'])->assertCreated()->json('data.id');
        $base = '/api/commercial/accounts/'.$account;
        $op = $this->postJson($base.'/operations', ['request_id' => (string) Str::uuid()])->assertCreated()->json('data');
        $proposal = ['type' => 'delivery', 'date' => now()->toDateString(), 'currency' => 'MXN', 'amount' => null, 'method' => null, 'reference' => null, 'notes' => 'Entrega real previa', 'location_id' => $this->location, 'related_id' => null, 'document_reviewed' => false, 'duplicate_reviewed' => false, 'items' => [['product_id' => $this->priced->id, 'quantity' => '3', 'unit_price' => '10.00', 'unit' => 'caja']]];
        $op = $this->putJson($base.'/operations/'.$op['id'], ['version' => $op['version'], 'proposal' => $proposal])->assertOk()->json('data');
        $op = $this->postJson($base.'/operations/'.$op['id'].'/submit', ['version' => $op['version']])->assertOk()->json('data');
        $this->postJson($base.'/operations/'.$op['id'].'/confirm', ['version' => $op['version']])->assertOk();
        $other = DB::table('inventory_balances')->where('location_id', '!=', $this->location)->get()->toArray();
        $ledger = DB::table('commercial_ledger')->get()->toArray();
        $cards = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->json('data.products.data');
        $this->assertEquals(0, collect($cards)->firstWhere('id', $this->priced->id)['price_options'][0]['available_units']);
        $this->postJson('/api/cashier/sales', $this->sale($this->priced))->assertCreated();
        $this->assertEquals($other, DB::table('inventory_balances')->where('location_id', '!=', $this->location)->get()->toArray());
        $this->assertEquals($ledger, DB::table('commercial_ledger')->get()->toArray());
    }
}
