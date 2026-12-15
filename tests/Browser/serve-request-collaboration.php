<?php

$fixtureDatabase = getenv('PSR_FIXTURE_DB');
if (! $fixtureDatabase || ! str_starts_with($fixtureDatabase, '/private/tmp/psr-collaboration-')) {
    http_response_code(403);
    exit;
}

// Loopback test router with explicit synthetic authentication. NEVER deploy this fixture.
if (! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}
$root = dirname(__DIR__, 2);
$path = realpath($root.'/public/'.ltrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
if ($path && str_starts_with($path, $root.'/public/') && is_file($path) && pathinfo($path, PATHINFO_EXTENSION) !== 'php') {
    return false;
}
foreach (['APP_ENV' => 'testing', 'APP_URL' => 'http://127.0.0.1:8798', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixtureDatabase, 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$request = Illuminate\Http\Request::capture();
$app->instance('request', $request);
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $fixtureDatabase, 'app.url' => 'http://127.0.0.1:8798']);
if (! is_dir('/private/tmp/psr-pos-test-sessions')) {
    mkdir('/private/tmp/psr-pos-test-sessions', 0700, true);
}
config(['session.driver' => 'file', 'session.files' => '/private/tmp/psr-pos-test-sessions', 'session.cookie' => 'psr_pos_test', 'session.domain' => null, 'session.secure' => false]);
Illuminate\Support\Facades\DB::purge();
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-pos-integration-hot');
Illuminate\Support\Facades\Auth::guard('web')->onceUsingId(1);
if ($request->path() === '__fixture/evidence') {
    echo json_encode(['movements' => Illuminate\Support\Facades\DB::table('inventory_movements')->count(), 'allocations' => Illuminate\Support\Facades\DB::table('requirement_allocations')->count(), 'pickings' => Illuminate\Support\Facades\DB::table('event_pickings')->count(), 'physical_items' => Illuminate\Support\Facades\DB::table('event_physical_preparation_items')->count(), 'balances_hash' => hash('sha256', json_encode(Illuminate\Support\Facades\DB::table('inventory_balances')->orderBy('id')->get())), 'sales' => Illuminate\Support\Facades\DB::table('sales')->count(), 'requests' => Illuminate\Support\Facades\DB::table('public_catalog_requests')->count(), 'checkouts' => Illuminate\Support\Facades\DB::table('pos_checkouts')->count()]);
    exit;
}
// Test-only email capture. No production transport or real recipient is used.
$codeFile = $fixtureDatabase.'.code';
app('events')->listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) use ($codeFile) {
    if (preg_match('/<strong>([0-9]{6})<\/strong>/', $event->message->getHtmlBody() ?? '', $match)) {
        file_put_contents($codeFile, $match[1]);
    }
});
if ($request->path() === '__fixture/code') {
    header('Content-Type: application/json');
    echo json_encode(['code' => is_file($codeFile) ? trim(file_get_contents($codeFile)) : null]);
    exit;
}
if ($request->path() === '__fixture/requests') {
    header('Content-Type: application/json');
    echo json_encode(\Illuminate\Support\Facades\DB::table('public_catalog_requests')->orderBy('id')->get()->map(fn ($row) => ['id' => $row->id, 'reference' => $row->reference, 'tracking' => app(\App\Services\PublicCatalog\PublicCatalogService::class)->trackingUrl($row)]));
    exit;
}
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
