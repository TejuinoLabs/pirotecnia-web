<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosCameraScannerTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private int $location;

    private Product $product;

    private int $presentation;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000071']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor, 'api');
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Prueba']);
        $this->location = Data::insert('inventory_locations', ['name' => 'Punto autorizado', 'code' => 'SCAN', 'type' => 'stand']);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Producto con código', 'description' => 'Prueba', 'sku' => '00002', 'unit' => 'c/25', 'product_role_id' => 1, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false, 'sale_price' => '10.00', 'active' => true])->save();
        $this->presentation = Data::insert('product_presentations', ['product_id' => $this->product->id, 'inventory_product_id' => $this->product->id, 'name' => 'c/25 exacta', 'sku' => '00002', 'barcode' => '00002', 'qr_code' => 'QR-EXACTO', 'is_active' => true, 'multiplier_to_base' => 25, 'price' => '10.00']);
        Data::insert('product_csv_variants', ['product_id' => $this->product->id, 'presentation_id' => $this->presentation, 'reference' => '00002', 'barcode' => '00002', 'handle' => 'scan', 'base_name' => 'Producto', 'options' => [], 'position' => 1]);
    }

    private function scan(mixed $code, array $extra = [])
    {
        return $this->getJson('/api/cashier/barcode?'.http_build_query(['scan_code' => $code, 'location_id' => $this->location] + $extra));
    }

    public function test_scanner_cart_lookup_requires_explicit_non_pyrotechnic_classification_and_no_document_review(): void
    {
        $this->scan('QR-EXACTO', ['identification_cart' => 1])->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->product->forceFill([ 'requires_document_review' => false])->save();
        $this->scan('QR-EXACTO', ['identification_cart' => 1])->assertOk()->assertJsonPath('data.status', 'recognized')->assertJsonPath('data.identity.presentation_id', $this->presentation);
        $this->product->forceFill(['requires_document_review' => true])->save();
        $this->scan('QR-EXACTO', ['identification_cart' => 1])->assertOk()->assertJsonPath('data.status', 'blocked')->assertJsonMissingPath('data.product');
        $this->assertDatabaseCount('pos_drafts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_exact_presentation_and_leading_zeros_are_preserved_without_writes(): void
    {
        $this->scan('00002')->assertOk()->assertJsonPath('data.status', 'recognized')->assertJsonPath('data.identity.presentation_id', $this->presentation)->assertJsonPath('data.product.price_options.0.reference', '00002')->assertJsonCount(1, 'data.product.price_options');
        $this->scan('2')->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->scan('QR-EXACTO')->assertOk()->assertJsonPath('data.identity.presentation_id', $this->presentation);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('pos_drafts', 0);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_qr_sku_remains_exact_while_upc_ean_equivalence_is_limited_to_registered_barcodes(): void
    {
        DB::table('product_presentations')->where('id', $this->presentation)->update(['sku' => '0523480123', 'barcode' => '012345678905']);
        $this->scan('0523480123', ['scan_format' => 'exact'])->assertOk()->assertJsonPath('data.status', 'recognized');
        $this->scan('523480123', ['scan_format' => 'exact'])->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->scan('0012345678905', ['scan_format' => 'exact'])->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->scan('0012345678905', ['scan_format' => 'ean_13'])->assertOk()->assertJsonPath('data.status', 'recognized')->assertJsonPath('data.identity.presentation_id', $this->presentation);
        DB::table('product_presentations')->where('id', $this->presentation)->update(['barcode' => '0012345678905']);
        $this->scan('012345678905', ['scan_format' => 'upc_a'])->assertOk()->assertJsonPath('data.status', 'recognized');
        // Equivalent barcode resolution must not widen a SKU-only match.
        DB::table('product_presentations')->where('id', $this->presentation)->update(['barcode' => '', 'sku' => '012345678905']);
        $this->scan('0012345678905', ['scan_format' => 'ean_13'])->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_equivalent_upc_ean_barcodes_with_different_owners_are_ambiguous(): void
    {
        DB::table('product_presentations')->where('id', $this->presentation)->update(['barcode' => '012345678905']);
        $other = $this->product->replicate();
        $other->forceFill(['sku' => 'OTRA', 'catalog_parent_id' => $this->product->id])->save();
        Data::insert('product_presentations', ['product_id' => $this->product->id, 'inventory_product_id' => $other->id, 'name' => 'Otra presentación', 'sku' => 'OTRA', 'barcode' => '0012345678905', 'is_active' => true, 'multiplier_to_base' => 1]);
        $this->scan('0012345678905', ['scan_format' => 'ean_13'])->assertOk()->assertJsonPath('data.status', 'ambiguous')->assertJsonMissingPath('data.product');
        $this->scan('012345678905', ['scan_format' => 'upc_a'])->assertOk()->assertJsonPath('data.status', 'ambiguous');
        $this->scan('012345678905', ['scan_format' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('scan_format');
    }

    public function test_unknown_and_name_matches_never_create_or_select_products(): void
    {
        foreach (['NO-REGISTRADO', 'Producto con código', '0000', 'qr-exacto'] as $code) {
            $this->scan($code)->assertOk()->assertJsonPath('data.status', 'unknown')->assertJsonMissingPath('data.product');
        }
        $this->assertDatabaseCount('product_presentations', 1);
    }

    public function test_duplicate_identifiers_within_the_same_catalog_product_are_ambiguous(): void
    {
        $other = $this->product->replicate();
        $other->forceFill(['sku' => 'OTRA', 'catalog_parent_id' => $this->product->id])->save();
        Data::insert('product_presentations', ['product_id' => $this->product->id, 'inventory_product_id' => $other->id, 'name' => 'Otra presentación', 'sku' => 'OTRA', 'barcode' => '00002', 'is_active' => true, 'multiplier_to_base' => 1]);
        $this->scan('00002')->assertOk()->assertJsonPath('data.status', 'ambiguous')->assertJsonMissingPath('data.product');
    }

    public function test_code_whitespace_is_not_silently_normalized(): void
    {
        DB::table('product_presentations')->where('id', $this->presentation)->update(['barcode' => ' SPACE ']);
        $this->scan(' SPACE ')->assertOk()->assertJsonPath('data.status', 'recognized');
        $this->scan('SPACE')->assertOk()->assertJsonPath('data.status', 'unknown');
    }

    public function test_inactive_presentations_and_non_sellable_products_are_blocked(): void
    {
        DB::table('product_presentations')->where('id', $this->presentation)->update(['is_active' => false]);
        $this->scan('00002')->assertOk()->assertJsonPath('data.status', 'blocked');
        DB::table('product_presentations')->where('id', $this->presentation)->update(['is_active' => true]);
        $this->product->forceFill(['is_sellable' => false])->save();
        $this->scan('00002')->assertOk()->assertJsonPath('data.status', 'blocked');
    }

    public function test_customer_type_price_is_reused_and_missing_price_remains_pending(): void
    {
        $type = Data::insert('client_types', ['name' => 'Precio específico', 'description' => 'Prueba']);
        $list = Data::insert('price_lists', ['name' => 'Lista existente', 'description' => 'Prueba', 'default_markup_percent' => 0, 'currency' => 'MXN', 'is_active' => true]);
        Data::insert('price_list_items', ['price_list_id' => $list, 'product_presentetion_id' => $this->presentation, 'client_type_id' => $type, 'price' => 1799, 'currency' => 'MXN']);
        $this->scan('00002', ['client_type_id' => $type])->assertOk()->assertJsonPath('data.product.price_options.0.unit_price', '17.99')->assertJsonPath('data.product.price_options.0.client_type_id', $type);
        DB::table('price_list_items')->delete();
        $this->scan('00002', ['client_type_id' => $type])->assertOk()->assertJsonPath('data.product.price_options.0.requires_price', true);
    }

    public function test_permissions_and_sale_location_are_enforced(): void
    {
        $this->getJson('/api/cashier/barcode?scan_code=00002&location_id=999999')->assertNotFound();
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'sales.record_own']);
        $this->scan('00002')->assertForbidden();
        DB::table('user_permission_denials')->delete();
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'prices.view']);
        $this->scan('00002')->assertForbidden();
    }

    public function test_cashier_cannot_resolve_codes_using_an_unassigned_sale_location(): void
    {
        $role = Role::firstOrCreate(['name' => 'cashier']);
        $cashier = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000072']);
        $this->actingAs($cashier, 'api');
        $this->scan('00002')->assertNotFound();
        DB::table('authorization_scopes')->insert(['user_id' => $cashier->id, 'kind' => 'sale_location', 'resource_id' => $this->location]);
        $this->scan('00002')->assertOk()->assertJsonPath('data.status', 'recognized');
    }

    public function test_conflicting_imported_presentation_links_are_not_used_to_select_another_product(): void
    {
        $other = $this->product->replicate();
        $other->forceFill(['sku' => 'OTRO'])->save();
        $otherPresentation = Data::insert('product_presentations', ['product_id' => $other->id, 'inventory_product_id' => $other->id, 'name' => 'Otro producto', 'sku' => 'OTRO', 'barcode' => 'OTRO', 'is_active' => true, 'multiplier_to_base' => 1]);
        DB::table('product_csv_variants')->where('product_id', $this->product->id)->update(['barcode' => 'LEGACY-ONLY', 'presentation_id' => $otherPresentation]);
        $this->scan('LEGACY-ONLY')->assertOk()->assertJsonPath('data.status', 'blocked')->assertJsonMissingPath('data.product');
    }
}
