<?php

// One job on an explicitly supplied disposable fixture; never the business connection.
$path = $argv[1] ?? '';
if (! str_starts_with($path, '/private/tmp/psr-event-operations-') || ! is_file($path)) {
    throw new RuntimeException('A private synthetic fixture is required.');
}
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
if (($fixture['root'] ?? null) !== dirname(__DIR__, 2) || ! str_starts_with($fixture['database'] ?? '', '/private/tmp/psr-event-operations-') || ! is_file($fixture['database'])) {
    throw new RuntimeException('Invalid fixture database.');
}
foreach (['APP_ENV' => 'testing', 'APP_KEY' => $fixture['app_key'], 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixture['database'], 'LARAVEL_STORAGE_PATH' => $fixture['storage'], 'APP_CONFIG_CACHE' => '/private/tmp/psr-effect-worker-no-config.php', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => 'sqlite', 'APP_URL' => 'http://127.0.0.1:8797'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $fixture['database']) {
    throw new RuntimeException('Worker isolation failed.');
}
Illuminate\Support\Facades\Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'show-effects', '--once' => true, '--stop-when-empty' => true, '--tries' => 1, '--timeout' => 60, '--sleep' => 0]);
echo 'Synthetic effect export worker completed.'.PHP_EOL;
