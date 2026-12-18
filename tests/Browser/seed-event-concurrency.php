<?php

$manifest = getenv('PSR_EVENT_FIXTURE_MANIFEST') ?: '/private/tmp/psr-event-operations-fixture.json';
if (! str_starts_with($manifest, '/private/tmp/')) {
    throw new RuntimeException('Temporary manifest required.');
}
$f = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
if ($f['root'] !== dirname(__DIR__, 2) || ! str_starts_with($f['database'], '/private/tmp/psr-event-operations-') || ! isset($f['connected']) || isset($f['concurrency'])) {
    throw new RuntimeException('Use the existing disposable fixture once.');
}
foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $f['database'], 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LARAVEL_STORAGE_PATH' => $f['storage'], 'APP_CONFIG_CACHE' => '/private/tmp/psr-engineering-audit/no-config-cache.php'] as $k => $v) {
    putenv($k.'='.$v);
    $_SERVER[$k] = $_ENV[$k] = $v;
}
require $f['root'].'/vendor/autoload.php';
$app = require $f['root'].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Services\Inventory\InventoryData;
use Illuminate\Support\Facades\DB;

$actor = App\Models\User::findOrFail($f['connected']['warehouse_user']);
$tech = App\Models\User::findOrFail($f['connected']['technician']);
Illuminate\Support\Facades\Auth::guard('api')->setUser($actor);
Illuminate\Support\Facades\Auth::guard('web')->setUser($actor);
Carbon\Carbon::setTestNow(Carbon\Carbon::parse($f['clock'], 'UTC'));
Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse($f['clock'], 'UTC'));
$p = app(App\Services\Inventory\ProductCatalogService::class)->save(['name' => 'Única herramienta para concurrencia', 'unit' => 'pza', 'product_role_id' => 1, 'is_returnable' => true, 'is_event_usable' => true, 'tracks_inventory' => true, 'requires_document_review' => false], $actor->id);
$warehouse = $f['connected']['warehouse'];
app(App\Services\Inventory\InventoryMovementService::class)->record($p['id'], 1, null, $warehouse, 'adjustment_in', $actor->id, 'Única unidad ficticia para prueba de concurrencia');
$event = App\Models\Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addHour(), 'phone' => '3120000209', 'client_name' => 'Concurrencia ficticia', 'event_address' => 'Prueba aislada', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $warehouse, 'responsible_technician_id' => $tech->id]);
$employee = DB::table('employees')->where('user_id', $tech->id)->value('id');
DB::table('employee_event')->insert(['employee_id' => $employee, 'event_id' => $event->id, 'created_at' => now(), 'updated_at' => now()]);
$req = InventoryData::insert('event_requirements', ['event_id' => $event->id, 'requirement_type' => 'specific_product', 'product_id' => $p['id'], 'quantity_required' => 1, 'snapshot' => ['product_name' => 'Única herramienta para concurrencia']]);
app(App\Services\Inventory\RequirementAllocationService::class)->allocate($event->id, $req, ['warehouse_location_id' => $warehouse, 'allocations' => [['product_id' => $p['id'], 'quantity' => 1]]], $actor);
$picking = app(App\Services\Inventory\EventPickingService::class)->create($event->id, $warehouse, $actor->id);
foreach ($picking['items'] as $i) {
    app(App\Services\Inventory\EventPickingService::class)->confirm($event->id, $picking['picking']['id'], $i->id, 1, $actor->id);
}
app(App\Services\Inventory\EventPickingService::class)->complete($event->id, $picking['picking']['id'], $actor->id);
app(App\Services\Inventory\EventPreparationService::class)->transition($event->id, true, $actor->id);
$event->refresh();
$service = app(App\Services\Inventory\EventDepartureService::class);
$state = $service->create($actor, ['request_id' => (string) Illuminate\Support\Str::uuid(), 'technician_id' => $tech->id, 'event_ids' => [$event->id], 'expected_versions' => [$event->id => $event->preparation_version], 'compatibility_reviewed' => true]);
$mutate = function ($action, $data, $user) use ($service, &$state) {
    $state = $service->mutate($user, $state['departure']['id'], $action, ['request_id' => (string) Illuminate\Support\Str::uuid(), 'expected_version' => $state['departure']['version']] + $data);
};
$mutate('deliver', ['items' => [['line_id' => $state['lines'][0]['id'], 'quantity' => '1.000']]], $actor);
$handoff = $state['handoffs'][0];
$mutate('receive', ['handoff_id' => $handoff['id'], 'items' => [['item_id' => $handoff['items'][0]['id'], 'quantity' => '1.000', 'condition' => 'good']]], $tech);
$mutate('issue_pass', ['handoff_id' => $handoff['id']], $actor);
$mutate('release', ['handoff_id' => $handoff['id']], $actor);
$item = DB::table('event_dispatch_items')->where('product_id', $p['id'])->value('id');
$f['concurrency'] = ['product_id' => $p['id'], 'dispatch_item_id' => $item, 'departure_id' => $state['departure']['id'], 'technician' => $tech->id, 'recipient' => $f['connected']['recipient'], 'warehouse_user' => $actor->id];
file_put_contents($manifest, json_encode($f, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo json_encode($f['concurrency'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
