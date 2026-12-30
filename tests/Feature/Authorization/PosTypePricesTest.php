<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosTypePricesTest extends TestCase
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

    private function setupTypes(): void
    {
        DB::table('client_types')->insert([['id' => 17, 'name' => 'Tipo real A', 'description' => 'Prueba'], ['id' => 43, 'name' => 'Tipo real B', 'description' => 'Prueba']]);
    }

    private function saveTyped(int $type, string $price = '7.50'): array
    {
        return ['client_type_id' => $type, 'request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'product_id' => $this->priced->id, 'price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => $price];
    }

    public function test_new_pos_context_and_draft_default_to_the_existing_public_type_without_changing_recovered_types(): void
    {
        $this->setupTypes();
        DB::table('client_types')->insert(['id' => 73, 'name' => 'Público', 'description' => 'Tipo público existente']);
        $this->postJson('/api/cashier/prices', $this->saveTyped(73, '12.50'))->assertOk();
        $context = $this->getJson('/api/cashier/context?location_id='.$this->location)->assertOk()->assertJsonPath('data.default_client_type_id', 73)->assertJsonPath('data.selected_client_type_id', 73)->json('data');
        $this->assertSame('12.50', collect($context['products']['data'])->firstWhere('id', $this->priced->id)['price_options'][0]['unit_price']);
        $this->getJson('/api/cashier/context?client_type_id=17')->assertOk()->assertJsonPath('data.selected_client_type_id', 17);
        $uuid = (string) Str::uuid();
        $this->postJson('/api/cashier/drafts', ['uuid' => $uuid])->assertCreated()->assertJsonPath('data.client_type_id', 73);
        DB::table('pos_drafts')->where('uuid', $uuid)->update(['client_type_id' => 17]);
        $this->getJson('/api/cashier/drafts/'.$uuid)->assertOk()->assertJsonPath('data.client_type_id', 17);
        $this->assertDatabaseCount('client_types', 3);
    }

    public function test_public_default_does_not_guess_when_missing_or_ambiguous(): void
    {
        $this->setupTypes();
        $this->assertNull(app(\App\Services\Cashier\PosPriceService::class)->defaultClientTypeId());
        DB::table('client_types')->insert(['id' => 73, 'name' => 'Público en general', 'description' => 'Existente']);
        $this->assertSame(73, app(\App\Services\Cashier\PosPriceService::class)->defaultClientTypeId());
        DB::table('client_types')->insert(['id' => 74, 'name' => 'Publico', 'description' => 'Otro']);
        $this->assertNull(app(\App\Services\Cashier\PosPriceService::class)->defaultClientTypeId());
    }

    public function test_missing_matrix_price_never_falls_back_and_permanent_fill_is_unique_global_and_idempotent(): void
    {
        $this->setupTypes();
        $data = $this->getJson('/api/cashier/context?client_type_id=17&location_id='.$this->location)->assertOk()->json('data');
        $card = collect($data['products']['data'])->firstWhere('id', $this->priced->id);
        $this->assertSame('0.00', $card['price_options'][0]['unit_price']);
        $this->assertEqualsCanonicalizing([17, 43], array_column($data['client_types'], 'id'));
        $body = $this->saveTyped(17);
        $saved = $this->postJson('/api/cashier/prices', $body)->assertOk()->json('data');
        $this->postJson('/api/cashier/prices', $body)->assertOk()->assertJsonPath('data', $saved);
        $this->postJson('/api/cashier/prices', $this->saveTyped(17, '9.00'))->assertUnprocessable()->assertJsonPath('code', 'PRICE_ALREADY_CONFIGURED');
        $this->postJson('/api/cashier/prices', $this->saveTyped(43, '8.25'))->assertOk();
        $this->assertDatabaseCount('price_list_items', 2);
        $this->assertDatabaseCount('products', 2);
        $this->assertEquals(10, $this->priced->fresh()->sale_price);
        $other = InventoryData::insert('inventory_locations', ['name' => 'Otro punto', 'code' => 'OTHER-TYPE', 'type' => 'warehouse']);
        foreach ([$this->location, $other] as $location) {
            $cards = $this->getJson('/api/cashier/context?client_type_id=17&location_id='.$location)->assertOk()->json('data.products.data');
            $this->assertSame('7.50', collect($cards)->firstWhere('id', $this->priced->id)['price_options'][0]['unit_price']);
        }
    }

    public function test_typed_sales_keep_historical_type_price_and_manual_origin_without_repricing_other_types(): void
    {
        $this->setupTypes();
        $this->postJson('/api/cashier/prices', $this->saveTyped(17))->assertOk();
        $sale = $this->sale($this->priced, ['quantity' => '2']);
        $sale['client_type_id'] = 17;
        $r = $this->postJson('/api/cashier/sales', $sale)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 1500)->assertJsonPath('data.items.0.client_type_name', 'Tipo real A')->assertJsonPath('data.items.0.reference_unit_price', '7.50');
        DB::table('client_types')->where('id', 17)->update(['name' => 'Nombre posterior']);
        $this->getJson('/api/cashier/sales/'.$r->json('data.sale.id'))->assertOk()->assertJsonPath('data.receipt.client_type.name', 'Tipo real A');
        $sale = $this->sale($this->priced, ['quantity' => '1']);
        $sale['client_type_id'] = 43;
        $this->postJson('/api/cashier/sales', $sale)->assertUnprocessable()->assertJsonPath('code', 'PRICE_REQUIRED');
        $sale['items'][0]['entered_price'] = '6.00';
        $this->postJson('/api/cashier/sales', $sale)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 600)->assertJsonPath('data.items.0.price_origin', 'manual');
        $this->assertDatabaseCount('price_list_items', 1);
    }

    public function test_quick_capture_creates_one_presentation_and_keeps_temporary_and_permanent_type_prices_separate(): void
    {
        $this->setupTypes();
        $body = ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'name' => 'Alta de prueba temporal', 'sku' => 'TYPED-CAPTURE-A', 'unit' => 'caja', 'product_role_id' => 1, 'unit_price' => '6.25', 'identity_confirmed' => true, 'client_type_id' => 17, 'save_price' => false];
        $temp = $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->assertJsonPath('data.price_saved', false)->json('data');
        $this->assertNotNull($temp['presentation_id']);
        $this->assertDatabaseCount('price_list_items', 0);
        $sale = $this->sale(Product::findOrFail($temp['product_id']), ['quantity' => '2', 'presentation_id' => $temp['presentation_id'], 'entered_price' => '6.25']);
        $sale['client_type_id'] = 17;
        $this->postJson('/api/cashier/sales', $sale)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 1250);
        $body = array_replace($body, ['request_id' => (string) Str::uuid(), 'sku' => 'TYPED-CAPTURE-B', 'name' => 'Alta de prueba permanente', 'client_type_id' => 43, 'save_price' => true]);
        $saved = $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->assertJsonPath('data.price_saved', true)->json('data');
        $this->postJson('/api/cashier/catalog-capture', $body)->assertCreated()->assertJsonPath('data', $saved);
        $this->assertDatabaseCount('price_list_items', 1);
        $cards = $this->getJson('/api/cashier/context?q=TYPED-CAPTURE-B&client_type_id=17&location_id='.$this->location)->assertOk()->json('data.products.data');
        $this->assertSame('0.00', $cards[0]['price_options'][0]['unit_price']);
        $this->getJson('/api/cashier/context?q=TYPED-CAPTURE-B&client_type_id=43&location_id='.$this->location)->assertOk()->assertJsonPath('data.products.data.0.price_options.0.unit_price', '6.25');
    }

    public function test_new_presentation_with_ui_tier_and_sale_only_price_generates_one_receipt(): void
    {
        $this->setupTypes();
        $captured = $this->postJson('/api/cashier/catalog-capture', [
            'request_id' => (string) Str::uuid(), 'location_id' => $this->location,
            'product_id' => $this->priced->id, 'name' => 'Caja nueva', 'sku' => 'NEW-TIER-BOX',
            'unit' => 'caja', 'unit_price' => '8.25', 'identity_confirmed' => true,
            'client_type_id' => 17, 'save_price' => false,
        ])->assertCreated()->json('data');
        $sale = $this->sale(Product::findOrFail($captured['product_id']), [
            'presentation_id' => $captured['presentation_id'],
            'price_tier' => 'presentation:'.$captured['presentation_id'].':unit',
            'quantity' => '2', 'entered_price' => '8.25',
        ]);
        $sale['client_type_id'] = 17;
        $receipt = $this->postJson('/api/cashier/sales', $sale)->assertCreated()
            ->assertJsonPath('data.receipt.amount_cents', 1650)
            ->assertJsonPath('data.items.0.price_tier', 'unit')
            ->assertJsonPath('data.items.0.presentation_id', $captured['presentation_id'])->json('data');
        $this->postJson('/api/cashier/sales', $sale)->assertCreated()->assertJsonPath('data.sale.id', $receipt['sale']['id']);
        $this->getJson('/api/cashier/sales/'.$receipt['sale']['id'])->assertOk()->assertJsonPath('data.receipt.amount_cents', 1650);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('price_list_items', 0);
    }

    public function test_recovered_draft_normalizes_ui_tier_and_keeps_manual_quote_through_checkout(): void
    {
        $this->setupTypes();
        $savedPrice = $this->postJson('/api/cashier/prices', $this->saveTyped(17, '10.00'))->assertOk()->json('data');
        $presentation = $savedPrice['presentation_id'];
        $draft = $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertCreated()->json('data');
        $body = ['request_id' => (string) Str::uuid(), 'revision' => 0, 'date' => now()->toDateString(),
            'location_id' => $this->location, 'client_type_id' => 17, 'items' => [[
                'line_uuid' => (string) Str::uuid(), 'product_id' => $this->priced->id, 'presentation_id' => $presentation,
                'price_tier' => 'presentation:'.$presentation.':unit', 'captured_name' => 'Precio para esta venta',
                'quantity' => '2', 'unit_price' => '8.25', 'reference_price' => '10.00', 'price_state' => 'manual',
            ]]];
        $saved = $this->putJson('/api/cashier/drafts/'.$draft['uuid'], $body)->assertOk()
            ->assertJsonPath('data.items.0.price_tier', 'unit')->assertJsonPath('data.items.0.unit_price', '8.25')->json('data');
        $this->getJson('/api/cashier/drafts/'.$draft['uuid'])->assertOk()->assertJsonPath('data.items.0.line_uuid', $body['items'][0]['line_uuid']);
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', [
            'revision' => $saved['revision'], 'date' => now()->toDateString(),
            'cash_received_cents' => 2000, 'expected_total_cents' => 1650, 'physical_stock_confirmed' => true,
        ])->assertOk()->assertJsonPath('data.receipt.amount_cents', 1650)->assertJsonPath('data.receipt.change_cents', 350);
        $this->assertDatabaseHas('price_list_items', ['client_type_id' => 17, 'product_presentetion_id' => $presentation, 'price' => 1000]);
    }

    public function test_ui_tier_never_accepts_an_unknown_rate_or_a_different_presentation(): void
    {
        $this->setupTypes();
        $price = $this->postJson('/api/cashier/prices', $this->saveTyped(17))->assertOk()->json('data');
        foreach (['presentation:'.($price['presentation_id'] + 1).':unit', 'presentation:'.$price['presentation_id'].':invalid'] as $tier) {
            $this->postJson('/api/cashier/sales', $this->sale($this->priced, [
                'presentation_id' => $price['presentation_id'], 'price_tier' => $tier,
            ]))->assertUnprocessable()->assertJsonValidationErrors('items.0.price_tier');
        }
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_draft_requires_explicit_real_type_and_uses_that_matrix_at_checkout(): void
    {
        $this->setupTypes();
        $this->postJson('/api/cashier/prices', $this->saveTyped(17))->assertOk();
        $draft = $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertCreated()->assertJsonPath('data.can_confirm', false)->json('data');
        $body = ['request_id' => (string) Str::uuid(), 'revision' => 0, 'date' => now()->toDateString(), 'location_id' => $this->location, 'client_type_id' => 17, 'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->priced->id, 'captured_name' => 'Artículo de prueba', 'quantity' => '2', 'unit_price' => '7.50', 'reference_price' => '7.50', 'price_state' => 'registered']]];
        $saved = $this->putJson('/api/cashier/drafts/'.$draft['uuid'], $body)->assertOk()->assertJsonPath('data.client_type_id', 17)->assertJsonPath('data.can_confirm', true)->json('data');
        $this->postJson('/api/cashier/drafts/'.$draft['uuid'].'/confirm', ['revision' => $saved['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 2000, 'expected_total_cents' => 1500, 'physical_stock_confirmed' => false])->assertOk()->assertJsonPath('data.receipt.amount_cents', 1500)->assertJsonPath('data.receipt.change_cents', 500)->assertJsonPath('data.receipt.client_type.id', 17);
    }

    public function test_seller_can_capture_and_negotiate_but_cannot_update_catalog_or_existing_prices(): void
    {
        $cashier = User::factory()->create(['role_id' => Role::where('name', 'cashier')->value('id'), 'phone' => '3120000011']);
        DB::table('authorization_scopes')->insert(['user_id' => $cashier->id, 'kind' => 'sale_location', 'resource_id' => $this->location]);
        $this->actingAs($cashier, 'api');
        $root = $this->postJson('/api/cashier/catalog-capture', ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'name' => 'Nuevo identificado', 'sku' => 'SELLER-NEW', 'unit' => 'caja', 'product_role_id' => 1, 'unit_price' => '20.00', 'identity_confirmed' => true])->assertCreated()->json('data');
        $this->postJson('/api/cashier/catalog-capture', ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'product_id' => $root['product_id'], 'name' => 'Nueva presentación', 'sku' => 'SELLER-PRESENT', 'unit' => 'caja c/25', 'unit_price' => '25.00', 'identity_confirmed' => true])->assertCreated();
        $this->putJson('/api/products/'.$root['product_id'], ['sale_price' => '1.00'])->assertForbidden();
        $this->postJson('/api/cashier/prices', $this->saveTyped(17))->assertForbidden();
        $this->postJson('/api/cashier/sales', $this->sale($this->priced, ['quantity' => '1', 'entered_price' => '8.00', 'price_override' => true, 'expected_unit_price' => '10.00']))->assertCreated()->assertJsonPath('data.receipt.amount_cents', 800);
        $this->assertEquals(10, $this->priced->fresh()->sale_price);
    }

    public function test_repair_restores_missing_type_column_without_reclassifying_legacy_prices(): void
    {
        $this->setupTypes();
        $this->postJson('/api/cashier/prices', $this->saveTyped(17))->assertOk();
        DB::table('price_list_items')->update(['client_type_id' => null]);
        $before = DB::table('price_list_items')->first(['id', 'price_list_id', 'product_presentetion_id', 'price', 'currency']);
        \Illuminate\Support\Facades\Schema::table('price_list_items', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropUnique('pos_type_presentation_price_unique');
            $table->dropForeign(['client_type_id']);
            $table->dropColumn('client_type_id');
        });
        $repair = require database_path('migrations/2026_12_18_000001_repair_missing_pos_price_type.php');
        $repair->up();
        $repair->up();
        $this->assertEquals($before, DB::table('price_list_items')->first(['id', 'price_list_id', 'product_presentetion_id', 'price', 'currency']));
        $this->assertNull(DB::table('price_list_items')->value('client_type_id'));
        foreach ([17, 43] as $type) {
            $this->getJson('/api/cashier/context?client_type_id='.$type.'&location_id='.$this->location)->assertOk()->assertJsonPath('data.selected_client_type_id', $type);
        }
        $this->assertDatabaseCount('price_list_items', 1);
    }

    public function test_manual_cart_price_can_be_reviewed_against_a_new_reference_without_bypassing_price_change_checks(): void
    {
        $this->setupTypes();
        $presentation = $this->postJson('/api/cashier/prices', $this->saveTyped(17, '10.00'))->assertOk()->json('data.presentation_id');
        $draft = $this->postJson('/api/cashier/drafts', ['uuid' => (string) Str::uuid(), 'location_id' => $this->location])->assertCreated()->json('data');
        $url = '/api/cashier/drafts/'.$draft['uuid'];
        $body = ['request_id' => (string) Str::uuid(), 'revision' => $draft['revision'], 'date' => now()->toDateString(), 'location_id' => $this->location, 'client_type_id' => 17,
            'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->priced->id, 'presentation_id' => $presentation, 'price_tier' => 'unit', 'captured_name' => 'Precio revisado del carrito', 'quantity' => '2', 'unit_price' => '8.25', 'reference_price' => '10.00', 'price_state' => 'manual']]];
        $draft = $this->putJson($url, $body)->assertOk()->assertJsonPath('data.can_confirm', true)->json('data');
        DB::table('price_list_items')->where('client_type_id', 17)->where('product_presentetion_id', $presentation)->update(['price' => 1200]);
        $payment = ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 2000, 'expected_total_cents' => 1650, 'physical_stock_confirmed' => true];
        $this->postJson($url.'/confirm', $payment)->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
        $this->getJson($url)->assertOk()->assertJsonPath('data.can_confirm', false)->assertJsonPath('data.items.0.product.price_options.0.unit_price', '12.00')->assertJsonPath('data.items.0.unit_price', '8.25')->assertJsonPath('data.items.0.reference_price', '10.00');
        $body['request_id'] = (string) Str::uuid();
        $body['revision'] = $draft['revision'];
        $body['items'][0]['reference_price'] = '12.00';
        $draft = $this->putJson($url, $body)->assertOk()->assertJsonPath('data.can_confirm', true)->json('data');
        $payment['revision'] = $draft['revision'];
        $this->postJson($url.'/confirm', $payment)->assertOk()->assertJsonPath('data.receipt.amount_cents', 1650)->assertJsonPath('data.receipt.change_cents', 350);
        $this->postJson($url.'/confirm', $payment)->assertOk();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseHas('price_list_items', ['client_type_id' => 17, 'product_presentetion_id' => $presentation, 'price' => 1200]);
    }
}
