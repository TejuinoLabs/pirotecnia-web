<?php

namespace Tests\Feature\Products;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Products\ProductAuthoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductDecorationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550710']);
        DB::table('product_roles')->insert(['id' => 7, 'name' => 'Materiales']);
        $this->actingAs($this->admin, 'api');
    }

    private function product(array $extra = []): array
    {
        return app(ProductCatalogService::class)->save($extra + ['name' => 'Guirnalda de papel', 'unit' => 'pz', 'product_role_id' => 7], $this->admin->id);
    }

    public function test_migration_defaults_existing_products_to_false_without_reclassification(): void
    {
        $migration = require database_path('migrations/2026_12_27_000001_add_is_decoration_to_products.php');
        $migration->down();
        try {
            $id = DB::table('products')->insertGetId(['name' => 'Artículo anterior', 'unit' => 'pz', 'description' => '', 'product_role_id' => 7, 'requires_document_review' => true]);
        } finally {
            $migration->up();
        }
        $this->assertFalse(Product::findOrFail($id)->is_decoration);
        $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Artículo anterior', 'requires_document_review' => true]);
    }

    public function test_boolean_field_can_be_saved_and_omitted_without_altering_document_requirements(): void
    {
        $row = $this->product();
        $this->assertFalse($row['is_decoration']);
        $row = app(ProductCatalogService::class)->save(['is_decoration' => true], $this->admin->id, $row['id']);
        $this->assertTrue($row['is_decoration']);
        $requirement = $row['requires_document_review'];
        $row = app(ProductCatalogService::class)->save(['description' => 'Papel decorativo'], $this->admin->id, $row['id']);
        $this->assertTrue($row['is_decoration']);
        $this->assertEquals($requirement, $row['requires_document_review']);
        $row = app(ProductCatalogService::class)->save(['is_decoration' => false], $this->admin->id, $row['id']);
        $this->assertFalse($row['is_decoration']);
        $this->assertDatabaseCount('pos_payment_intents', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_editor_saves_classification_with_existing_version_and_audit_controls(): void
    {
        $row = $this->product();
        $context = app(ProductAuthoringService::class)->project($this->admin, $row['id']);
        $this->assertFalse($context['sections']['classification']['is_decoration']);
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $context['versions']['classification'], 'data' => ['is_decoration' => true]];
        $path = '/api/products/authoring/'.$row['id'].'/classification';
        $this->putJson($path, $body)->assertOk()->assertJsonPath('data.sections.classification.is_decoration', true);
        $this->putJson($path, $body)->assertOk();
        $audits = DB::table('inventory_audits')->where('entity_type', 'product')->where('entity_id', $row['id'])->where('action', 'product_updated')->get();
        $this->assertCount(1, $audits);
        $this->assertTrue(json_decode($audits[0]->new_values, true)['is_decoration']);
        $this->assertFalse(json_decode($audits[0]->old_values, true)['is_decoration']);
        $body['request_id'] = (string) Str::uuid();
        $this->putJson($path, $body)->assertUnprocessable();
    }

    public function test_invalid_values_and_unprivileged_updates_are_rejected(): void
    {
        $row = $this->product();
        $context = app(ProductAuthoringService::class)->project($this->admin, $row['id']);
        $path = '/api/products/authoring/'.$row['id'].'/classification';
        $body = ['request_id' => (string) Str::uuid(), 'expected_version' => $context['versions']['classification'], 'data' => ['is_decoration' => 'anything']];
        $this->putJson($path, $body)->assertUnprocessable()->assertJsonValidationErrors('is_decoration');
        $role = Role::create(['name' => 'decoration_reader', 'permissions_configured' => true]);
        $reader = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550711']);
        $body['data']['is_decoration'] = true;
        $this->actingAs($reader, 'api')->putJson($path, $body)->assertForbidden();
        $this->assertFalse(Product::findOrFail($row['id'])->is_decoration);
    }
}
