<?php

// Development-only router for visual fixtures. Never used by public/index.php.
$root = dirname(__DIR__, 2);
$path = realpath($root.'/public/'.ltrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
if ($path && str_starts_with($path, $root.'/public/') && is_file($path) && pathinfo($path, PATHINFO_EXTENSION) !== 'php') {
    return false;
}
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => '/private/tmp/psr-website-platform.sqlite', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$request = Illuminate\Http\Request::capture();
$app->instance('request', $request);
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => '/private/tmp/psr-website-platform.sqlite']);
Illuminate\Support\Facades\DB::purge();
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-platform-hot');
$fixtureEmail = match ($request->query('fixture_role')) {
    'admin' => 'admin-platform@example.test', 'customer' => 'customer-platform@example.test', default => null,
};
if ($fixtureEmail) {
    Illuminate\Support\Facades\Auth::login(App\Models\User::where('email', $fixtureEmail)->firstOrFail());
}
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
