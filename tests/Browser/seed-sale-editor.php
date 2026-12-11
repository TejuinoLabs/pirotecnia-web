<?php

// Synthetic sale using only the disposable POS integration database.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => '/private/tmp/psr-pos-improvements.sqlite', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => '/private/tmp/psr-pos-improvements.sqlite']);
Illuminate\Support\Facades\DB::purge();
$actor = App\Models\User::findOrFail(1);
app(App\Services\Cashier\CashierService::class)->create($actor, ['request_id' => (string) Illuminate\Support\Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente de prueba sin identificar', 'client_type_id' => 1, 'warehouse_location_id' => 1, 'method' => 'cash', 'cash_received_cents' => 2000, 'physical_stock_confirmed' => true, 'items' => [['product_id' => 1, 'presentation_id' => 1, 'quantity' => '2']]]);
echo "Venta sintética creada en SQLite desechable.\n";
