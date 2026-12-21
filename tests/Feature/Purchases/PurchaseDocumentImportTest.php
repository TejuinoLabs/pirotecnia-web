<?php

namespace Tests\Feature\Purchases;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Purchases\PurchaseDocumentParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PurchaseDocumentImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3121234567']);
        $this->actingAs($this->admin, 'api');
    }

    private function file(): UploadedFile
    {
        return new UploadedFile(base_path('tests/Fixtures/purchases/budget.pdf'), 'presupuesto.pdf', 'application/pdf', null, true);
    }

    private function products(): array
    {
        return array_map(fn ($item) => ['product_id' => app(ProductCatalogService::class)->save(['name' => $item['description'], 'product_role_id' => 1, 'unit' => 'pz'], $this->admin->id)['id']], app(PurchaseDocumentParser::class)->read($this->file()->getRealPath())['items']);
    }

    private function saleNoteFile(): UploadedFile
    {
        // Same layout/text order as supplier notes; no customer's PDF is stored in the repository.
        $pdf = new \FPDF;
        $pdf->AddPage();
        $pdf->SetFont('Arial', '', 10);
        foreach (explode("\n", $this->saleNoteText()) as $line) {
            $pdf->Cell(0, 5, $line, 0, 1);
        }

        return UploadedFile::fake()->createWithContent('nota-2456.pdf', $pdf->Output('S'));
    }

    private function saleNoteText(): string
    {
        return "CantProducto\tPrecio UnitarioImporte\n"
            ."80 Producto de prueba 1 (paquete) $130.68 $10,454.40\n"
            ."10 Producto de prueba 25 $73.64 $736.40\n"
            ."6 Producto de prueba 60 $78.30 $469.80\n"
            ."3 Producto de prueba 50 CM $230.00 $690.00\n"
            ."3 Producto de prueba 1 M $450.00 $1,350.00\n"
            ."3 Producto de prueba G $140.00 $420.00\n"
            ."3 Producto de prueba H $140.00 $420.00\n"
            ."Total $14,540.60\n-- Pagos --\nCredito -$14,540.60\n"
            ."Nota de Venta 2456\nColaborador: Operador de prueba\nCliente: Cliente de prueba\n"
            ."25 de noviembre de 2026\n11:15:37 AM\n"
            .'Total de Productos: 7 - Total de Articulos 108';
    }

    public function test_sale_notes_with_credit_summary_can_be_previewed_without_importing_payments_or_stock(): void
    {
        $preview = $this->postJson('/api/purchases/documents/preview', ['document' => $this->saleNoteFile()])
            ->assertOk()->assertJsonPath('document_type', 'Nota de venta')->assertJsonPath('document_number', '2456')
            ->assertJsonPath('purchase_date', '2026-11-25')->assertJsonPath('supplier_name', null)
            ->assertJsonPath('total', 14540.6)->assertJsonPath('tax', 0)->assertJsonCount(7, 'items');
        $this->assertEquals(108, array_sum(array_column($preview->json('items'), 'quantity')));
        $this->assertStringContainsString('no se registran automáticamente', $preview->json('warnings.0'));
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('purchase_receipts', 0);
    }

    public function test_sale_note_registration_preserves_its_origin_and_amounts_and_retries_reuse_the_purchase(): void
    {
        $preview = $this->postJson('/api/purchases/documents/preview', ['document' => $this->saleNoteFile()])->assertOk()->json();
        $items = array_map(fn ($item) => ['product_id' => app(ProductCatalogService::class)->save(['name' => $item['description'], 'product_role_id' => 1, 'unit' => 'pz'], $this->admin->id)['id']], $preview['items']);
        $payload = ['token' => $preview['token'], 'administrative_only' => true, 'tax_reviewed' => true, 'supplier_name' => 'Proveedor revisado', 'status' => 'ordered', 'items' => $items];
        $result = $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()
            ->assertJsonPath('purchase.total', 14540.6)->assertJsonPath('purchase.status', 'ordered');
        $this->assertStringContainsString('Importado de nota de venta 2456 PDF.', $result->json('purchase.observations'));
        $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()->assertJsonPath('purchase.id', $result->json('purchase.id'));
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('operational_purchase_items', 7);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('purchase_receipts', 0);
    }

    public function test_sale_notes_still_reject_inconsistent_amounts_and_document_summaries(): void
    {
        foreach (['Total $14,540.60' => 'Total $14,540.61', '$736.40' => '$736.41', 'Productos: 7' => 'Productos: 8', 'Articulos 108' => 'Articulos 109'] as $before => $after) {
            try {
                app(PurchaseDocumentParser::class)->parse(str_replace($before, $after, $this->saleNoteText()));
                $this->fail('Expected a validation error.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('document', $e->errors());
            }
        }
    }

    public function test_two_source_concepts_can_share_stock_without_merging_or_duplicating_receipts(): void
    {
        $preview = $this->postJson('/api/purchases/documents/preview', ['document' => $this->saleNoteFile()])->assertOk()->json();
        $mappings = [];
        foreach ($preview['items'] as $index => $line) {
            $mappings[] = $index === 6 ? $mappings[5] : ['product_id' => app(ProductCatalogService::class)->save(['name' => $line['description'], 'product_role_id' => 1, 'unit' => 'c/25', 'tracks_inventory' => true], $this->admin->id)['id']];
        }
        $payload = ['token' => $preview['token'], 'administrative_only' => true, 'tax_reviewed' => true, 'supplier_name' => 'Proveedor verificado', 'status' => 'ordered', 'items' => $mappings];
        $result = $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()->assertJsonPath('purchase.total', 14540.6)->assertJsonCount(7, 'items');
        $purchase = $result->json('purchase.id');
        $shared = array_slice($result->json('items'), 5);
        $this->assertSame($shared[0]['product_id'], $shared[1]['product_id']);
        $this->assertNotSame($shared[0]['id'], $shared[1]['id']);
        $this->assertSame('Producto de prueba G', $shared[0]['source_description']);
        $this->assertSame('Producto de prueba H', $shared[1]['source_description']);
        foreach ($shared as $line) {
            $this->assertEquals(3, $line['quantity']);
            $this->assertEquals(140, $line['unit_cost']);
        }
        $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()->assertJsonPath('purchase.id', $purchase);
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('inventory_movements', 0);
        $location = InventoryData::insert('inventory_locations', ['name' => 'Existencia compartida', 'code' => 'SHARED', 'type' => 'warehouse']);
        $receipt = ['warehouse_location_id' => $location, 'items' => array_map(fn ($line) => ['purchase_item_id' => $line['id'], 'quantity' => 3], $shared)];
        $this->postJson('/api/purchases/'.$purchase.'/receive', ['warehouse_location_id' => $location, 'items' => [$receipt['items'][0], $receipt['items'][0]]])->assertUnprocessable();
        $this->assertDatabaseCount('purchase_receipts', 0);
        $key = (string) \Illuminate\Support\Str::uuid();
        $first = $this->withHeader('Idempotency-Key', $key)->postJson('/api/purchases/'.$purchase.'/receive', $receipt)->assertOk()->assertJsonPath('purchase.status', 'partial');
        $this->withHeader('Idempotency-Key', $key)->postJson('/api/purchases/'.$purchase.'/receive', $receipt)->assertOk()->assertJsonPath('receipt_id', $first->json('receipt_id'));
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $mappings[5]['product_id'], 'location_id' => $location, 'quantity' => 6]);
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseCount('purchase_receipt_items', 2);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_reads_the_sample_and_matches_only_unambiguous_active_catalog_products(): void
    {
        $product = app(ProductCatalogService::class)->save(['name' => 'Quark', 'product_role_id' => 1, 'unit' => 'pz'], $this->admin->id);
        $preview = $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertOk()
            ->assertJsonPath('purchase_date', '2026-10-17')->assertJsonPath('supplier_name', null)
            ->assertJsonPath('total', 88204.6)->assertJsonCount(11, 'items')->assertJsonPath('items.0.product_id', $product['id'])
            ->assertJsonPath('items.1.product_id', null)->assertJsonPath('items.8.unit_cost', 620.4);
        $this->assertEquals(152, array_sum(array_column($preview->json('items'), 'quantity')));
        $this->assertDatabaseCount('purchases', 0);
        Storage::disk('local')->assertExists(DB::table('purchase_document_imports')->value('path'));
        Product::whereKey($product['id'])->update(['active' => false]);
        $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertOk()->assertJsonPath('items.0.product_id', null)->assertJsonPath('token', $preview->json('token'));
        $this->assertDatabaseCount('purchase_document_imports', 1);
    }

    public function test_registration_keeps_extracted_amounts_and_retries_do_not_duplicate_stock(): void
    {
        $items = $this->products();
        $location = InventoryData::insert('inventory_locations', ['name' => 'Principal', 'code' => 'MAIN', 'type' => 'warehouse']);
        $token = $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertOk()->json('token');
        $items[0]['quantity'] = 999;
        $items[0]['unit_cost'] = 0;
        $payload = ['token' => $token, 'supplier_name' => 'Proveedor confirmado', 'status' => 'received', 'warehouse_location_id' => $location, 'items' => $items];
        $purchase = $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()->assertJsonPath('purchase.total', 88204.6)->assertJsonPath('purchase.status', 'received')->json('purchase.id');
        $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()->assertJsonPath('purchase.id', $purchase);
        $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertOk()->assertJsonPath('purchase_id', $purchase);
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $items[0]['product_id'], 'location_id' => $location, 'quantity' => 24]);
        $this->assertDatabaseHas('operational_purchase_items', ['purchase_id' => $purchase, 'product_id' => $items[0]['product_id'], 'quantity' => 24, 'unit_cost' => 427]);
    }

    public function test_administrative_wizard_requires_tax_review_and_never_confirms_physical_receipt(): void
    {
        $items = $this->products();
        $preview = $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertOk()->assertJsonPath('tax_status', 'not_itemized');
        $payload = ['token' => $preview->json('token'), 'administrative_only' => true, 'supplier_name' => 'Proveedor revisado', 'status' => 'ordered', 'items' => $items];
        $this->postJson('/api/purchases/documents/import', $payload)->assertUnprocessable()->assertJsonValidationErrors('tax_reviewed');
        $this->postJson('/api/purchases/documents/import', [...$payload, 'tax_reviewed' => true, 'status' => 'received'])->assertUnprocessable();
        $result = $this->postJson('/api/purchases/documents/import', [...$payload, 'tax_reviewed' => true])->assertCreated()->assertJsonPath('purchase.status', 'ordered');
        $this->assertStringContainsString('impuestos no desglosados', $result->json('purchase.observations'));
        $this->assertDatabaseCount('purchase_receipts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->postJson('/api/purchases/documents/import', [...$payload, 'tax_reviewed' => true])->assertCreated()->assertJsonPath('purchase.id', $result->json('purchase.id'));
        $this->assertDatabaseCount('purchases', 1);
    }

    public function test_pending_import_requires_supplier_and_all_catalog_mappings_and_does_not_move_stock(): void
    {
        $items = $this->products();
        $token = $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertOk()->json('token');
        $payload = ['token' => $token, 'status' => 'ordered', 'items' => $items];
        $this->postJson('/api/purchases/documents/import', $payload)->assertUnprocessable()->assertJsonValidationErrors('supplier_name');
        $payload['supplier_name'] = 'Proveedor';
        $missing = $payload;
        array_pop($missing['items']);
        $this->postJson('/api/purchases/documents/import', $missing)->assertUnprocessable();
        $this->assertDatabaseCount('purchases', 0);
        $this->postJson('/api/purchases/documents/import', $payload)->assertCreated()->assertJsonPath('purchase.status', 'ordered');
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_document_routes_require_purchase_creation_permission_and_validate_files(): void
    {
        $this->postJson('/api/purchases/documents/preview', ['document' => UploadedFile::fake()->create('bad.txt', 1, 'text/plain')])->assertUnprocessable();
        $this->postJson('/api/purchases/documents/preview', ['document' => UploadedFile::fake()->createWithContent('broken.pdf', '%PDF-1.4 invalid')])->assertUnprocessable();
        DB::table('roles')->insert(['id' => 2, 'name' => 'management', 'description' => 'Dirección']);
        $user = User::factory()->create(['role_id' => 2, 'phone' => '3129999999']);
        $this->actingAs($user, 'api');
        $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertForbidden();
        $this->postJson('/api/purchases/documents/import', [])->assertForbidden();
        $this->assertDatabaseCount('purchase_document_imports', 0);
    }

    public function test_rejects_inconsistent_totals_and_unreadable_formats(): void
    {
        $text = (new \Smalot\PdfParser\Parser)->parseFile($this->file()->getRealPath())->getText();
        foreach ([str_replace('88,204.60', '88,204.61', $text), str_replace('10,248.00', '10,249.00', $text), str_replace('Productos: 11', 'Productos: 12', $text), 'Documento escaneado'] as $invalid) {
            try {
                app(PurchaseDocumentParser::class)->parse($invalid);
                $this->fail('Expected a validation error.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('document', $e->errors());
            }
        }
    }

    public function test_purchasing_can_create_and_select_a_product_without_leaving_the_import_and_retries_reuse_it(): void
    {
        DB::table('roles')->insert(['id' => 3, 'name' => 'purchasing', 'description' => 'Compras']);
        $buyer = User::factory()->create(['role_id' => 3, 'phone' => '3128888888']);
        $this->actingAs($buyer, 'api');
        $preview = $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertOk()->json();
        $items = [];
        foreach ($preview['items'] as $index => $item) {
            $payload = ['token' => $preview['token'], 'line_index' => $index, 'name' => $item['description'], 'unit' => 'pz', 'product_role_id' => 1];
            $product = $this->postJson('/api/purchases/documents/products', $payload)->assertCreated()->assertJsonPath('name', $item['description'])->json();
            $this->assertEquals($item['unit_cost'], $product['purchase_cost']);
            $this->postJson('/api/purchases/documents/products', [...$payload, 'name' => '  '.mb_strtolower($item['description']).'  '])->assertCreated()->assertJsonPath('id', $product['id']);
            $items[] = ['product_id' => $product['id']];
        }
        $this->assertDatabaseCount('products', 11);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->postJson('/api/purchases/documents/import', ['token' => $preview['token'], 'supplier_name' => 'Proveedor', 'status' => 'ordered', 'items' => $items])->assertCreated()->assertJsonPath('purchase.total', 88204.6);
        $this->postJson('/api/purchases/documents/products', $payload)->assertUnprocessable();
    }

    public function test_inline_creation_requires_a_pending_document_valid_line_and_purchase_permission(): void
    {
        $token = $this->postJson('/api/purchases/documents/preview', ['document' => $this->file()])->assertOk()->json('token');
        $payload = ['token' => $token, 'line_index' => 99, 'name' => 'Nuevo', 'unit' => 'pz', 'product_role_id' => 1];
        $this->postJson('/api/purchases/documents/products', $payload)->assertUnprocessable();
        $this->postJson('/api/purchases/documents/products', [...$payload, 'line_index' => 0, 'name' => ' '])->assertUnprocessable();
        $this->postJson('/api/purchases/documents/products', [...$payload, 'line_index' => 0, 'product_role_id' => 999])->assertUnprocessable();
        $this->postJson('/api/purchases/documents/products', [...$payload, 'line_index' => 0, 'token' => (string) \Illuminate\Support\Str::uuid()])->assertNotFound();
        DB::table('roles')->insert(['id' => 2, 'name' => 'management', 'description' => 'Dirección']);
        $user = User::factory()->create(['role_id' => 2, 'phone' => '3129999999']);
        $this->actingAs($user, 'api')->postJson('/api/purchases/documents/products', [...$payload, 'line_index' => 0])->assertForbidden();
        $this->assertDatabaseCount('products', 0);
    }
}
