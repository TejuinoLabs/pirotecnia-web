<?php

ob_start();
require __DIR__.'/create-event-real-fixture.php';
ob_end_clean();
use App\Services\Packages\PackageEditions;
use Illuminate\Support\Str;

$content = ['kind' => 'standard', 'commercial' => ['name' => 'Servicio versionado QA', 'summary' => 'Presentación comercial sintética', 'description' => 'Contrato independiente del inventario físico.', 'price' => '2500.00', 'price_mode' => 'fixed', 'public_visible' => false, 'sort_order' => 0], 'requirements' => [['key' => (string) Str::uuid(), 'type' => 'generic', 'label' => 'Necesidad comercial QA', 'quantity' => '2.000', 'unit' => 'servicios', 'references' => [['product_id' => $products[0]]]]], 'options' => [], 'internal_notes' => 'INTERNO-NUNCA-PUBLICAR'];
$service = app(PackageEditions::class);
$s = $service->save($actor, null, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $content]);
$s = $service->publish($actor, $s['package']['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1]);
$event = App\Models\Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(2), 'phone' => '3125559013', 'client_name' => 'Evento versionado QA', 'event_address' => 'Ubicación sintética', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $warehouse, 'responsible_technician_id' => $tech->id]);
DB::table('employee_event')->insert(['event_id' => $event->id, 'employee_id' => $employee, 'created_at' => now(), 'updated_at' => now()]);
$event->packages()->attach($s['package']['id']);
$requirement = DB::table('event_requirements')->where('event_id', $event->id)->value('id');
$preparation = app(App\Services\Inventory\EventRealPreparation::class);
$preparation->mutate($actor, $event->id, 'allocate_real', ['request_id' => (string) Str::uuid(), 'expected_version' => $preparation->show($actor, $event->id)['version'], 'requirement_id' => $requirement, 'product_id' => $products[1], 'warehouse_location_id' => $warehouse, 'quantity' => '3.000']);
$manifest['versioned'] = ['event' => $event->id, 'requirement' => $requirement, 'warehouse' => $warehouse, 'products' => $products, 'package' => $s['package']['id'], 'technician' => $tech->id, 'version' => $s['package']['current_version_id']];
file_put_contents($eventFixtureManifest, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $manifest['versioned']], JSON_THROW_ON_ERROR).PHP_EOL;
