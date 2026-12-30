<?php

// Real Blade with an isolated in-memory database. No operational data is loaded.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'session.driver' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
Illuminate\Support\Facades\DB::purge();
if (Illuminate\Support\Facades\DB::connection()->getDriverName() !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Isolated SQLite is required.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$role = App\Models\Role::create(['name' => 'admin']);
$user = App\Models\User::factory()->create(['role_id' => $role->id, 'name' => 'Administración de prueba', 'email' => 'cms@example.test', 'phone' => '3120000000']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
Illuminate\Support\Facades\Auth::login($user);
$output = $argv[1] ?? '/private/tmp/psr-physical-count';
if (! str_starts_with($output, '/private/tmp/psr-')) {
    throw new RuntimeException('Temporary fixture directory required.');
}
@mkdir($output, 0700, true);
config(['filesystems.disks.local.root' => $output.'/media']);
Illuminate\Support\Facades\Storage::forgetDisk('local');
$base = $argv[2] ?? 'http://127.0.0.1:18479';
Illuminate\Support\Facades\URL::forceRootUrl($base);
Illuminate\Support\Facades\URL::forceScheme('http');
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-manager-hot');
view()->share('errors', new Illuminate\Support\ViewErrorBag);

view()->getFinder()->prependLocation(__DIR__.'/fixtures/physical-count-layout');
view()->getFinder()->flush();
Illuminate\Support\Facades\DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
$location = App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Polvorín de prueba', 'code' => 'TEST-COUNT', 'type' => 'warehouse', 'inventory_area' => 'polvorin']);
$other = App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Otro almacén de prueba', 'code' => 'TEST-OTHER', 'type' => 'warehouse', 'inventory_area' => 'polvorin']);
$products = [];
foreach (['Producto de prueba · Caja', 'Otro producto · Paquete', 'Sin registro · Kilogramos'] as $i => $name) {
    $p = app(App\Services\Inventory\ProductCatalogService::class)->save(['name' => $name, 'product_role_id' => 1, 'unit' => ['caja', 'paquete', 'kg'][$i]], $user->id);
    $products[] = $p['id'];
}
Illuminate\Support\Facades\DB::table('products')->where('id', $products[0])->update(['inventory_pack_size' => 12, 'open_unit_name' => 'piezas']);
Illuminate\Support\Facades\DB::table('product_presentations')->insert(['product_id' => $products[0], 'inventory_product_id' => $products[0], 'name' => 'Caja de 12 piezas', 'sku' => 'PRUEBA-CAJA', 'barcode' => '', 'multiplier_to_base' => 1, 'is_active' => true]);
foreach ([0 => 10, 1 => 0] as $index => $q) {
    app(App\Services\Inventory\InventoryMovementService::class)->count(['product_id' => $products[$index], 'location_id' => $location, 'quantity' => $q, 'expected_quantity' => 0, 'purpose' => 'initial', 'notes' => ''], $user->id);
}
foreach (['after', 'before', 'aggregate'] as $scenario) {
    $request = Illuminate\Http\Request::create($base.'/panel/inventories'.($scenario === 'aggregate' ? '' : '?location_id='.$location));
    $request->setLaravelSession(app('session')->driver());
    $request->setUserResolver(fn () => $user);
    $app->instance('request', $request);
    view()->share('legacyCountFixture', $scenario === 'before');
    file_put_contents($output.'/'.$scenario.'.html', app(App\Services\Panel\InventoryPanelView::class)->render($request, 'inventory', 'inventory')->render());
}
$request = Illuminate\Http\Request::create($base.'/inventory/operations/inventory?location_id='.$location);
$request->setUserResolver(fn () => $user);
$app->instance('request', $request);
file_put_contents($output.'/stock.json', json_encode(app(App\Services\Inventory\InventoryStockService::class)->page($user, ['location_id' => $location, 'inventory_area' => 'polvorin'])->toArray(), JSON_THROW_ON_ERROR));
$contexts = [];
foreach ($products as $id) {
    $request = Illuminate\Http\Request::create($base.'/inventory/operations/inventory/balances/'.$id.'?location_id='.$location);
    $request->setUserResolver(fn () => $user);
    $app->instance('request', $request);
    $contexts[$id] = app(App\Http\Controllers\API\OperationalInventoryController::class)->balance($request, $id);
}
file_put_contents($output.'/contexts.json', json_encode($contexts, JSON_THROW_ON_ERROR));
file_put_contents($output.'/fixture.json', json_encode(['location' => $location, 'products' => $products], JSON_THROW_ON_ERROR));
echo "Rendered physical-count Blade with isolated SQLite and synthetic stock.\n";
