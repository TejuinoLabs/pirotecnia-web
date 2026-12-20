<?php

require __DIR__.'/seed-pos-scoped-access.php';
$fixture = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$publicType = App\Services\Inventory\InventoryData::insert('client_types', ['name' => 'Público general', 'description' => 'Tarifa sintética']);
$client = App\Services\Inventory\InventoryData::insert('clients', ['name' => 'Puesto híbrido sintético', 'phone' => '3125550199', 'client_type_id' => $publicType, 'active' => true]);
$p = new App\Models\Product;
$p->forceFill(['name' => 'Mercancía híbrida de prueba', 'description' => 'Solo fixture aislado', 'sku' => 'HYBRID-TEST', 'unit' => 'pza', 'product_role_id' => $role, 'sale_price' => '100.00', 'requires_document_review' => false, 'tracks_inventory' => true, 'is_sellable' => true])->save();
app(App\Services\Inventory\InventoryMovementService::class)->record($p->id, 1000, null, $matriz, 'adjustment_in', $admin->id, 'Stock de prueba híbrida');
app(App\Services\Cashier\PosPriceService::class)->saveMissing($p, $publicType, ['price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => '100.00']);
$account = app(App\Services\Commercial\ConsignmentService::class)->create($cashier, ['request_id' => (string) Illuminate\Support\Str::uuid(), 'client_id' => $client, 'location_id' => $matriz, 'kind' => 'stand', 'year' => (int) date('Y'), 'name' => 'Diciembre sintético']);
$fixture['hybrid'] = ['season' => $account['summary']['id'], 'client' => $client, 'product' => $p->id];
$fixture['build'] = '/private/tmp/psr-hybrid-build';
file_put_contents($manifest, json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
