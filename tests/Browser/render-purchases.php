<?php

// Full application shell rendered against isolated SQLite; no local business writes.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'session.driver' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
Illuminate\Support\Facades\DB::purge();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$role = App\Models\Role::create(['name' => 'admin']);
$user = App\Models\User::factory()->create(['role_id' => $role->id, 'name' => 'Validación de catálogo', 'email' => 'catalog@example.test', 'phone' => '3120000000']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
Illuminate\Support\Facades\Auth::login($user);
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-catalog-hot');
view()->share('errors', new Illuminate\Support\ViewErrorBag);
$productRole = Illuminate\Support\Facades\DB::table('product_roles')->insertGetId(['name' => 'Producto']);
app(App\Services\Inventory\ProductCatalogService::class)->save(['name' => 'Producto autorizado de prueba', 'product_role_id' => $productRole, 'unit' => 'pz'], $user->id);
App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Principal', 'code' => 'MAIN', 'type' => 'warehouse']);
$path = $argv[1] ?? '/panel/purchases';
$request = Illuminate\Http\Request::create($path);
$request->setUserResolver(fn () => $user);
$route = app('router')->getRoutes()->match($request);
$request->setRouteResolver(fn () => $route);
$app->instance('request', $request);
$html = app(App\Services\Panel\InventoryPanelView::class)->render($request, 'purchases', 'purchases')->render();
$html = preg_replace_callback('~(?:https?://[^/"\s]+)?/build/([^"\s]+)~', fn ($m) => 'file://'.getcwd().'/public/build/'.$m[1], $html);
$script = '<script>'.file_get_contents(__DIR__.'/purchases-browser.js').'</script>';
file_put_contents('/private/tmp/psr-purchases.html', str_replace('</head>', $script.'</head>', $html));
echo "Rendered purchases in isolated SQLite.\n";
