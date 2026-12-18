<?php

// Only a fresh synthetic manifest under /private/tmp is accepted.
$manifest = getenv('PSR_EVENT_FIXTURE_MANIFEST');
if (! $manifest || ! str_starts_with($manifest, '/private/tmp/')) {
    throw new RuntimeException('Temporary manifest required.');
}
$f = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
if ($f['root'] !== dirname(__DIR__, 2) || ! str_starts_with($f['database'], '/private/tmp/psr-event-operations-') || isset($f['checklist'])) {
    throw new RuntimeException('New disposable fixture required.');
}
foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $f['database'], 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LARAVEL_STORAGE_PATH' => $f['storage'], 'APP_CONFIG_CACHE' => '/private/tmp/psr-engineering-audit/no-config-cache.php'] as $k => $v) {
    putenv($k.'='.$v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}
require $f['root'].'/vendor/autoload.php';
$app = require $f['root'].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Services\Inventory\InventoryData;
use Illuminate\Support\Facades\DB;

$actor = App\Models\User::findOrFail(1);
auth()->setUser($actor);
$location = DB::table('inventory_locations')->where('code', 'TEST')->value('id');
$event = App\Models\Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'phone' => '3125550111', 'client_name' => 'Cliente ficticio de checklist de herramientas', 'event_address' => 'Pruebas locales', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $location]);
$requirements = [];
foreach ([['Herramienta de una unidad', 1], ['Herramientas por cantidad', 5]] as [$name,$quantity]) {
    $equipment = App\Models\Equipment::create(['name' => $name, 'description' => 'Equipo sintético sin NFC', 'unit' => 'pza']);
    $requirements[] = InventoryData::insert('event_requirements', ['event_id' => $event->id, 'requirement_type' => 'equipment', 'quantity_required' => $quantity, 'snapshot' => ['product_name' => $name, 'metadata' => ['legacy_equipment_id' => $equipment->id]]]);
}
$p = App\Models\Product::forceCreate(['name' => 'Equipo individualizado de prueba', 'sku' => 'TOOL-IDENT-1', 'description' => 'Activo sintético', 'unit' => 'pza', 'product_role_id' => 1, 'tracks_inventory' => true, 'is_event_usable' => true, 'is_returnable' => true, 'tracks_individual_assets' => false, 'requires_document_review' => false, 'active' => true]);
app(App\Services\Inventory\InventoryMovementService::class)->record($p->id, 1, null, $location, 'adjustment_in', 1, 'Existencia sintética de prueba');
$p->forceFill(['tracks_individual_assets' => true])->save();
$asset = InventoryData::insert('inventory_assets', ['product_id' => $p->id, 'code' => 'TOOL-MANUAL-1', 'serial_number' => 'SERIE-PRUEBA-1', 'location_id' => $location, 'condition' => 'good']);
$requirements[] = InventoryData::insert('event_requirements', ['event_id' => $event->id, 'requirement_type' => 'equipment', 'product_id' => $p->id, 'quantity_required' => 1, 'snapshot' => ['product_name' => $p->name]]);
$f['checklist'] = ['event_id' => $event->id, 'requirements' => $requirements, 'asset_id' => $asset, 'code' => 'TOOL-MANUAL-1', 'warehouse' => $location];
file_put_contents($manifest, json_encode($f, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($f['checklist'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
