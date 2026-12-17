<?php

namespace Tests\Feature\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosPriceService;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BasicProductPresentationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
        DB::table('product_roles')->insert(['id' => 7, 'name' => 'Mercancía']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3125550001']);
        $this->actingAs($this->admin, 'api');
    }

    private function product(string $name = 'Producto sin presentación', array $extra = []): int
    {
        return app(ProductCatalogService::class)->save($extra + ['name' => $name, 'unit' => 'pz', 'product_role_id' => 7], $this->admin->id)['id'];
    }

    private function url(int $id): string
    {
        return '/api/products/admin-table/'.$id.'/basic-presentation';
    }

    private function body(): array
    {
        return ['request_id' => (string) Str::uuid()];
    }

    public function test_missing_filter_counts_inactive_presentations_and_combines_with_search_and_product_state(): void
    {
        $missing = $this->product('Cake sin presentación');
        $inactive = $this->product('Cake inactivo', ['active' => false]);
        $registered = $this->product('Cake registrado');
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($registered));
        DB::table('product_presentations')->where('id', $presentation)->update(['is_active' => false]);
        $child = $this->product('Referencia física');
        DB::table('products')->where('id', $child)->update(['catalog_parent_id' => $registered]);
        $this->getJson('/api/products/admin-table?presentation_state=missing')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/products/admin-table?presentation_state=missing&active=0&q=Cake')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $inactive);
        $this->getJson('/api/products/admin-table?presentation_state=registered')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $registered)->assertJsonPath('data.0.presentation_count', 1);
        $this->postJson($this->url($missing), $this->body())->assertOk();
        $this->getJson('/api/products/admin-table?presentation_state=missing')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $inactive);
        $this->getJson('/api/products/admin-table?presentation_state=inventado')->assertUnprocessable();
    }

    public function test_creates_a_single_piece_on_the_original_identity_preserving_stock_flags_and_legacy_values(): void
    {
        $id = $this->product('Nombre original', ['sku' => '0000012345', 'unit' => 'Pieza', 'sale_price' => '123.45', 'purchase_cost' => '67.89', 'active' => false, 'is_sellable' => false, 'requires_document_review' => true]);
        $location = DB::table('inventory_locations')->insertGetId(['name' => 'Almacén', 'code' => 'WH1', 'type' => 'warehouse', 'active' => true, 'inventory_area' => 'polvorin']);
        DB::table('inventory_balances')->insert(['product_id' => $id, 'location_id' => $location, 'quantity' => 15]);
        $stock = DB::table('inventory_balances')->get()->toJson();
        $body = $this->body();
        $response = $this->postJson($this->url($id), $body)->assertOk()->assertJsonPath('data.created', true)->assertJsonPath('data.presentation_count', 1)->json('data');
        $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Nombre original', 'sku' => '0000012345', 'unit' => 'pza', 'sale_price' => 123.45, 'purchase_cost' => 67.89, 'active' => false, 'is_sellable' => false, 'requires_document_review' => true]);
        $this->assertDatabaseHas('product_presentations', ['id' => $response['presentation_id'], 'product_id' => $id, 'inventory_product_id' => $id, 'sku' => '0000012345', 'name' => 'pza', 'is_active' => false, 'multiplier_to_base' => 1, 'equivalence_verified' => false, 'price' => 123.45, 'cost' => 67.89]);
        $this->assertDatabaseHas('product_csv_variants', ['product_id' => $id, 'presentation_id' => $response['presentation_id'], 'reference' => '0000012345']);
        $this->assertDatabaseHas('product_catalog_mappings', ['legacy_product_id' => $id, 'presentation_id' => $response['presentation_id']]);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame($stock, DB::table('inventory_balances')->get()->toJson());
        $audits = DB::table('inventory_audits')->count();
        $this->postJson($this->url($id), $body)->assertOk()->assertExactJson(['data' => $response]);
        $this->postJson($this->url($id), $this->body())->assertOk()->assertJsonPath('data.created', false);
        $other = User::factory()->create(['role_id' => 1, 'phone' => '3125550002']);
        $this->actingAs($other, 'api')->postJson($this->url($id), $this->body())->assertOk()->assertJsonPath('data.created', false);
        $this->assertDatabaseCount('product_presentations', 1);
        $this->assertSame($audits, DB::table('inventory_audits')->count());
    }

    public function test_missing_sku_is_generated_and_the_web_session_route_is_supported(): void
    {
        $id = $this->product();
        DB::table('products')->where('id', $id)->update(['sku' => null]);
        $this->actingAs($this->admin, 'web')->postJson('/inventory/operations/products/admin-table/'.$id.'/basic-presentation', $this->body())->assertOk()->assertJsonPath('data.created', true);
        $sku = DB::table('products')->where('id', $id)->value('sku');
        $this->assertMatchesRegularExpression('/^\d{10}$/D', $sku);
        $this->assertDatabaseHas('product_presentations', ['inventory_product_id' => $id, 'sku' => $sku, 'name' => 'pza']);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_existing_presentations_including_inactive_ones_are_never_replaced(): void
    {
        $id = $this->product();
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($id));
        DB::table('product_presentations')->where('id', $presentation)->update(['name' => 'Caja histórica', 'is_active' => false, 'price' => '100.00']);
        $before = DB::table('product_presentations')->get()->toJson();
        $product = DB::table('products')->find($id);
        $this->postJson($this->url($id), $this->body())->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.presentation_id', $presentation);
        $this->assertSame($before, DB::table('product_presentations')->get()->toJson());
        $this->assertEquals($product, DB::table('products')->find($id));
    }

    public function test_other_units_are_not_converted_and_failed_creation_leaves_no_partial_writes(): void
    {
        $id = $this->product('Producto por peso', ['unit' => 'kg']);
        $body = $this->body();
        $this->postJson($this->url($id), $body)->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $id, 'unit' => 'kg']);
        $this->assertDatabaseCount('product_presentations', 0);
        $this->assertDatabaseMissing('inventory_idempotency_keys', ['key' => $body['request_id']]);
        $other = $this->product('Otro artículo');
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($other));
        DB::table('products')->where('id', $id)->update(['unit' => 'pz', 'sku' => null]);
        // A malformed imported pointer must be rejected before creating another identity.
        DB::table('product_csv_variants')->insert(['product_id' => $id, 'reference' => 'REFERENCIA-HEREDADA', 'handle' => 'origen-importado', 'base_name' => 'Producto por peso', 'options' => '[]', 'position' => 0]);
        DB::table('product_catalog_mappings')->where('legacy_product_id', $other)->update(['legacy_product_id' => $id]);
        $this->postJson($this->url($id), $body)->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $id, 'unit' => 'pz', 'sku' => null]);
        $this->assertDatabaseCount('product_presentations', 1);
        $this->assertDatabaseMissing('inventory_idempotency_keys', ['key' => $body['request_id']]);
    }

    public function test_a_late_reference_conflict_rolls_back_unit_normalization_and_audits(): void
    {
        $id = $this->product('Pendiente', ['sku' => 'ORIGINAL']);
        $other = $this->product('Otro producto');
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($other));
        DB::table('product_presentations')->where('id', $presentation)->update(['sku' => 'ORIGINAL']);
        $before = DB::table('products')->get()->toJson();
        $audits = DB::table('inventory_audits')->count();
        $body = $this->body();
        $this->postJson($this->url($id), $body)->assertUnprocessable();
        $this->assertSame($before, DB::table('products')->get()->toJson());
        $this->assertSame($audits, DB::table('inventory_audits')->count());
        $this->assertDatabaseCount('product_presentations', 1);
        $this->assertDatabaseMissing('product_csv_variants', ['product_id' => $id]);
        $this->assertDatabaseMissing('inventory_idempotency_keys', ['key' => $body['request_id']]);
    }

    public function test_permission_uuid_and_root_are_checked_on_every_request_including_replays(): void
    {
        $id = $this->product();
        $this->postJson($this->url($id), [])->assertUnprocessable();
        $this->postJson($this->url(999999), $this->body())->assertNotFound();
        $child = $this->product('Referencia secundaria');
        DB::table('products')->where('id', $child)->update(['catalog_parent_id' => $id]);
        $this->postJson($this->url($child), $this->body())->assertUnprocessable();
        $body = $this->body();
        $this->postJson($this->url($id), $body)->assertOk();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.manage']);
        $this->postJson($this->url($id), $body)->assertForbidden();
        $this->postJson($this->url($child), $this->body())->assertForbidden();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'prices.view']);
        $this->getJson('/api/products/admin-table?presentation_state=missing')->assertOk()->assertJsonPath('total', 0);
    }
}
