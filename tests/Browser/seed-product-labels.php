<?php

// Disposable, isolated label fixtures. Never points to the application database.
$fixtureDatabase = getenv('PSR_FIXTURE_DB') ?: '/private/tmp/psr-product-labels.sqlite';
if (! str_starts_with($fixtureDatabase, '/private/tmp/') || file_exists($fixtureDatabase)) {
    throw new RuntimeException('Use a new SQLite fixture path under /private/tmp.');
}
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixtureDatabase, 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $fixtureDatabase]);
touch($fixtureDatabase);
Illuminate\Support\Facades\DB::purge();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$role = App\Models\Role::create(['id' => 1, 'name' => 'admin']);
$actor = App\Models\User::factory()->create(['name' => 'Administración de prueba', 'role_id' => $role->id, 'phone' => '3125550001']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
Illuminate\Support\Facades\DB::table('product_roles')->insert(['id' => 7, 'name' => 'Tipo de prueba']);
$make = function (string $name, string $sku, ?int $parent = null, string $unit = 'pz', int $pack = 1) {
    $p = new App\Models\Product;
    $p->forceFill(['product_role_id' => 7, 'name' => $name, 'description' => 'Producto sintético para etiquetas', 'sku' => $sku, 'unit' => $unit, 'catalog_parent_id' => $parent, 'inventory_pack_size' => $pack, 'active' => true])->save();

    return $p;
};
$add = function ($root, $stock, string $name, string $code, int $units) {
    return Illuminate\Support\Facades\DB::table('product_presentations')->insertGetId(['product_id' => $root->id, 'inventory_product_id' => $stock->id, 'name' => $name, 'sku' => $stock->sku, 'barcode' => $code, 'multiplier_to_base' => $units, 'equivalence_verified' => true, 'is_active' => true]);
};
$root = $make('Cañón Bebé', '00002');
$add($root, $root, 'c/u', '00002', 1);
$child = $make('Cañón Bebé paquete', '00003', $root->id, 'paquete', 25);
$add($root, $child, 'c/25', '00003', 25);
$child = $make('Cañón Bebé caja', '00004', $root->id, 'caja', 250);
$add($root, $child, 'Caja de 250', '00004', 250);
$p = $make('Abejita', '10002');
$add($p, $p, 'c/25', '10002', 25);
$make('Referencia sin presentación', '00000');
foreach ([['Código incompatible', 'LOWER', 'abc'], ['Código demasiado largo', 'LONG', '12345678901234567890'], ['Código duplicado A', 'DUP-A', '09999'], ['Código duplicado B', 'DUP-B', '09999'], ["Ca\u{FFFD}on Bebe", 'BAD-TEXT', '09876']] as [$name,$sku,$code]) {
    $p = $make($name, $sku);
    $add($p, $p, 'c/u', $code, 1);
}
Illuminate\Support\Facades\DB::table('inventory_product_aliases')->insert(['product_id' => $root->id, 'alias' => 'Cañoncito conocido', 'normalized' => 'canoncito conocido', 'kind' => 'alias', 'active' => true, 'created_by' => $actor->id]);
echo json_encode(['database' => $fixtureDatabase, 'actor' => $actor->id, 'root' => $root->id]);
