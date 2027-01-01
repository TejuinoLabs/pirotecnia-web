<?php

// All records belong to the new disposable SQLite harness, never the business database.
ob_start();
require __DIR__.'/create-event-operations-fixture.php';
ob_end_clean();
$location = App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Caja de pruebas de cobro', 'code' => 'SALE-UI', 'type' => 'warehouse']);
$product = App\Models\Product::forceCreate(['name' => 'Artículo de prueba de cobro', 'sku' => 'SALE-UI-1', 'description' => 'Datos sintéticos', 'unit' => 'pz', 'sale_price' => '10.00', 'product_role_id' => 1, 'active' => true, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false]);
app(App\Services\Inventory\InventoryMovementService::class)->record($product->id, 10, null, $location, 'adjustment_in', $actor->id, 'Saldo sintético');
$sale = app(App\Services\Cashier\CashierService::class)->create($actor, ['request_id' => (string) Illuminate\Support\Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente sintético', 'warehouse_location_id' => $location, 'method' => 'cash', 'cash_received_cents' => 1000, 'items' => [['product_id' => $product->id, 'quantity' => '1']]]);
$fixture = json_decode(file_get_contents($eventFixtureManifest), true, flags: JSON_THROW_ON_ERROR);
$fixture['sale_payment'] = ['sale' => $sale['sale']['id'], 'product' => $product->id, 'location' => $location];
file_put_contents($eventFixtureManifest, json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $fixture['sale_payment']], JSON_THROW_ON_ERROR).PHP_EOL;
