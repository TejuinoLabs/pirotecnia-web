<?php

namespace Tests\Feature\Products;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductCatalogSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Product $root;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']);
        $this->actingAs($this->admin, 'api');
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
        $this->root = $this->product('Cometa', 'ROOT-1');
        $child = $this->product('Referencia especial', 'REF-CHILD');
        $child->forceFill(['catalog_parent_id' => $this->root->id, 'catalog_archived_at' => now()])->save();
        $presentation = DB::table('product_presentations')->insertGetId(['product_id' => $this->root->id, 'inventory_product_id' => $child->id, 'name' => 'Millar verde', 'sku' => 'PRES-CHILD', 'barcode' => 'BAR-PRES', 'multiplier_to_base' => 1, 'is_active' => true]);
        DB::table('product_csv_variants')->insert(['product_id' => $child->id, 'presentation_id' => $presentation, 'reference' => 'CSV-REF', 'barcode' => 'BAR-CSV', 'handle' => 'cometa', 'base_name' => 'Cometa', 'options' => '[]', 'sold_by_weight' => false, 'position' => 0]);
        $this->product('Estrella', 'OTHER-1');
    }

    private function product(string $name, string $sku): Product
    {
        $p = new Product;
        $p->forceFill(['name' => $name, 'description' => $name, 'sku' => $sku, 'product_role_id' => 1, 'unit' => 'pz'])->save();
        return $p;
    }

    public function test_name_and_each_reference_find_the_parent_without_duplicating_presentations(): void
    {
        foreach (['Cometa', 'ROOT-1', 'especial', 'REF-CHILD', 'Millar verde', 'PRES-CHILD', 'BAR-PRES', 'CSV-REF', 'BAR-CSV'] as $query) {
            $this->getJson('/api/products/catalog?'.http_build_query(['q' => $query]))->assertOk()
                ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $this->root->id);
        }
    }

    public function test_empty_query_restores_catalog_and_unknown_query_has_empty_results(): void
    {
        $this->getJson('/api/products/catalog?q=')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/products/catalog?q=desconocido')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/products/catalog?q=%20Cometa%20')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_search_pagination_preserves_the_query(): void
    {
        for ($i = 0; $i < 17; $i++) $this->product('Lote '.$i, 'LOTE-'.$i);
        $first = $this->getJson('/api/products/catalog?q=Lote')->assertOk()->assertJsonPath('total', 17)->assertJsonCount(15, 'data');
        $this->assertStringContainsString('q=Lote', $first->json('next_page_url'));
        $this->getJson('/api/products/catalog?q=Lote&page=2')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_search_validates_input_and_preserves_authorization(): void
    {
        $this->getJson('/api/products/catalog?'.http_build_query(['q' => str_repeat('a', 256)]))->assertUnprocessable();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.view']);
        $this->getJson('/api/products/catalog?q=Cometa')->assertForbidden();
    }
}
