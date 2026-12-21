<?php

$path = getenv('PSR_ACCESS_FIXTURE_MANIFEST');
if (! $path || ! str_starts_with($path, '/private/tmp/psr-access-phase2-') || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$root = dirname(__DIR__, 2);
if ($fixture['root'] !== $root || ! str_starts_with($fixture['database'], '/private/tmp/psr-access-phase2-') || ! is_file($fixture['database'])) {
    http_response_code(503);
    exit;
}
$requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Serve repository-owned public image assets for faithful browser captures.
if (str_starts_with($requestPath, '/images/')) {
    $asset = realpath($root.'/public'.$requestPath);
    $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
    if ($asset && str_starts_with($asset, $root.'/public/images/') && isset($types[pathinfo($asset, PATHINFO_EXTENSION)])) {
        header('Content-Type: '.$types[pathinfo($asset, PATHINFO_EXTENSION)]);
        readfile($asset);
        exit;
    }
}
if (str_starts_with($requestPath, '/qa-access-build/')) {
    $file = realpath($fixture['build'].'/'.substr($requestPath, strlen('/qa-access-build/')));
    if (! $file || ! str_starts_with($file, realpath($fixture['build']).'/')) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: '.match (pathinfo($file, PATHINFO_EXTENSION)) {
        'js' => 'application/javascript','css' => 'text/css',default => 'application/octet-stream'
    });
    readfile($file);
    exit;
}
foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => $fixture['app_key'], 'APP_URL' => 'http://127.0.0.1:8804', 'APP_CONFIG_CACHE' => $fixture['storage'].'/no-cache.php', 'LARAVEL_STORAGE_PATH' => $fixture['storage'], 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixture['database'], 'SESSION_DRIVER' => 'database', 'SESSION_COOKIE' => 'psr_access_fixture', 'SESSION_DOMAIN' => 'null', 'SESSION_SECURE_COOKIE' => 'false', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$public = dirname($fixture['database']).'/public';
if (! is_dir($public)) {
    mkdir($public, 0700, true);
}
if (! file_exists($public.'/qa-access-build')) {
    symlink($fixture['build'], $public.'/qa-access-build');
}
$app->usePublicPath($public);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.url' => null, 'database.connections.sqlite.database' => $fixture['database'], 'passport.connection' => 'sqlite', 'mercadopago.enabled' => false]);
Illuminate\Support\Facades\DB::purge('sqlite');
if (App\Models\User::query()->getConnection()->getDatabaseName() !== $fixture['database']) {
    http_response_code(503);
    exit;
}
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-access-no-hot')->useBuildDirectory('qa-access-build');
if (!empty($fixture['qr_enabled'])) require __DIR__.'/qr-provider-fixture.php';
// Real session authentication; no fixture user headers, autologin or bypassed CSRF.
$app->handleRequest(Illuminate\Http\Request::capture());
