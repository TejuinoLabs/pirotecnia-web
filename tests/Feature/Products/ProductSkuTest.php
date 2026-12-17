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

class ProductSkuTest extends TestCase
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

    private function product(): int
    {
        return app(ProductCatalogService::class)->save(['name' => 'Producto sin SKU', 'unit' => 'pz', 'product_role_id' => 7], $this->admin->id)['id'];
    }

    private function url(int $id): string
    {
        return '/api/products/admin-table/'.$id.'/sku';
    }

    public function test_a_missing_sku_can_be_generated_from_the_list_and_retries_never_replace_it(): void
    {
        $id = $this->product();
        DB::table('products')->where('id', $id)->update(['sku' => null, 'active' => false]);
        $body = ['request_id' => (string) Str::uuid()];
        $sku = $this->postJson($this->url($id), $body)->assertOk()->assertJsonPath('data.assigned', true)->json('data.sku');
        $this->assertMatchesRegularExpression('/^\d{10}$/D', $sku);
        $this->postJson($this->url($id), $body)->assertOk()->assertJsonPath('data.sku', $sku);
        $this->postJson($this->url($id), ['request_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.sku', $sku)->assertJsonPath('data.assigned', false);
        $this->getJson('/api/products/admin-table?q='.$sku)->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.sku', $sku);
        $this->assertDatabaseHas('products', ['id' => $id, 'sku' => $sku, 'active' => false]);
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'product_sku_assigned')->where('entity_id', $id)->count());
        $this->assertDatabaseCount('product_presentations', 0);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_the_physical_reference_is_recovered_without_replacing_presentation_or_prices(): void
    {
        $id = $this->product();
        DB::table('products')->where('id', $id)->update(['sku' => '0000012345']);
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($id));
        $presentations = DB::table('product_presentations')->get()->toJson();
        $variants = DB::table('product_csv_variants')->get()->toJson();
        $mappings = DB::table('product_catalog_mappings')->get()->toJson();
        DB::table('products')->where('id', $id)->update(['sku' => null]);
        $this->postJson($this->url($id), ['request_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.sku', '0000012345');
        $this->assertSame($presentations, DB::table('product_presentations')->get()->toJson());
        $this->assertSame($variants, DB::table('product_csv_variants')->get()->toJson());
        $this->assertSame($mappings, DB::table('product_catalog_mappings')->get()->toJson());
        $this->assertDatabaseHas('product_presentations', ['id' => $presentation, 'inventory_product_id' => $id]);
    }

    public function test_a_generated_sku_fills_only_empty_references_of_the_same_physical_identity(): void
    {
        $id = $this->product();
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($id));
        DB::table('products')->where('id', $id)->update(['sku' => '   ']);
        DB::table('product_presentations')->where('id', $presentation)->update(['sku' => '', 'barcode' => 'EXISTING-BARCODE', 'qr_code' => 'EXISTING-QR', 'price' => 123.45]);
        DB::table('product_csv_variants')->where('product_id', $id)->update(['reference' => '']);
        DB::table('product_catalog_mappings')->where('legacy_product_id', $id)->update(['reference' => '']);
        $sku = $this->postJson($this->url($id), ['request_id' => (string) Str::uuid()])->assertOk()->json('data.sku');
        $this->assertDatabaseHas('products', ['id' => $id, 'sku' => $sku]);
        $this->assertDatabaseHas('product_presentations', ['id' => $presentation, 'sku' => $sku, 'barcode' => 'EXISTING-BARCODE', 'qr_code' => 'EXISTING-QR', 'price' => 123.45]);
        $this->assertDatabaseHas('product_csv_variants', ['product_id' => $id, 'reference' => $sku]);
        $this->assertDatabaseHas('product_catalog_mappings', ['legacy_product_id' => $id, 'reference' => $sku]);
    }

    public function test_an_existing_sku_is_unchanged_and_does_not_generate_an_audit(): void
    {
        $id = $this->product();
        DB::table('products')->where('id', $id)->update(['sku' => '0']);
        $before = DB::table('products')->find($id);
        $this->postJson($this->url($id), ['request_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.sku', '0')->assertJsonPath('data.assigned', false);
        $this->assertEquals($before, DB::table('products')->find($id));
        $this->assertSame(0, DB::table('inventory_audits')->where('action', 'product_sku_assigned')->count());
    }

    public function test_conflicting_references_and_references_held_by_other_products_are_rejected(): void
    {
        $id = $this->product();
        $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($id));
        DB::table('products')->where('id', $id)->update(['sku' => null]);
        DB::table('product_presentations')->where('id', $presentation)->update(['sku' => '00123']);
        DB::table('product_csv_variants')->where('product_id', $id)->update(['reference' => '123']);
        DB::table('product_catalog_mappings')->where('legacy_product_id', $id)->update(['reference' => '123']);
        $this->postJson($this->url($id), ['request_id' => (string) Str::uuid()])->assertConflict();
        DB::table('product_presentations')->where('id', $presentation)->update(['sku' => '123']);
        $other = $this->product();
        DB::table('products')->where('id', $other)->update(['sku' => '123']);
        $this->postJson($this->url($id), ['request_id' => (string) Str::uuid()])->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $id, 'sku' => null]);
    }

    public function test_sku_assignment_requires_management_permission_and_a_valid_existing_root(): void
    {
        $id = $this->product();
        DB::table('products')->where('id', $id)->update(['sku' => null]);
        $this->postJson($this->url($id), [])->assertUnprocessable();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.manage']);
        $this->postJson($this->url($id), ['request_id' => (string) Str::uuid()])->assertForbidden();
        DB::table('user_permission_denials')->delete();
        $this->postJson($this->url(999999), ['request_id' => (string) Str::uuid()])->assertNotFound();
        $child = $this->product();
        DB::table('products')->where('id', $child)->update(['catalog_parent_id' => $id, 'sku' => null]);
        $this->postJson($this->url($child), ['request_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseHas('products', ['id' => $id, 'sku' => null]);
    }
}
