<?php

// This utility creates only a new disposable database; it never reads the business connection.
$eventFixtureToken = bin2hex(random_bytes(12));
$eventFixtureStorage = '/private/tmp/psr-event-operations-'.$eventFixtureToken.'/storage';
$eventFixtureDatabase = '/private/tmp/psr-event-operations-'.$eventFixtureToken.'.sqlite';
$eventFixtureManifest = '/private/tmp/psr-event-operations-'.$eventFixtureToken.'.json';
$eventFixtureBuild = getenv('PSR_EVENT_BUILD_PATH') ?: '/private/tmp/psr-event-operations-build';
if (! str_starts_with($eventFixtureBuild, '/private/tmp/') || ! is_file($eventFixtureBuild.'/manifest.json')) {
    throw new RuntimeException('Compile assets first into a temporary build directory.');
}
foreach (['framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'app/private'] as $directory) {
    mkdir($eventFixtureStorage.'/'.$directory, 0700, true);
}
putenv('RANDFILE='.$eventFixtureStorage.'/openssl.rnd');
$eventFixtureKey = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if (! $eventFixtureKey) {
    throw new RuntimeException('Could not generate isolated test keys.');
}
openssl_pkey_export($eventFixtureKey, $eventFixturePrivate);
file_put_contents($eventFixtureStorage.'/oauth-private.key', $eventFixturePrivate);
file_put_contents($eventFixtureStorage.'/oauth-public.key', openssl_pkey_get_details($eventFixtureKey)['key']);
chmod($eventFixtureStorage.'/oauth-private.key', 0600);
chmod($eventFixtureStorage.'/oauth-public.key', 0600);
$eventFixtureAppKey = 'base64:'.base64_encode(random_bytes(32));
foreach (['PSR_FIXTURE_DB' => $eventFixtureDatabase, 'LARAVEL_STORAGE_PATH' => $eventFixtureStorage, 'APP_CONFIG_CACHE' => '/private/tmp/psr-event-operations-'.$eventFixtureToken.'-config.php', 'APP_KEY' => $eventFixtureAppKey] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
ob_start();
require __DIR__.'/seed-event-preparation.php';
ob_end_clean();
file_put_contents($eventFixtureManifest, json_encode(['root' => dirname(__DIR__, 2), 'database' => $eventFixtureDatabase, 'storage' => $eventFixtureStorage, 'build' => $eventFixtureBuild, 'app_key' => $eventFixtureAppKey], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
chmod($eventFixtureManifest, 0600);
echo json_encode(['manifest' => $eventFixtureManifest, 'database' => $eventFixtureDatabase], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
