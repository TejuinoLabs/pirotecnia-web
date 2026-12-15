<?php

// Extends the guarded, disposable SQLite fixture. Never use with operational databases.
require __DIR__.'/seed-pos-improvements.php';
$user->forceFill(['email' => 'customer@example.test', 'email_verified_at' => now(), 'status' => 'active'])->save();
$catalog = app(App\Services\PublicCatalog\PublicCatalogService::class);
$result = $catalog->receive(['request_id' => (string) Illuminate\Support\Str::uuid(), 'name' => 'Cliente de prueba', 'phone' => '3125550010', 'email' => 'customer@example.test', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => 1, 'quantity' => 2]]]);
$product = new App\Models\Product;
$product->forceFill(['name' => 'Accesorio exclusivo de prueba', 'description' => 'Solo disponible para una solicitud autorizada.', 'sku' => 'PRIVATE-003', 'unit' => 'pz', 'sale_price' => '95.00', 'product_role_id' => 1, 'is_sellable' => true, 'requires_document_review' => false])->save();
$presentation = app(App\Services\Cashier\PosPriceService::class)->presentation($product);
$family = App\Services\Inventory\InventoryData::insert('product_families', ['name' => 'Accesorios exclusivos', 'normalized' => 'accesorios exclusivos', 'aliases' => [], 'active' => true, 'created_by' => $user->id, 'updated_by' => $user->id]);
App\Services\Inventory\InventoryData::insert('product_family_product', ['product_id' => $product->id, 'family_id' => $family, 'created_by' => $user->id]);
App\Services\Inventory\InventoryData::insert('price_list_items', ['price_list_id' => $list, 'product_presentetion_id' => $presentation, 'client_type_id' => $type, 'price' => 9500, 'currency' => 'MXN']);
file_put_contents($fixtureDatabase.'.json', json_encode(['id' => Illuminate\Support\Facades\DB::table('public_catalog_requests')->value('id'), 'family' => $family, 'presentation' => $presentation, 'token' => basename(parse_url($result['tracking_url'], PHP_URL_PATH))], JSON_THROW_ON_ERROR));
echo "Solicitud y familia privadas de prueba listas.\n";
