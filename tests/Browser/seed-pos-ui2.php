<?php

require __DIR__.'/seed-pos-ux.php';
$fixture = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$p = new App\Models\Product;
$p->forceFill(['name' => 'Bola de humo sintética UI2', 'sku' => 'UI2-BASE', 'description' => 'Aceptación visual aislada', 'unit' => 'pza', 'product_role_id' => $role, 'sale_price' => '3.00', 'purchase_cost' => '1.00', 'tracks_inventory' => false, 'is_sellable' => true, 'requires_document_review' => false])->save();
app(App\Services\Products\ProductPresentationCatalog::class)->createBasic($admin, $p->id, ['request_id' => (string) Illuminate\Support\Str::uuid()]);
app(App\Services\Cashier\PosPriceService::class)->saveMissing($p, $publicType, ['price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => '3.00']);
$units = [$p->id => 1];
foreach ([[10, '25.00'], [100, '200.00']] as [$amount,$price]) {
    $sku = 'UI2-'.$amount;
    app(App\Services\Products\ProductPresentationCatalog::class)->save($admin, $p->id, ['name' => 'c/'.$amount, 'sku' => $sku, 'price' => $price, 'unit' => 'paquete', 'is_active' => true, 'is_sellable' => true, 'tracks_inventory' => false, 'requires_document_review' => false]);
    $child = App\Models\Product::where('sku', $sku)->firstOrFail();
    app(App\Services\Cashier\PosPriceService::class)->saveMissing($child, $publicType, ['price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => $price]);
    $units[$child->id] = $amount;
}
$fixture['ui2'] = ['root' => $p->id, 'units' => $units];
$fixture['build'] = '/private/tmp/psr-ui2-build';
file_put_contents($manifest, json_encode($fixture,JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
