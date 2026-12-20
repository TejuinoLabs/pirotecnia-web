<?php

// Additive migrations are rehearsed against a new temporary copy of the earlier schema.
$root = dirname(__DIR__, 2);
$token = bin2hex(random_bytes(12));
$database = '/private/tmp/psr-event-migration-'.$token.'.sqlite';
$storage = '/private/tmp/psr-event-migration-'.$token.'/storage';
foreach (['framework/views', 'framework/cache/data', 'logs', 'app/private'] as $path) {
    mkdir($storage.'/'.$path, 0700, true);
}
foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LARAVEL_STORAGE_PATH' => $storage, 'APP_CONFIG_CACHE' => '/private/tmp/psr-event-migration-'.$token.'-config.php', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32))] as $key => $value) {
    putenv($key.'='.$value);
    $_SERVER[$key] = $_ENV[$key] = $value;
}
touch($database);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Services\Inventory\InventoryData;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$legacyPaths = array_values(array_filter(glob($root.'/database/migrations/*.php'), fn ($path) => ! str_starts_with(basename($path), '2027_01_09_') && ! str_starts_with(basename($path), '2027_01_10_')));
Artisan::call('migrate', ['--force' => true, '--path' => $legacyPaths, '--realpath' => true]);
$role = InventoryData::insert('roles', ['name' => 'admin']);
$actor = App\Models\User::factory()->create(['role_id' => $role, 'phone' => '3120000991']);
InventoryData::insert('product_roles', ['id' => 1, 'name' => 'Prueba de migración']);
$location = InventoryData::insert('inventory_locations', ['name' => 'Almacén ficticio de migración', 'code' => 'MIGRATION', 'type' => 'warehouse']);
$product = App\Models\Product::forceCreate(['name' => 'Radio de simulación', 'description' => 'Artículo ficticio para verificar migraciones', 'sku' => 'MIGRATION-RADIO', 'unit' => 'pza', 'product_role_id' => 1, 'tracks_inventory' => true, 'is_returnable' => true, 'is_event_usable' => true, 'active' => true]);
app(App\Services\Inventory\InventoryMovementService::class)->record($product->id, 20, null, $location, 'adjustment_in', $actor->id, 'Saldo inicial ficticio para comparar la migración');
$event = App\Models\Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now(), 'phone' => '3120000992', 'client_name' => 'Histórico ficticio ambiguo', 'event_address' => 'Datos de prueba', 'status' => 'confirmed', 'logistics_status' => 'dispatched', 'inventory_location_id' => $location]);
$picking = InventoryData::insert('event_pickings', ['event_id' => $event->id, 'warehouse_location_id' => $location, 'started_by' => $actor->id, 'started_at' => now()]);
// Deliberately incomplete old header: the audit must flag it, never invent quantities or custody.
InventoryData::insert('event_dispatches', ['event_id' => $event->id, 'picking_id' => $picking, 'warehouse_location_id' => $location, 'destination_location_id' => $location, 'technician_id' => $actor->id, 'status' => 'confirmed', 'notes' => 'Histórico incompleto ficticio; no se conoce recepción.']);
$auditor = app(App\Services\Inventory\EventOperationHistoryAudit::class);
$before = $auditor->report($actor);
Artisan::call('migrate', ['--force' => true]);
$after = $auditor->report($actor);
Artisan::call('migrate', ['--force' => true]);
$repeated = $auditor->report($actor);
if ($before !== $after || $after !== $repeated || DB::table('event_custody_movements')->count() !== 0 || count($after['ambiguous_dispatches']) !== 1) {
    throw new RuntimeException('La migración cambió saldos o inventó una interpretación del histórico.');
}
$result = ['database' => $database, 'physical_fingerprint_before' => $before['physical_fingerprint'], 'physical_fingerprint_after' => $after['physical_fingerprint'], 'physical_fingerprint_repeated' => $repeated['physical_fingerprint'], 'ambiguous_dispatches_reported' => count($after['ambiguous_dispatches']), 'invented_custody_movements' => 0, 'quantity' => $after['physical_balances'][0]['quantity'], 'result' => 'passed'];
file_put_contents('/private/tmp/psr-event-migration-rehearsal.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
