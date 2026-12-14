<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductIdentificationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Product $product;

    private int $presentation;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000871']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor, 'api');
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Prueba']);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Producto de prueba', 'description' => 'Identificación sintética', 'sku' => '0000000025', 'unit' => 'pieza', 'product_role_id' => 1, 'requires_document_review' => true, 'is_sellable' => false, 'active' => true])->save();
        $this->presentation = Data::insert('product_presentations', ['product_id' => $this->product->id, 'inventory_product_id' => $this->product->id, 'name' => 'Paquete de 25', 'sku' => '0000000025', 'qr_code' => 'QR-PAQUETE', 'barcode' => '012345678905', 'is_active' => true, 'multiplier_to_base' => 25]);
    }

    private function identify(string $code, array $extra = [])
    {
        return $this->getJson('/api/products/identify?'.http_build_query(['scan_code' => $code] + $extra));
    }

    public function test_read_only_identity_is_independent_of_sales_prices_and_stock(): void
    {
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'sales.record_own']);
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'prices.view']);
        $this->identify('QR-PAQUETE')->assertOk()->assertJsonPath('data.product.sku', '0000000025')->assertJsonPath('data.product.presentation', 'Paquete de 25')->assertJsonPath('data.identity.presentation_id', $this->presentation)->assertJsonPath('data.product.requires_review', true)->assertJsonMissingPath('data.product.price')->assertJsonMissingPath('data.product.price_options')->assertHeader('Cache-Control', 'no-store, private');
        foreach (['inventory_movements', 'pos_drafts', 'sales', 'pos_checkouts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseHas('product_presentations', ['id' => $this->presentation, 'sku' => '0000000025', 'multiplier_to_base' => 25]);
    }

    public function test_unknown_ambiguous_and_inactive_identifiers_do_not_create_or_modify_records(): void
    {
        $this->identify('25')->assertOk()->assertJsonPath('data.status', 'unknown')->assertJsonMissingPath('data.product');
        $this->identify('https://example.invalid')->assertOk()->assertJsonPath('data.status', 'unknown');
        DB::table('product_presentations')->where('id', $this->presentation)->update(['is_active' => false]);
        $this->identify('0000000025')->assertOk()->assertJsonPath('data.product.active', false)->assertJsonPath('data.product.requires_review', true);
        $other = $this->product->replicate();
        $other->forceFill(['sku' => 'OTRO'])->save();
        Data::insert('product_presentations', ['product_id' => $this->product->id, 'inventory_product_id' => $other->id, 'name' => 'Otra', 'sku' => 'OTRO', 'barcode' => 'QR-PAQUETE', 'is_active' => true, 'multiplier_to_base' => 1]);
        $this->identify('QR-PAQUETE')->assertOk()->assertJsonPath('data.status', 'ambiguous')->assertJsonMissingPath('data.product');
        $this->assertDatabaseCount('products', 2);
    }

    public function test_validation_authorization_and_exact_numeric_strings(): void
    {
        $this->identify('0000000025')->assertOk()->assertJsonPath('data.status', 'recognized');
        $this->identify('0012345678905', ['scan_format' => 'exact'])->assertJsonPath('data.status', 'unknown');
        $this->identify('0012345678905', ['scan_format' => 'ean_13'])->assertJsonPath('data.status', 'recognized');
        $this->identify(str_repeat('X', 256))->assertUnprocessable()->assertJsonValidationErrors('scan_code');
        $this->identify('0000000025', ['scan_format' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('scan_format');
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'products.view']);
        $this->identify('0000000025')->assertForbidden();
    }

    public function test_non_pyrotechnic_classification_is_explicit_permission_protected_and_never_changes_identifiers(): void
    {
        $this->identify('QR-PAQUETE')->assertOk()->assertJsonPath('data.product.cart_eligible', false);
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'inventory.capture.regulated']);


        DB::table('user_permission_denials')->where('user_id', $this->actor->id)->delete();
       
        $this->identify('QR-PAQUETE')->assertOk()->assertJsonPath('data.product.cart_eligible', true)->assertJsonPath('data.product.sku', '0000000025');
    }

    public function test_existing_single_zero_sku_is_not_replaced_by_another_identifier(): void
    {
        DB::table('product_presentations')->where('id', $this->presentation)->update(['sku' => '0']);
        $this->identify('QR-PAQUETE')->assertOk()->assertJsonPath('data.product.sku', '0');
    }

    public function test_inventory_page_and_web_endpoint_are_authorized_and_render_identification_without_cart_actions(): void
    {
        $this->actingAs($this->actor);
        $this->get('/inventory/identify')->assertOk()->assertSee('Identificación de productos')->assertSee('Verificado físicamente')->assertDontSee('Buscar y agregar');
        $this->getJson('/inventory/operations/products/identify?scan_code=QR-PAQUETE')->assertOk()->assertJsonPath('data.product.sku', '0000000025');
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'products.view']);
        $this->get('/inventory/identify')->assertForbidden();
    }
}
