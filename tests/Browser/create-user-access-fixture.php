<?php

$root = dirname(__DIR__, 2);
$directory = '/private/tmp/psr-access-phase2-'.bin2hex(random_bytes(8));
mkdir($directory, 0700, true);
$database = $directory.'/fixture.sqlite';
$storage = $directory.'/storage';
foreach (['framework/cache/data', 'framework/views', 'framework/sessions', 'app/private', 'logs'] as $path) {
    mkdir($storage.'/'.$path, 0700, true);
}
touch($database);
$key = 'base64:'.base64_encode(random_bytes(32));
foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => $key, 'APP_URL' => 'http://127.0.0.1:8804', 'APP_CONFIG_CACHE' => $directory.'/no-cache.php', 'LARAVEL_STORAGE_PATH' => $storage, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'SESSION_DRIVER' => 'database', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.url' => null, 'database.connections.sqlite.database' => $database, 'passport.connection' => 'sqlite']);
Illuminate\Support\Facades\DB::purge('sqlite');
if (App\Models\User::query()->getConnection()->getDriverName() !== 'sqlite' || App\Models\User::query()->getConnection()->getDatabaseName() !== $database) {
    throw new RuntimeException('Wrong fixture connection.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$role = App\Models\Role::create(['name' => 'root']);
$rootPassword = Illuminate\Support\Str::random(32);
$admin = App\Models\User::factory()->create(['name' => 'Administración ficticia', 'email' => 'admin@fixture.test', 'phone' => '3125550401', 'password' => $rootPassword, 'role_id' => $role->id]);
app(Database\Seeders\AuthorizationSeeder::class)->run();
$users = [];
foreach (['brotherA' => 'Hermano almacén y técnico', 'brotherB' => 'Hermano caja y coordinación'] as $id => $name) {
    $password = Illuminate\Support\Str::random(32);
    $user = App\Models\User::factory()->create(['name' => $name, 'email' => $id.'@fixture.test', 'phone' => $id === 'brotherA' ? '3125550402' : '3125550403', 'role_id' => App\Models\Role::where('canonical_key', 'customer')->value('id'), 'password' => $password]);
    $users[$id] = ['id' => $user->id, 'name' => $name, 'email' => $user->email, 'password' => $password];
}
App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Matriz ficticia', 'code' => 'F2-M', 'type' => 'warehouse']);
App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Sucursal ficticia', 'code' => 'F2-S', 'type' => 'stand']);
Illuminate\Support\Facades\Notification::fake();
$recipient = App\Models\User::find($users['brotherA']['id']);
app(App\Services\Authorization\AccessInvitations::class)->issue($admin, $recipient, ['reason' => 'Invitación de navegador ficticia', 'activate_on_accept' => false]);
$users['brotherA']['invitation_url'] = Illuminate\Support\Facades\Notification::sent($recipient, App\Notifications\AccessInvitation::class)->first()->toMail($recipient)->actionUrl;
$manifest = $directory.'/manifest.json';
file_put_contents($manifest, json_encode(['root' => $root, 'database' => $database, 'storage' => $storage, 'app_key' => $key, 'build' => '/private/tmp/psr-access-phase2-build', 'admin' => ['id' => $admin->id, 'email' => $admin->email, 'password' => $rootPassword], 'users' => $users], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
chmod($manifest, 0600);
echo json_encode(['manifest' => $manifest], JSON_THROW_ON_ERROR).PHP_EOL;
