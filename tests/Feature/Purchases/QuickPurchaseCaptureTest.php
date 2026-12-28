<?php

namespace Tests\Feature\Purchases;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\IntelligentInventory\StructuredCaptureClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuickPurchaseCaptureTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private int $presentation;

    private string $id;

    private string $base = '/inventory/operations/purchase-capture/';

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000188']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $roleId = DB::table('product_roles')->insertGetId(['name' => 'Decoración']);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Cinta cumpleaños', 'description' => 'Fixture', 'sku' => 'CINTA-QUICK', 'unit' => 'paquete', 'product_role_id' => $roleId, 'requires_document_review' => false, 'is_sellable' => true, 'purchase_cost' => '3.00'])->save();
        DB::table('public_catalog_entries')->insert(['product_id' => $this->product->id, 'active' => false, 'image_approved' => false, 'publication_state' => 'draft', 'non_regulated_offering' => true, 'authorization_reference' => 'NO_PIROTECNICO: Clasificación revisada', 'approved_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($this->product);
        DB::table('product_presentations')->where('id', $this->presentation)->update(['barcode' => '7500000100011']);
        $this->id = (string) Str::uuid();
        $this->actingAs($this->admin);
        Storage::fake('local');
    }

    private function newProduct(): array
    {
        return ['request_id' => (string) Str::uuid(), 'name' => 'Mantel nuevo', 'product_role_id' => $this->product->product_role_id,
            'presentation' => 'Paquete de 10', 'unit' => 'paquete', 'sku' => 'MANTEL-NUEVO',
            'classification_reason' => 'Mantel de papel para decoración', 'non_pyrotechnic_confirmed' => true];
    }

    public function test_product_can_be_created_selected_and_saved_without_stock_or_purchase_effects(): void
    {
        $data = $this->newProduct();
        $created = $this->postJson($this->base.'catalog', $data)->assertOk()->assertJsonPath('data.name', 'Mantel nuevo')->assertJsonPath('data.presentation', 'Paquete de 10')->json('data');
        $this->postJson($this->base.'catalog', $data)->assertOk()->assertJsonPath('data.id', $created['id']);
        $this->assertDatabaseCount('products', 2);
        $this->getJson($this->base.'catalog?q=MANTEL-NUEVO')->assertOk()->assertJsonPath('data.0.id', $created['id']);
        $this->save($this->body(['presentation_id' => $created['id'], 'name' => $created['name'], 'presentation' => $created['presentation']]));
        $this->assertDatabaseHas('public_catalog_entries', ['product_id' => $created['product_id'], 'publication_state' => 'draft', 'active' => false, 'approved_by' => $this->admin->id]);
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_product_creation_requires_classification_and_rejects_duplicate_sku_without_partial_writes(): void
    {
        $this->postJson($this->base.'catalog', array_replace($this->newProduct(), ['non_pyrotechnic_confirmed' => false]))->assertUnprocessable();
        $this->postJson($this->base.'catalog', array_replace($this->newProduct(), ['sku' => $this->product->sku]))->assertUnprocessable();
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_presentations', 1);
    }

    public function test_purchase_operator_cannot_bypass_catalog_creation_permissions(): void
    {
        $access = \Mockery::mock(\App\Services\Inventory\InventoryAccess::class)->makePartial();
        $access->shouldReceive('allows')->with(\Mockery::type(User::class), 'products.manage')->andReturn(false);
        $this->app->instance(\App\Services\Inventory\InventoryAccess::class, $access);
        $this->postJson($this->base.'catalog', $this->newProduct())->assertForbidden();
        $this->assertDatabaseCount('products', 1);
    }

    private function body(array $line = [], array $payload = []): array
    {
        return ['operation_id' => (string) Str::uuid(), 'revision' => 0, 'payload' => array_replace(['purchase_date' => '2026-12-28', 'supplier_name' => 'Proveedor prueba', 'expected_date' => null, 'warehouse_location_id' => null, 'tax' => '0.00', 'notes' => null, 'items' => [array_replace(['key' => (string) Str::uuid(), 'presentation_id' => $this->presentation, 'name' => 'Cinta cumpleaños', 'presentation' => 'Paquete', 'quantity' => '2', 'unit_cost' => '5.00', 'amount' => '10.00', 'source_description' => 'Cinta original a mano', 'reviewed' => true], $line)]], $payload)];
    }

    private function save(array $body = []): array
    {
        return $this->putJson($this->base.'drafts/'.$this->id, $body ?: $this->body())->assertOk()->json('data');
    }

    public function test_capture_page_does_not_load_the_catalog_and_search_supports_alias_sku_and_barcode(): void
    {
        $this->get('/panel/purchases/quick-capture')->assertOk()->assertSee('purchaseQuickCapture()', false)->assertDontSee('CINTA-QUICK');
        DB::table('inventory_product_aliases')->insert(['product_id' => $this->product->id, 'alias' => 'Listón de fiesta', 'normalized' => 'liston de fiesta', 'kind' => 'alias', 'active' => true, 'created_by' => $this->admin->id]);
        foreach (['cumpleaños', 'CINTA-QUICK', '7500000100011', 'Listón'] as $query) {
            $this->getJson($this->base.'catalog?q='.urlencode($query))->assertOk()->assertJsonPath('data.0.id', $this->presentation);
        }
        $this->getJson($this->base.'catalog?q=sincoincidencias')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_quick_capture_excludes_unclassified_or_regulated_products_in_search_and_forged_writes(): void
    {
        foreach ([['shots' => 10], ['shots' => null, 'caliber' => '1'], ['caliber' => null, 'requires_document_review' => true]] as $changes) {
            $this->product->forceFill($changes)->save();
            $this->getJson($this->base.'catalog?q=CINTA-QUICK')->assertOk()->assertJsonCount(0, 'data');
            $this->putJson($this->base.'drafts/'.$this->id, $this->body())->assertUnprocessable()->assertJsonPath('code', 'PURCHASE_NON_PYROTECHNIC_ONLY');
        }
        $this->assertDatabaseCount('purchase_capture_drafts', 0);
        $this->assertDatabaseCount('purchases', 0);
    }

    public function test_incomplete_draft_survives_reload_and_is_encrypted_without_purchase_or_stock_effects(): void
    {
        $body = $this->body(['quantity' => null, 'unit_cost' => null, 'amount' => null, 'reviewed' => false], ['purchase_date' => null, 'tax' => null]);
        $this->save($body);
        $this->getJson($this->base.'drafts/'.$this->id)->assertOk()->assertJsonPath('data.payload.items.0.unit_cost', null)->assertJsonPath('data.payload.tax', null);
        $this->assertStringNotContainsString('Proveedor prueba', DB::table('purchase_capture_drafts')->value('payload'));
        $this->postJson($this->base.'drafts/'.$this->id.'/confirm', ['revision' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_draft_retries_use_exact_operation_and_revision_conflicts_preserve_the_saved_payload(): void
    {
        $body = $this->body();
        $this->save($body);
        $this->putJson($this->base.'drafts/'.$this->id, $body)->assertOk()->assertJsonPath('data.revision', 1);
        $changed = $body;
        $changed['payload']['supplier_name'] = 'Otra captura';
        $this->putJson($this->base.'drafts/'.$this->id, $changed)->assertConflict();
        $changed['operation_id'] = (string) Str::uuid();
        $this->putJson($this->base.'drafts/'.$this->id, $changed)->assertConflict();
        $this->getJson($this->base.'drafts/'.$this->id)->assertJsonPath('data.payload.supplier_name', 'Proveedor prueba');
    }

    public function test_scope_is_server_owned_and_drafts_are_private_per_user_and_organization(): void
    {
        $this->save();
        config(['purchase_capture.organization' => 'otra-organizacion']);
        $this->getJson($this->base.'drafts/'.$this->id)->assertNotFound();
        $this->getJson($this->base.'drafts')->assertOk()->assertJsonCount(0, 'data');
        config(['purchase_capture.organization' => 'san-rafael']);
        $other = User::factory()->create(['role_id' => $this->admin->role_id, 'phone' => '3120000189']);
        $this->actingAs($other)->getJson($this->base.'drafts/'.$this->id)->assertNotFound();
        $this->putJson($this->base.'drafts/'.$this->id, $this->body())->assertNotFound();
    }

    public function test_confirmation_is_idempotent_preserves_presentations_and_does_not_receive_or_update_catalog_cost(): void
    {
        $this->save();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($this->base.'drafts/'.$this->id.'/confirm', ['revision' => 1, 'status' => 'received'])->assertOk()->assertJsonPath('data.purchase.status', 'ordered')->assertJsonPath('data.items.0.presentation_id', $this->presentation);
        }
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('operational_purchase_items', 1);
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame(10.0, (float) DB::table('purchases')->value('total'));
        $this->assertSame(3.0, (float) $this->product->fresh()->purchase_cost);
        $this->assertDatabaseHas('operational_purchase_items', ['source_description' => 'Cinta original a mano', 'presentation_id' => $this->presentation]);
    }

    public function test_amount_can_derive_cost_only_when_existing_two_decimal_rules_reproduce_it(): void
    {
        $this->save($this->body(['unit_cost' => null]));
        $this->postJson($this->base.'drafts/'.$this->id.'/confirm', ['revision' => 1])->assertOk()->assertJsonPath('data.purchase.status', 'ordered');
        $this->assertSame(5.0, (float) DB::table('operational_purchase_items')->value('unit_cost'));
        $this->id = (string) Str::uuid();
        $this->save($this->body(['quantity' => '3', 'unit_cost' => null, 'amount' => '10.00']));
        $this->postJson($this->base.'drafts/'.$this->id.'/confirm', ['revision' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('purchases', 1);
    }

    public function test_classification_is_revalidated_before_confirmation(): void
    {
        $this->save();
        DB::table('public_catalog_entries')->where('product_id', $this->product->id)->update(['non_regulated_offering' => false]);
        $this->postJson($this->base.'drafts/'.$this->id.'/confirm', ['revision' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('purchases', 0);
    }

    public function test_document_is_private_deduplicated_and_retained_after_confirmation(): void
    {
        $this->save();
        $file = UploadedFile::fake()->image('hoja.png', 20, 20);
        $this->postJson($this->base.'drafts/'.$this->id.'/attach', ['revision' => 1, 'document' => $file])->assertOk()->assertJsonPath('data.revision', 2);
        $this->postJson($this->base.'drafts/'.$this->id.'/attach', ['revision' => 1, 'document' => $file])->assertOk()->assertJsonPath('data.revision', 2);
        $this->get($this->base.'drafts/'.$this->id.'/document')->assertOk();
        $this->assertStringContainsString('private', $this->get($this->base.'drafts/'.$this->id.'/document')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $this->get($this->base.'drafts/'.$this->id.'/document')->headers->get('Cache-Control'));
        $this->postJson($this->base.'drafts/'.$this->id.'/confirm', ['revision' => 2])->assertOk();
        Storage::disk('local')->assertExists(DB::table('purchase_capture_drafts')->value('file_path'));
        $this->assertDatabaseHas('purchase_capture_drafts', ['id' => $this->id, 'purchase_id' => DB::table('purchases')->value('id')]);
    }

    public function test_vision_reuses_existing_client_but_requires_review_and_never_creates_a_purchase(): void
    {
        config(['purchase_capture.vision_enabled' => true, 'intelligent_inventory.api_key' => 'test-only']);
        $this->save();
        $this->postJson($this->base.'drafts/'.$this->id.'/attach', ['revision' => 1, 'document' => UploadedFile::fake()->image('hoja.png')])->assertOk();
        $client = \Mockery::mock(StructuredCaptureClient::class);
        $client->shouldReceive('interpret')->once()->andReturn(['supplier_name' => null, 'purchase_date' => null, 'warnings' => ['Verifica el costo'], 'items' => [['description' => 'Cinta cumpleaños', 'presentation' => null, 'quantity' => '2', 'unit_cost' => null, 'amount' => '10.00', 'needs_review' => true]]]);
        $this->app->instance(StructuredCaptureClient::class, $client);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($this->base.'drafts/'.$this->id.'/extract', ['revision' => 2])->assertOk()->assertJsonPath('data.supplier_name', null)->assertJsonPath('data.purchase_date', null)->assertJsonPath('data.items.0.match', null);
        }
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_missing_vision_configuration_and_unprivileged_access_fail_safely(): void
    {
        $this->save();
        $this->postJson($this->base.'drafts/'.$this->id.'/attach', ['revision' => 1, 'document' => UploadedFile::fake()->image('hoja.png')])->assertOk();
        $this->postJson($this->base.'drafts/'.$this->id.'/extract', ['revision' => 2])->assertUnprocessable()->assertJsonPath('code', 'PURCHASE_VISION_UNAVAILABLE');
        $role = Role::create(['name' => 'sin_compras', 'permissions_configured' => true]);
        $viewer = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000199']);
        $this->actingAs($viewer)->get('/panel/purchases/quick-capture')->assertForbidden();
        $this->getJson($this->base.'catalog?q=Cinta')->assertForbidden();
        $this->getJson($this->base.'drafts/'.$this->id)->assertForbidden();
    }

    public function test_unclassified_products_and_ambiguous_presentations_require_explicit_review(): void
    {
        DB::table('public_catalog_entries')->where('product_id', $this->product->id)->update(['non_regulated_offering' => false]);
        $this->putJson($this->base.'drafts/'.$this->id, $this->body())->assertUnprocessable();
        DB::table('public_catalog_entries')->where('product_id', $this->product->id)->update(['non_regulated_offering' => true]);
        $physical = $this->product->replicate();
        $physical->forceFill(['name' => 'Cinta cumpleaños caja', 'sku' => 'CINTA-CAJA', 'catalog_parent_id' => $this->product->id, 'catalog_handle' => null])->save();
        DB::table('product_presentations')->insert(['product_id' => $this->product->id, 'inventory_product_id' => $physical->id, 'name' => 'Caja', 'sku' => 'CINTA-CAJA', 'barcode' => '7500000100022', 'is_active' => true, 'multiplier_to_base' => 10, 'inventory_mode' => 'independent']);
        $this->postJson($this->base.'catalog/match', ['items' => [['description' => 'Cinta cumpleaños', 'presentation' => null]]])->assertOk()->assertJsonPath('data.0.status', 'review')->assertJsonCount(2, 'data.0.candidates');
        $this->postJson($this->base.'catalog/match', ['items' => [['description' => 'Cinta cumpleaños', 'presentation' => 'Caja']]])->assertOk()->assertJsonPath('data.0.status', 'identified')->assertJsonPath('data.0.candidates.0.product_id', $physical->id);
        $this->assertDatabaseCount('purchases', 0);
    }

    public function test_concurrent_vision_reservation_and_failed_extraction_do_not_duplicate_work_or_expose_provider_details(): void
    {
        $this->save();
        $this->postJson($this->base.'drafts/'.$this->id.'/attach', ['revision' => 1, 'document' => UploadedFile::fake()->image('hoja.png')])->assertOk();
        DB::table('purchase_capture_drafts')->where('id', $this->id)->update(['extracting_at' => now()]);
        $this->postJson($this->base.'drafts/'.$this->id.'/extract', ['revision' => 2])->assertConflict();
        DB::table('purchase_capture_drafts')->where('id', $this->id)->update(['extracting_at' => null]);
        config(['purchase_capture.vision_enabled' => true, 'intelligent_inventory.api_key' => 'test-only']);
        $client = \Mockery::mock(StructuredCaptureClient::class);
        $client->shouldReceive('interpret')->once()->andThrow(new \RuntimeException('provider-secret-private-text'));
        $this->app->instance(StructuredCaptureClient::class, $client);
        $response = $this->postJson($this->base.'drafts/'.$this->id.'/extract', ['revision' => 2])->assertStatus(503);
        $this->assertStringNotContainsString('provider-secret-private-text', $response->getContent());
        $this->assertNull(DB::table('purchase_capture_drafts')->value('extracting_at'));
        $this->assertDatabaseCount('purchases', 0);
    }

    public function test_same_original_in_two_drafts_creates_only_one_purchase(): void
    {
        $this->save();
        $file = UploadedFile::fake()->image('original.png', 20, 20);
        $first = $this->id;
        $this->postJson($this->base.'drafts/'.$first.'/attach', ['revision' => 1, 'document' => $file])->assertOk();
        $this->id = (string) Str::uuid();
        $this->save();
        $this->postJson($this->base.'drafts/'.$this->id.'/attach', ['revision' => 1, 'document' => $file])->assertOk();
        $this->postJson($this->base.'drafts/'.$first.'/confirm', ['revision' => 2])->assertOk();
        $this->postJson($this->base.'drafts/'.$this->id.'/confirm', ['revision' => 2])->assertUnprocessable();
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
