<?php

// Extends the isolated P0 fixture, never the configured business database.
require __DIR__.'/seed-pos-continuity.php';
$fixture = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
foreach ($ids as $i => $id) {
    $p = App\Models\Product::findOrFail($id);
    if ($i >= 7 && $i < 35) {
        app(App\Services\Cashier\PosPriceService::class)->saveMissing($p, $publicType, ['price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => $i === 7 ? '100000.00' : ($i === 8 ? '0.50' : '25.00')]);
    }
}
foreach ([[$ids[0], 3], [$ids[1], 2]] as [$root,$count]) {
    if ($root === $ids[1]) {
        app(App\Services\Products\ProductPresentationCatalog::class)->createBasic($admin, $root, ['request_id' => (string) Illuminate\Support\Str::uuid()]);
    }
    for ($i = 0; $i < $count; $i++) {
        $sku = 'UX-'.$root.'-'.$i;
        app(App\Services\Products\ProductPresentationCatalog::class)->save($admin, $root, ['name' => 'c/'.(($i + 1) * 10), 'sku' => $sku, 'price' => '25.00', 'unit' => 'caja', 'is_active' => true, 'is_sellable' => true, 'tracks_inventory' => false, 'requires_document_review' => false]);
        app(App\Services\Cashier\PosPriceService::class)->saveMissing(App\Models\Product::where('sku', $sku)->firstOrFail(), $publicType, ['price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => '25.00']);
    }
}
Illuminate\Support\Facades\DB::table('products')->where('id', $ids[2])->update(['name' => 'Abejorrín especial para celebración de temporada con nombre de producto extenso', 'catalog_name' => 'Abejorrín especial para celebración de temporada con nombre de producto extenso']);
$fixture['build'] = '/private/tmp/psr-pos-ux-build';
file_put_contents($manifest, json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

// A real eligible promotion exercises only the existing promotion engine in this private fixture.
Illuminate\Support\Facades\DB::table('products')->where('id', $ids[2])->update(['purchase_cost' => '1.00']);
Illuminate\Support\Facades\DB::table('promotion_items')->insert(['product_id' => $ids[2], 'classification' => 'nonregulated_merchandise', 'reason' => 'Accesorio sintético de aceptación UI', 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
app(App\Services\Promotions\PromotionRedemptionService::class)->rebuild();
app(App\Services\Promotions\PromotionConfiguration::class)->save($admin, ['name' => 'Beneficio UI sintético', 'version' => 0, 'publication_state' => 'active', 'priority' => 1, 'configuration' => ['title' => 'UX10', 'channels' => ['pos'], 'product_ids' => [$ids[2]], 'account_requirement' => 'any', 'discount_type' => 'percent', 'discount_value' => 1000, 'minimum_subtotal_cents' => 0, 'minimum_margin_bps' => 0, 'stacking' => 'exclusive', 'automatic' => false, 'code' => 'UX10', 'with_manual_discount' => false, 'placements' => ['cart']]]);
