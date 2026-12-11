<?php

// Uses only the disposable database created by seed-pos-improvements.php.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => '/private/tmp/psr-pos-improvements.sqlite', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => '/private/tmp/psr-pos-improvements.sqlite']);
Illuminate\Support\Facades\DB::purge();
$s = app(App\Services\PublicCatalog\PublicCatalogService::class);
$admin = App\Models\User::findOrFail(1);
$s->configure($admin, ['revision' => 1, 'enabled' => true, 'delivery_enabled' => true, 'authorization_reference' => 'Configuración exclusivamente sintética', 'origin_latitude' => 19.24, 'origin_longitude' => -103.72, 'max_km' => 20, 'minimum_fee' => '50.00', 'distance_method' => 'radius', 'ranges' => [['up_to_km' => 20, 'fee' => '80.00']]]);
foreach (['María González', 'José Muñoz', 'Ángela Pérez'] as $index => $name) {
    $s->receive(['request_id' => (string) Illuminate\Support\Str::uuid(), 'name' => $name, 'phone' => '312555003'.$index, 'email' => 'solicitud'.$index.'@example.test', 'address' => 'Calle de prueba 123, Colima', 'address_references' => 'Dirección ficticia; no realizar envíos.', 'privacy_consent' => true, 'delivery' => true, 'items' => [['presentation_id' => 1, 'quantity' => 2], ['presentation_id' => 2, 'quantity' => 3]]]);
}
// Explicitly create an extra current request state through the real transition service.
$s->review($admin, 2, ['revision' => 0, 'status' => 'under_review']);
echo "Tres solicitudes sintéticas listas; no se consultaron datos operativos.\n";
