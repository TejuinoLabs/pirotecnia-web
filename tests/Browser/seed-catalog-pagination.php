<?php

// Extend only an explicitly chosen disposable SQLite fixture, never business data.
$fixtureDatabase = getenv('PSR_FIXTURE_DB');
if (! $fixtureDatabase || ! preg_match('#^/private/tmp/psr-[a-z0-9-]+\.sqlite$#D', $fixtureDatabase) || ! is_file($fixtureDatabase)) {
    throw new RuntimeException('Selecciona una base sintética existente mediante PSR_FIXTURE_DB.');
}
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixtureDatabase, 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $fixtureDatabase]);
Illuminate\Support\Facades\DB::purge();
$type = app(App\Services\Cashier\PosPriceService::class)->defaultClientTypeId();
$list = Illuminate\Support\Facades\DB::table('client_types')->where('id', $type)->value('price_list_id');
for ($i = 1; $i <= 25; $i++) {
    if (App\Models\Product::where('sku', 'VISUAL-PAGE-'.$i)->exists()) {
        continue;
    }
    $p = new App\Models\Product;
    $p->forceFill(['name' => 'Producto de paginación '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'description' => 'Producto sintético para verificar navegación.', 'sku' => 'VISUAL-PAGE-'.$i, 'unit' => 'pz', 'product_role_id' => 1, 'active' => true, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false])->save();
    $presentation = app(App\Services\Cashier\PosPriceService::class)->presentation($p);
    app(App\Services\PublicCatalog\PublicCatalogService::class)->approveProduct(App\Models\User::findOrFail(1),$p->id,['active'=>true,'image_approved'=>false,'publication_state'=>'published','authorization_reference'=>'Publicación informativa sintética para pruebas']);
    App\Services\Inventory\InventoryData::insert('price_list_items', ['price_list_id' => $list, 'product_presentetion_id' => $presentation, 'client_type_id' => $type, 'price' => 1000, 'currency' => 'MXN']);
}
echo "Paginación preparada con registros sintéticos.\n";
