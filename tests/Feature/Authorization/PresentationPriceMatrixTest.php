<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PresentationPriceMatrixTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $presentation;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3120000000']);
        $this->actingAs($this->admin, 'api');
        DB::table('client_types')->insert([['id' => 17, 'name' => 'Tipo real', 'description' => 'Real'], ['id' => 43, 'name' => 'Otro real', 'description' => 'Real']]);
        $p = new Product;
        $p->forceFill(['name' => 'Producto real', 'description' => '', 'sku' => 'REAL', 'unit' => 'pz', 'product_role_id' => 1, 'requires_document_review' => false, 'is_sellable' => true])->save();
        $this->presentation = Data::insert('product_presentations', ['product_id' => $p->id, 'inventory_product_id' => $p->id, 'name' => 'Pieza real', 'multiplier_to_base' => 1, 'barcode' => '', 'sku' => 'P-REAL', 'is_active' => true]);
    }

    private function row(int $type, string $price, ?string $expected = null): array
    {
        return ['presentation_id' => $this->presentation, 'client_type_id' => $type, 'price' => $price, 'expected_price' => $expected];
    }

    public function test_matrix_is_company_wide_missing_aware_idempotent_and_atomic_on_stale_prices(): void
    {
        $base = '/api/products/price-matrix';
        $this->getJson($base.'?missing=1')->assertOk()->assertJsonPath('data.rows.total', 2)->assertJsonPath('data.rows.data.0.price', null);
        $request = ['request_id' => (string) Str::uuid(), 'rows' => [$this->row(17, '12.34'), $this->row(43, '45.67')]];
        $this->putJson($base, $request)->assertOk()->assertJsonPath('data.updated', 2);
        $this->putJson($base, $request)->assertOk();
        $this->assertDatabaseCount('price_list_items', 2);
        $this->getJson($base.'?missing=1')->assertOk()->assertJsonPath('data.rows.total', 0);
        $this->putJson($base, ['request_id' => (string) Str::uuid(), 'rows' => [$this->row(17, '15.00', '12.34'), $this->row(43, '50.00', '1.00')]])->assertStatus(422);
        $this->assertDatabaseHas('price_list_items', ['client_type_id' => 17, 'price' => 1234]);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_csv_preview_does_not_write_and_uses_exact_existing_sku_type_identity(): void
    {
        $this->postJson('/api/products/price-matrix/preview', ['csv' => "presentation_sku,client_type_id,price\nP-REAL,17,12.34\nP-REAL,43,45.67\n"])->assertOk()->assertJsonPath('data.can_confirm', true)->assertJsonPath('data.rows.0.expected_price', null);
        $this->assertDatabaseCount('price_list_items', 0);
        $this->postJson('/api/products/price-matrix/preview', ['csv' => "presentation_sku,client_type_id,price\nUNKNOWN,17,12.34\nP-REAL,17,0.00\n"])->assertOk()->assertJsonPath('data.can_confirm', false)->assertJsonCount(2, 'data.errors');
    }

    public function test_registered_customer_has_one_real_type_and_can_be_created_without_invented_email(): void
    {
        $customer = $this->postJson('/api/cashier/customers', ['request_id' => (string) Str::uuid(), 'name' => 'Cliente registrado', 'phone' => '3121234567', 'client_type_id' => 43, 'active' => true])->assertOk()->json('data');
        $this->getJson('/api/cashier/customers/'.$customer['id'])->assertOk()->assertJsonPath('data.client_type_id', 43)->assertJsonPath('data.email', null);
        $this->getJson('/api/cashier/customers?q=registrado')->assertOk()->assertJsonCount(1, 'data.customers');
    }

    public function test_admin_completes_legacy_customer_type_without_creating_another_identity(): void
    {
        $id = Data::insert('clients', ['name' => 'Cliente anterior', 'phone' => '3121111111']);
        $this->getJson('/api/cashier/customers/'.$id.'/edit')->assertOk()->assertJsonPath('data.client_type_id', null);
        $body = ['request_id' => (string) Str::uuid(), 'name' => 'Cliente anterior completo', 'phone' => '3121111111', 'client_type_id' => 17, 'active' => true];
        $this->putJson('/api/cashier/customers/'.$id, $body)->assertOk()->assertJsonPath('data.id', $id);
        $this->putJson('/api/cashier/customers/'.$id, $body)->assertOk();
        $this->assertDatabaseCount('clients', 1);
        $this->getJson('/api/cashier/customers/'.$id)->assertOk()->assertJsonPath('data.client_type_id', 17);
    }

    public function test_matrix_view_pages_products_without_cutting_combinations_and_keeps_legacy_pagination(): void
    {
        $root = DB::table('product_presentations')->where('id', $this->presentation)->value('product_id');
        for ($i = 0; $i < 29; $i++) {
            $stock = Product::findOrFail($root)->replicate();
            $stock->forceFill(['sku' => 'P-MATRIX-'.$i, 'catalog_parent_id' => $root])->save();
            Data::insert('product_presentations', ['product_id' => $root, 'inventory_product_id' => $stock->id, 'name' => 'Presentación '.$i, 'multiplier_to_base' => 1, 'barcode' => '', 'sku' => 'P-MATRIX-'.$i, 'is_active' => true]);
        }
        $this->getJson('/api/products/price-matrix')->assertOk()->assertJsonPath('data.rows.total', 60)->assertJsonCount(50, 'data.rows.data');
        $this->getJson('/api/products/price-matrix?matrix=1')->assertOk()->assertJsonPath('data.products.total', 1)->assertJsonCount(60, 'data.rows.data')->assertJsonPath('data.rows.data.0.equivalence_verified', 0);
        $this->putJson('/api/products/price-matrix', ['request_id' => (string) Str::uuid(), 'rows' => [$this->row(17, '12.34')]])->assertOk();
        $this->getJson('/api/products/price-matrix?matrix=1&missing=1')->assertOk()->assertJsonCount(60, 'data.rows.data');
        $this->getJson('/api/products/price-matrix?matrix=1&client_type_id=17')->assertOk()->assertJsonCount(30, 'data.rows.data');
    }

    public function test_matrix_keeps_zero_distinct_and_rechecks_permissions_without_changing_customer_types(): void
    {
        $before = DB::table('client_types')->orderBy('id')->get(['id', 'name'])->toJson();
        $this->putJson('/api/products/price-matrix', ['request_id' => (string) Str::uuid(), 'rows' => [$this->row(17, '12.34')]])->assertOk();
        DB::table('price_list_items')->where('client_type_id', 17)->update(['price' => 0]);
        $this->getJson('/api/products/price-matrix?matrix=1')->assertOk()->assertJsonPath('data.rows.data.0.price', '0.00')->assertJsonPath('data.rows.data.1.price', null);
        $this->putJson('/api/products/price-matrix', ['request_id' => (string) Str::uuid(), 'rows' => [$this->row(17, '0.00', '0.00')]])->assertUnprocessable();
        $this->assertSame($before, DB::table('client_types')->orderBy('id')->get(['id', 'name'])->toJson());
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'prices.view']);
        $this->getJson('/api/products/price-matrix?matrix=1')->assertForbidden();
        $this->putJson('/api/products/price-matrix', ['request_id' => (string) Str::uuid(), 'rows' => [$this->row(17, '15.00', '0.00')]])->assertForbidden();
    }
}
