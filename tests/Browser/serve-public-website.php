<?php

// Router for repeatable browser checks with isolated DB/media and compiled assets.
// php85 -S 127.0.0.1:8794 -t public tests/Browser/serve-public-website.php
$root = dirname(__DIR__, 2);
$path = realpath($root.'/public/'.ltrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
if ($path && str_starts_with($path, $root.'/public/') && is_file($path) && pathinfo($path, PATHINFO_EXTENSION) !== 'php') {
    return false;
}
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => '/private/tmp/psr-public-website-preview.sqlite', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$request = Illuminate\Http\Request::capture();
$app->instance('request', $request);
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => '/private/tmp/psr-public-website-preview.sqlite', 'filesystems.disks.local.root' => '/private/tmp/psr-public-website-media']);
Illuminate\Support\Facades\DB::purge();
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-public-website-hot');
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
