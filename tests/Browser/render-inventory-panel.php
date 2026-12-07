<?php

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
$user = App\Models\User::factory()->create(['role_id' => $role->id, 'name' => 'Revisión automatizada', 'email' => 'revision@example.test', 'phone' => '3120000000']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
Illuminate\Support\Facades\Auth::login($user);
Illuminate\Support\Facades\DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
$product = app(App\Services\Inventory\ProductCatalogService::class)->save(['name' => 'Artículo de validación aislada', 'product_role_id' => 1, 'unit' => 'pz', 'minimum_stock' => 10, 'requires_document_review' => false], $user->id);
$location = App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Almacén de validación', 'code' => 'QA-RENDER', 'type' => 'warehouse']);
app(App\Services\Inventory\InventoryMovementService::class)->record($product['id'], 150, null, $location, 'adjustment_in', $user->id, 'Entrada de prueba en memoria');
$event = App\Models\Event::create(['date' => now()->toDateString(), 'client_name' => 'Evento de validación aislada', 'phone' => '3120000000', 'event_address' => 'Lugar de validación', 'event_date' => now()->addDays(5)]);
$event->products()->attach($product['id'], ['quantity' => 160, 'price' => 0]);
app(App\Services\Inventory\InventorySupplyService::class)->synchronize($event, $user->id, $location);
if (($argv[2] ?? '') === 'reader') {
    $readerRole = Illuminate\Support\Facades\DB::table('roles')->insertGetId(['name' => 'inventory_reader', 'active' => true, 'permissions_configured' => true]);
    Illuminate\Support\Facades\DB::table('role_permissions')->insert(['role_id' => $readerRole, 'permission' => 'inventory.view']);
    $user->forceFill(['role_id' => $readerRole])->save();
    $user = $user->fresh();
    Illuminate\Support\Facades\Auth::login($user);
}
if (($argv[2] ?? '') === 'scoped') {
    $user->forceFill(['role_id' => App\Models\Role::where('name', 'warehouse_manager')->value('id')])->save();
    Illuminate\Support\Facades\DB::table('authorization_scopes')->insert(['user_id' => $user->id, 'kind' => 'warehouse', 'resource_id' => $location]);
    $user = $user->fresh();
    Illuminate\Support\Facades\Auth::login($user);
}
app(Illuminate\Foundation\Vite::class)->useHotFile('/tmp/pirotecnia-review-no-hot-file');
view()->share('errors', new Illuminate\Support\ViewErrorBag);
$path = $argv[1] ?? '/panel/inventories';
$section = str_contains($path, 'kardex') ? 'kardex' : (str_contains($path, '/needs') ? 'needs' : (str_contains($path, '/transfers') ? 'transfers' : (str_contains($path, '/audit') ? 'audit' : 'inventory')));
$request = Illuminate\Http\Request::create($path);
$request->setUserResolver(fn () => $user);
$app->instance('request', $request);
$html = app(App\Services\Panel\InventoryPanelView::class)->render($request, $section, 'inventory')->render();
$html = preg_replace_callback('~(?:https?://[^/"\s]+)?/build/([^"\s]+)~', fn ($m) => 'file://'.getcwd().'/public/build/'.$m[1], $html);
$script = '<script>'.file_get_contents(__DIR__.'/inventory-workspace-browser.js').'</script>';
$html = str_replace('</head>', $script.'</head>', $html);
file_put_contents('/tmp/inventory-rendered-panel.html', $html);
echo 'Rendered isolated inventory panel'.PHP_EOL;
