<?php

require __DIR__.'/seed-pos-accounts.php';
$fixture = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$ids = [];
for ($i = 0; $i < 40; $i++) {
    $product = new App\Models\Product;
    $product->forceFill(['name' => 'Artículo sintético P0 '.($i + 1), 'sku' => 'P0-SYNTH-'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT), 'description' => 'Solo aceptación local P0', 'unit' => 'pza', 'product_role_id' => $role, 'sale_price' => $i < 7 ? '192.00' : '0.00', 'requires_document_review' => false, 'tracks_inventory' => false, 'is_sellable' => true])->save();
    if ($i < 7) {
        app(App\Services\Cashier\PosPriceService::class)->saveMissing($product, $publicType, ['price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => '192.00']);
    }
    $ids[] = $product->id;
}
// One real grouped product permits presentation changes during the stress workload.
app(App\Services\Products\ProductPresentationCatalog::class)->createBasic($admin, $ids[0], ['request_id' => (string) Illuminate\Support\Str::uuid()]);
app(App\Services\Products\ProductPresentationCatalog::class)->save($admin, $ids[0], ['name' => 'Caja sintética', 'sku' => 'P0-SYNTH-BOX', 'price' => '960.00', 'unit' => 'caja', 'is_active' => true, 'is_sellable' => true, 'tracks_inventory' => false, 'requires_document_review' => false]);
$alternate = App\Models\Product::where('sku', 'P0-SYNTH-BOX')->firstOrFail();
app(App\Services\Cashier\PosPriceService::class)->saveMissing($alternate, $publicType, ['price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => '960.00']);
$password = Illuminate\Support\Str::random(32);
$roleId = App\Models\Role::where('canonical_key', 'general_admin')->value('id');
$legacy = App\Models\User::factory()->create(['name' => 'Operador P0 legado sintético', 'email' => 'p0-legacy@fixture.test', 'phone' => '3125550338', 'password' => $password, 'role_id' => $roleId, 'authorization_version' => 2]);
Illuminate\Support\Facades\DB::table('authorization_role_assignments')->insert(['user_id' => $legacy->id, 'role_id' => $roleId, 'scope_type' => 'global', 'scope_id' => null, 'granted_by' => $admin->id, 'reason' => 'Aceptación local P0', 'request_id' => (string) Illuminate\Support\Str::uuid(), 'payload_hash' => str_repeat('0', 64)]);
$fixture['p0'] = ['products' => $ids, 'alternate_product' => $alternate->id, 'legacy' => ['email' => $legacy->email, 'password' => $password]];
$fixture['build'] = '/private/tmp/psr-p0-build';
file_put_contents($manifest, json_encode($fixture, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
