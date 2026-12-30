<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class CashierReceiptPdfTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private int $product;

    private int $location;

    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => 1, 'phone' => '3120000000']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $p = new Product;
        $p->forceFill(['name' => 'Abejita', 'description' => '', 'sku' => 'PDF-1', 'unit' => 'c/25', 'product_role_id' => 1, 'requires_document_review' => false, 'is_sellable' => true, 'tracks_inventory' => false, 'sale_price' => '95.00'])->save();
        $this->product = $p->id;
        $this->location = InventoryData::insert('inventory_locations', ['name' => 'Punto de prueba', 'code' => 'PDF-LOC', 'type' => 'warehouse']);
        $this->actingAs($this->actor, 'api');
    }

    private function sale(array $extra = []): array
    {
        return $this->postJson('/api/cashier/sales', array_replace(['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente de prueba', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $this->product, 'quantity' => '2']]], $extra))->assertCreated()->json('data');
    }

    public function test_pdf_matches_template_and_preserves_confirmed_prices_and_customer_snapshot(): void
    {
        $sale = $this->sale(['client_address' => 'Calle de prueba 123', 'client_phone' => '3120000000', 'client_permit' => 'PG-PRUEBA', 'items' => [['product_id' => $this->product, 'quantity' => '2', 'unit_weight_kg' => '0.250']]]);
        Product::whereKey($this->product)->update(['name' => 'Nombre cambiado', 'sale_price' => 999]);
        $url = '/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf';
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $text = (new Parser)->parseContent($response->getContent())->getText();
        foreach (['Nota de venta No', $sale['receipt']['folio'], 'Cliente de prueba', 'Calle de prueba 123', 'PG-PRUEBA', 'Abejita', '190.00', '95.00', 'Peso total Kg', '0.250', '0.500', 'PG SEDENA 2610'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringNotContainsString('Nombre cambiado', $text);
        $this->assertSame('0.500', $sale['receipt']['items'][0]['total_weight_kg']);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->get($url)->assertOk();
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_current_notice_and_rfc_appear_on_old_and_new_receipts_without_replacing_the_recorded_issuer(): void
    {
        $sale = $this->sale();
        $receipt = $sale['receipt'];
        unset($receipt['issuer']['rfc']);
        $receipt['issuer']['name'] = 'Emisor registrado';
        DB::table('cashier_receipts')->where('sale_id', $sale['sale']['id'])->update(['receipt' => json_encode($receipt)]);
        foreach ([false, true] as $newReceipt) {
            if ($newReceipt) {
                $sale = $this->sale();
            }
            $response = $this->get('/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf')->assertOk();
            $pdf = (new Parser)->parseContent($response->getContent());
            foreach ($pdf->getPages() as $page) {
                $text = preg_replace('/\s+/u', ' ', $page->getText());
                $this->assertStringContainsString('RFC: '.config('cashier_receipt.issuer.rfc'), $text);
                $this->assertStringContainsString(config('cashier_receipt.notice'), $text);
            }
            $this->assertStringContainsString($newReceipt ? config('cashier_receipt.issuer.name') : 'Emisor registrado', $pdf->getText());
            file_put_contents('/private/tmp/psr-cashier-receipt-'.($newReceipt ? 'new' : 'old').'.pdf', $response->getContent());
        }
    }

    public function test_pdf_uses_same_owner_and_location_scope_and_rejects_missing_receipts(): void
    {
        $sale = $this->sale();
        $cashier = User::factory()->create(['role_id' => Role::where('name', 'cashier')->value('id'), 'phone' => '3120000001']);
        DB::table('authorization_scopes')->insert(['user_id' => $cashier->id, 'kind' => 'sale_location', 'resource_id' => $this->location]);
        $this->actingAs($cashier, 'api')->getJson('/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf')->assertNotFound();
        $this->actingAs($this->actor, 'api')->getJson('/api/cashier/sales/999999/receipt.pdf')->assertNotFound();
        DB::table('inventory_locations')->where('id', $this->location)->update(['active' => false]);
        $this->getJson('/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf')->assertNotFound();
    }

    public function test_old_receipts_without_customer_snapshot_and_cancelled_sales_can_be_reprinted(): void
    {
        $sale = $this->sale();
        $receipt = $sale['receipt'];
        unset($receipt['customer'], $receipt['issuer']);
        DB::table('cashier_receipts')->where('sale_id', $sale['sale']['id'])->update(['receipt' => json_encode($receipt)]);
        DB::table('sales')->where('id', $sale['sale']['id'])->update(['status' => 'cancelled']);
        $response = $this->get('/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf')->assertOk();
        $text = (new Parser)->parseContent($response->getContent())->getText();
        $this->assertStringContainsString('CANCELADA', $text);
        $this->assertStringContainsString('Cliente de prueba', $text);
    }

    public function test_fifty_lines_paginate_with_headers_and_keep_every_confirmed_item(): void
    {
        $items = [];
        for ($i = 1; $i <= 50; $i++) {
            $p = new Product;
            $p->forceFill(['name' => 'Artículo comprobación '.$i, 'description' => '', 'sku' => 'MANY-'.$i, 'unit' => 'c/25', 'product_role_id' => 1, 'requires_document_review' => false, 'is_sellable' => true, 'tracks_inventory' => false, 'sale_price' => '95.00'])->save();
            $items[] = ['product_id' => $p->id, 'quantity' => '2'];
        }
        $sale = $this->sale(['items' => $items]);
        $response = $this->get('/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf')->assertOk();
        $pdf = (new Parser)->parseContent($response->getContent());
        $this->assertGreaterThan(1, count($pdf->getPages()));
        $this->assertLessThanOrEqual(4, count($pdf->getPages()));
        $text = preg_replace('/\s+/u', ' ', $pdf->getText());
        foreach (range(1, 50) as $i) {
            $this->assertStringContainsString('Artículo comprobación '.$i, $text);
        }
        $this->assertStringContainsString('9,500.00', $text);
        foreach ($pdf->getPages() as $page) {
            $this->assertStringContainsString($sale['receipt']['folio'], $page->getText());
            $this->assertStringContainsString('PG SEDENA 2610', $page->getText());
        }
    }

    public function test_invalid_weights_do_not_create_sales_or_receipts(): void
    {
        foreach (['-1', '1.1234', 'NaN'] as $weight) {
            $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $this->product, 'quantity' => '2', 'unit_weight_kg' => $weight]]])->assertUnprocessable();
        }
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cashier_receipts', 0);
    }

    public function test_decimal_total_sale_weight_is_printed_once_and_shared_without_per_product_weights(): void
    {
        $sale = $this->sale(['total_weight_kg' => '2.75']);
        $this->assertSame('2.750', $sale['receipt']['total_weight_kg']);
        $pdf = $this->get('/api/cashier/sales/'.$sale['sale']['id'].'/receipt.pdf')->assertOk();
        $text = preg_replace('/\s+/u', ' ', (new Parser)->parseContent($pdf->getContent())->getText());
        $this->assertStringContainsString('Peso total: 2.750 kg', $text);
        $this->assertStringNotContainsString('Peso total Kg', $text);
        $this->assertSame(1, substr_count($text, '2.750'));
        $link = $this->postJson('/api/cashier/receipt-share', ['type' => 'sale', 'id' => (string) $sale['sale']['id']])->assertOk()->json('data.url');
        $this->get($link)->assertOk()->assertSee('Peso total de la venta: 2.750 kg');
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_invalid_total_sale_weights_are_rejected_before_creating_a_sale(): void
    {
        foreach (['-1', '1.1234', 'NaN', '100000'] as $weight) {
            $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente', 'warehouse_location_id' => $this->location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'total_weight_kg' => $weight, 'items' => [['product_id' => $this->product, 'quantity' => '2']]])->assertUnprocessable()->assertJsonValidationErrors('total_weight_kg');
        }
        $this->assertDatabaseCount('sales', 0);
    }
}
