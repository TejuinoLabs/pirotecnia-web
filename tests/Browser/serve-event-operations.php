<?php

$manifest = getenv('PSR_EVENT_FIXTURE_MANIFEST') ?: '/private/tmp/psr-event-operations-fixture.json';
if (! str_starts_with($manifest, '/private/tmp/') || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}
$fixture = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
if ($fixture['root'] !== dirname(__DIR__, 2)) {
    http_response_code(503);
    exit;
}
if (! str_starts_with($fixture['database'], '/private/tmp/') || ! is_file($fixture['database'])) {
    http_response_code(503);
    exit;
}
$root = $fixture['root'];
if (! is_dir($fixture['storage'].'/framework/sessions')) {
    mkdir($fixture['storage'].'/framework/sessions', 0700, true);
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Serve the existing public brand asset in the isolated browser fixture as a real public server does.
if ($path === '/images/psr-logo-transparent.png') {
    header('Content-Type: image/png');
    readfile($root.'/public/images/psr-logo-transparent.png');
    exit;
}
if (str_starts_with($path, '/qa-event-ops/')) {
    $file = realpath($fixture['build'].'/'.substr($path, strlen('/qa-event-ops/')));
    if (! $file || ! str_starts_with($file, realpath($fixture['build']).'/')) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: '.match (pathinfo($file, PATHINFO_EXTENSION)) {
        'js' => 'application/javascript','css' => 'text/css','woff2' => 'font/woff2',default => 'application/octet-stream'
    });
    readfile($file);
    exit;
}
foreach (['APP_KEY' => $fixture['app_key'] ?? 'base64:'.base64_encode(str_repeat('x', 32)), 'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixture['database'], 'SESSION_EXPIRE_ON_CLOSE' => 'true', 'SESSION_DRIVER' => 'database', 'SESSION_COOKIE' => 'psr_event_ops_fixture', 'SESSION_DOMAIN' => 'null', 'SESSION_SECURE_COOKIE' => 'false', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'DB_QUEUE_CONNECTION' => 'sqlite', 'MAIL_MAILER' => 'array', 'LARAVEL_STORAGE_PATH' => $fixture['storage'], 'APP_CONFIG_CACHE' => '/private/tmp/psr-engineering-audit/no-config-cache.php', 'APP_URL' => 'http://127.0.0.1:8797'] as $key => $value) {
    putenv($key.'='.$value);
    $_SERVER[$key] = $_ENV[$key] = $value;
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$public = '/private/tmp/psr-event-ops-public-'.substr(hash('sha256', $fixture['database']), 0, 12);
if (! is_dir($public)) {
    mkdir($public, 0700, true);
}
if (! file_exists($public.'/qa-event-ops')) {
    symlink($fixture['build'], $public.'/qa-event-ops');
}
$app->usePublicPath($public);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-hot')->useBuildDirectory('qa-event-ops');
if (! empty($fixture['clock'])) {
    \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($fixture['clock'], 'UTC'));
    \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse($fixture['clock'], 'UTC'));
}
$requested = (int) ($_SERVER['HTTP_X_FIXTURE_USER'] ?? 1);
if (preg_match('/^Bearer fixture-(\d+)$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $match)) {
    $requested = (int) $match[1];
}
$allowed = [1, ...array_values(array_intersect_key($fixture['connected'] ?? [], array_flip(['technician', 'recipient'])))];
if (! in_array($requested, $allowed, true)) {
    http_response_code(403);
    exit;
}
$user = App\Models\User::findOrFail($requested);
\Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout=15000');
Illuminate\Support\Facades\Auth::guard('web')->setUser($user);
Illuminate\Support\Facades\Auth::guard('api')->setUser($user);
if ($path === '/__fixture/connected') {
    header('Content-Type: application/json');
    echo json_encode(['scenario' => $fixture['connected'], 'clock' => $fixture['clock'], 'balances' => \Illuminate\Support\Facades\DB::table('inventory_balances')->whereIn('product_id', array_values($fixture['connected']['products']))->orderBy('product_id')->orderBy('location_id')->get(), 'departures' => \Illuminate\Support\Facades\DB::table('event_departures')->orderBy('id')->get(), 'collections' => \Illuminate\Support\Facades\DB::table('event_collections')->get(), 'movements' => \Illuminate\Support\Facades\DB::table('event_custody_movements')->get()]);
    exit;
}
if ($path === '/__fixture/evidence') {
    header('Content-Type: application/json');
    echo json_encode(['movements' => Illuminate\Support\Facades\DB::table('inventory_movements')->count(), 'allocations' => Illuminate\Support\Facades\DB::table('requirement_allocations')->count(), 'balances' => Illuminate\Support\Facades\DB::table('inventory_balances')->count(), 'pickings' => Illuminate\Support\Facades\DB::table('event_pickings')->count(), 'balances_hash' => hash('sha256', Illuminate\Support\Facades\DB::table('inventory_balances')->orderBy('id')->get()->toJson()), 'physical_items' => Illuminate\Support\Facades\DB::table('event_physical_preparation_items')->count(), 'fixture_physical_items' => Illuminate\Support\Facades\DB::table('event_physical_preparation_items as p')->join('event_requirements as r', 'r.id', '=', 'p.event_requirement_id')->where('r.event_id', 544)->count(), 'database' => $fixture['database']]);
    exit;
}
$app->handleRequest(Illuminate\Http\Request::capture());
