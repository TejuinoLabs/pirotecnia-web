<?php

// Only a fresh synthetic manifest under /private/tmp is accepted.
$manifest = getenv('PSR_EVENT_FIXTURE_MANIFEST');
if (! $manifest || ! str_starts_with($manifest, '/private/tmp/')) {
    throw new RuntimeException('Temporary manifest required.');
}
$f = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
if ($f['root'] !== dirname(__DIR__, 2) || ! str_starts_with($f['database'], '/private/tmp/psr-event-operations-') || isset($f['redesign'])) {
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
$f['redesign'] = [];
$technician = App\Models\User::factory()->create(['role_id' => DB::table('roles')->where('name', 'technician')->value('id'), 'phone' => '3125550112', 'name' => 'Lucía · técnico asignado']);
$level = InventoryData::insert('experience_levels', ['name' => 'Prueba', 'description' => 'Prueba']);
$employee = InventoryData::insert('employees', ['name' => $technician->name, 'user_id' => $technician->id, 'email' => $technician->email, 'phone' => '3125550112', 'salary' => 100, 'experience_level_id' => $level]);
$equipment = App\Models\Equipment::create(['name' => 'Equipo sintético por cantidad', 'description' => 'Aceptación UI', 'unit' => 'N/A']);
foreach ([2, 10, 30, 100] as $count) {
    $e = App\Models\Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(2), 'phone' => '3125550113', 'client_name' => 'Festival de prueba · '.$count.' artículos', 'event_address' => 'Sitio sintético', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $location, 'responsible_technician_id' => $count === 30 ? $technician->id : null, 'planned_departure_at' => $count === 30 ? now()->addDays(2) : null]);
    DB::table('employee_event')->insert(['employee_id' => $employee, 'event_id' => $e->id, 'salary' => 100, 'created_at' => now(), 'updated_at' => now()]);
    for ($i = 1; $i <= $count; $i++) {
        $req = InventoryData::insert('event_requirements', ['event_id' => $e->id, 'requirement_type' => 'equipment', 'quantity_required' => $i === 1 ? 5 : 1, 'snapshot' => ['product_name' => ($i === 1 ? 'Radios por cantidad' : ($i === 2 ? 'Cable de conexión de nombre extenso para probar lectura sin recortes' : 'Equipo de montaje '.$i)), 'metadata' => ['legacy_equipment_id' => $equipment->id]]]);
        if ($count === 2 || $i % 4 === 0 || $i === 1) {
            $r = collect(app(App\Services\Inventory\EventPhysicalPreparation::class)->show($e->id)['requirements'])->firstWhere('id', $req);
            app(App\Services\Inventory\EventPhysicalPreparation::class)->save($e->id, $req, ['status' => 'ready', 'quantity' => $i === 1 && $count !== 2 ? '3' : ($i === 1 ? '5' : '1'), 'notes' => $i === 1 ? 'Tres radios apartados; faltan dos.' : '', 'expected_fingerprint' => $r['expected_fingerprint']], $actor);
        }
    }
    $f['redesign'][$count] = $e->id;
}
file_put_contents($manifest, json_encode($f, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($f['redesign']);
