<?php

$fixtureDatabase = getenv('PSR_FIXTURE_DB') ?: '/private/tmp/psr-pos-improvements.sqlite';

// Disposable integration fixture, never the operational database. Synthetic records are test-only.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixtureDatabase, 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $fixtureDatabase]);
if (file_exists($fixtureDatabase)) {
    throw new RuntimeException('Retira únicamente la base desechable de esta prueba antes de volver a sembrar.');
}
touch($fixtureDatabase);
Illuminate\Support\Facades\DB::purge();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
App\Models\Role::create(['id' => 1, 'name' => 'admin', 'description' => 'Prueba']);
$user = App\Models\User::factory()->create(['role_id' => 1, 'name' => 'Administrador de pruebas', 'phone' => '3125550001']);
$owner = App\Models\User::factory()->create(['role_id' => 1, 'name' => 'Responsable de prueba', 'phone' => '3125550002']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
$location = App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Almacén de prueba', 'code' => 'TEST-POS', 'type' => 'warehouse']);
Illuminate\Support\Facades\DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
$type = App\Services\Inventory\InventoryData::insert('client_types', ['name' => 'Público', 'description' => 'Tipo de prueba']);
$list = App\Services\Inventory\InventoryData::insert('price_lists', ['name' => 'Lista de prueba', 'description' => 'Solo pruebas', 'currency' => 'MXN', 'is_active' => true, 'default_markup_percent' => 0]);
Illuminate\Support\Facades\DB::table('client_types')->where('id', $type)->update(['price_list_id' => $list]);
foreach (['Artículo con precio', 'Artículo sin precio'] as $index => $name) {
    $p = new App\Models\Product;
    $p->forceFill(['name' => $name, 'description' => 'Registro sintético para validar el POS.', 'sku' => 'TEST-POS-'.($index + 1), 'unit' => 'pz', 'sale_price' => '10.00', 'product_role_id' => 1, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false])->save();
    $presentation = app(App\Services\Cashier\PosPriceService::class)->presentation($p);
    if ($index === 0) {
        App\Services\Inventory\InventoryData::insert('price_list_items', ['price_list_id' => $list, 'product_presentetion_id' => $presentation, 'client_type_id' => $type, 'price' => 1000, 'currency' => 'MXN']);
    }
    app(App\Services\Inventory\InventoryMovementService::class)->record($p->id, 20, null, $location, 'adjustment_in', $user->id, 'Saldo sintético de prueba');
    app(App\Services\PublicCatalog\PublicCatalogService::class)->approveProduct($user, $p->id, ['active' => true, 'image_approved' => false, 'publication_state'=>'published', 'non_regulated_offering'=>true, 'non_regulated_confirmed'=>true, 'authorization_reference' => 'Autorización exclusivamente sintética de prueba']);
    $family = App\Services\Inventory\InventoryData::insert('product_families', ['name' => $index === 0 ? 'Luces' : 'Efectos', 'normalized' => $index === 0 ? 'luces' : 'efectos', 'aliases' => [], 'active' => true, 'created_by' => $user->id, 'updated_by' => $user->id]);
    App\Services\Inventory\InventoryData::insert('product_family_product', ['product_id' => $p->id, 'family_id' => $family, 'created_by' => $user->id]);
    App\Services\Inventory\InventoryData::insert('inventory_product_aliases', ['product_id' => $p->id, 'alias' => $index === 0 ? 'Luz de fiesta' : 'Destello', 'normalized' => $index === 0 ? 'luz de fiesta' : 'destello', 'kind' => 'alias', 'active' => true, 'created_by' => $user->id]);
}
$account = app(App\Services\Commercial\AccountService::class)->save($user, ['name' => 'Cuenta de prueba', 'type' => 'stand', 'mode' => 'consignment', 'principal_id' => $owner->id, 'authorization' => 'approved', 'active' => true]);
app(App\Services\Commercial\SeasonService::class)->ensureCurrent($account['id'], $user);
app(App\Services\PublicCatalog\PublicCatalogService::class)->configure($user, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => false, 'authorization_reference' => 'Autorización exclusivamente de pruebas', 'distance_method' => 'radius', 'minimum_fee' => '0.00', 'ranges' => []]);
echo "Fixture aislado listo; no se consultaron datos operativos.\n";
