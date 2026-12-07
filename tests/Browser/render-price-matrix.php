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
$request = Illuminate\Http\Request::create('/settings/product-price-matrix');
$request->setUserResolver(fn () => $user);
$app->instance('request', $request);
$html = view('panel.products.price-matrix')->render();
preg_match('~(<div class="price-matrix-page[\s\S]*?)</main>~', $html, $match);
if (! isset($match[1])) {
    throw new RuntimeException('Missing price matrix surface');
}
file_put_contents('/private/tmp/psr-price-matrix.html', trim($match[1]));
echo "Rendered price matrix against isolated SQLite.\n";
