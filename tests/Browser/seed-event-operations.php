<?php

// Add a named synthetic scenario only to the disposable browser fixture.
$manifest = getenv('PSR_EVENT_FIXTURE_MANIFEST') ?: '/private/tmp/psr-event-operations-fixture.json';
if (! str_starts_with($manifest, '/private/tmp/')) {
    throw new RuntimeException('Temporary fixture manifest required.');
}
$f = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
if ($f['root'] !== dirname(__DIR__, 2) || ! str_starts_with($f['database'], '/private/tmp/psr-event-operations-') || ! is_file($f['database'])) {
    throw new RuntimeException('Disposable fixture required.');
}
foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $f['database'], 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LARAVEL_STORAGE_PATH' => $f['storage'], 'APP_CONFIG_CACHE' => '/private/tmp/psr-engineering-audit/no-config-cache.php'] as $k => $v) {
    putenv($k.'='.$v);
    $_SERVER[$k] = $_ENV[$k] = $v;
}
require $f['root'].'/vendor/autoload.php';
$app = require $f['root'].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Services\Inventory\InventoryData;
use Illuminate\Support\Facades\DB;

if (isset($f['connected'])) {
    throw new RuntimeException('Scenario already seeded; use its manifest.');
}
$f['clock'] = '2026-12-18 16:00:00';
Carbon\Carbon::setTestNow(Carbon\Carbon::parse($f['clock'], 'UTC'));
Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse($f['clock'], 'UTC'));
$actor = App\Models\User::findOrFail(1);
Illuminate\Support\Facades\Auth::guard('web')->setUser($actor);
Illuminate\Support\Facades\Auth::guard('api')->setUser($actor);
$role = DB::table('roles')->where('name', 'technician')->value('id') ?? InventoryData::insert('roles', ['name' => 'technician']);
$tech = App\Models\User::factory()->create(['name' => 'Técnico A de aceptación', 'role_id' => $role, 'phone' => '3120000201']);
$other = App\Models\User::factory()->create(['name' => 'Técnico B de aceptación', 'role_id' => $role, 'phone' => '3120000202']);
$location = InventoryData::insert('inventory_locations', ['name' => 'Almacén de aceptación', 'code' => 'ACCEPTANCE', 'type' => 'warehouse']);
$quarantine = InventoryData::insert('inventory_locations', ['name' => 'Cuarentena de aceptación', 'code' => 'ACCEPTANCE-Q', 'type' => 'quarantine']);
$products = [];
foreach (['radio' => ['Radio compartido', true], 'goggles' => ['Lentes de protección', true], 'consumable' => ['Cinta de montaje', false]] as $key => [$name,$returnable]) {
    $p = app(App\Services\Inventory\ProductCatalogService::class)->save(['name' => $name, 'unit' => 'pza', 'product_role_id' => 1, 'is_returnable' => $returnable, 'is_event_usable' => true, 'tracks_inventory' => true, 'requires_document_review' => false], $actor->id);
    $products[$key] = $p['id'];
    app(App\Services\Inventory\InventoryMovementService::class)->record($p['id'], 20, null, $location, 'adjustment_in', $actor->id, 'Saldo ficticio de aceptación');
}
$level = DB::table('experience_levels')->value('id') ?? InventoryData::insert('experience_levels', ['name' => 'Técnico de prueba', 'description' => 'Datos ficticios']);
$employee = InventoryData::insert('employees', ['name' => $tech->name, 'email' => $tech->email, 'phone' => $tech->phone, 'salary' => 100, 'experience_level_id' => $level, 'user_id' => $tech->id]);
$events = [];
foreach ([1, 2] as $i) {
    $event = App\Models\Event::forceCreate(['date' => '2026-12-18', 'event_date' => '2026-12-18 '.($i === 1 ? '18:00:00' : '21:00:00'), 'phone' => '3120000203', 'client_name' => 'Cliente ficticio de aceptación '.$i, 'event_address' => 'Lugar ficticio '.$i, 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $location, 'responsible_technician_id' => $tech->id, 'planned_departure_at' => '2026-12-18 16:00:00', 'expected_return_at' => '2026-12-19 02:00:00', 'price' => 5300, 'advance' => 1500]);
    DB::table('employee_event')->insert(['event_id' => $event->id, 'employee_id' => $employee, 'created_at' => now(), 'updated_at' => now()]);
    InventoryData::insert('event_requirements', ['event_id' => $event->id, 'requirement_type' => 'specific_product', 'product_id' => $products['consumable'], 'quantity_required' => 1, 'snapshot' => ['product_name' => 'Cinta de montaje']]);
    $events[] = $event->id;
}
$template = app(App\Services\Inventory\EventKitService::class)->template($actor, ['request_id' => (string) Illuminate\Support\Str::uuid(), 'name' => 'Kit de aceptación', 'components' => [['product_id' => $products['goggles'], 'quantity' => '4.000'], ['product_id' => $products['radio'], 'quantity' => '2.000']]]);
$kit = app(App\Services\Inventory\EventKitService::class)->create($actor, ['request_id' => (string) Illuminate\Support\Str::uuid(), 'template_id' => $template['id'], 'warehouse_location_id' => $location, 'components' => [['product_id' => $products['goggles'], 'quantity' => '3.000'], ['product_id' => $products['radio'], 'quantity' => '2.000']], 'notes' => 'Un lente faltante previo a la entrega, informado en el préstamo.']);
$f['connected'] = ['warehouse_user' => $actor->id, 'technician' => $tech->id, 'recipient' => $other->id, 'warehouse' => $location, 'quarantine' => $quarantine, 'products' => $products, 'events' => $events, 'kit' => $kit['kit']['id']];
file_put_contents($manifest, json_encode($f, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo json_encode($f['connected'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
