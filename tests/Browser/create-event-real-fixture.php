<?php

// Reuses the guarded disposable harness; never selects the business database.
ob_start();
require __DIR__.'/create-event-operations-fixture.php';
ob_end_clean();
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;

$manifest = json_decode(file_get_contents($eventFixtureManifest), true, flags: JSON_THROW_ON_ERROR);
if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== $eventFixtureDatabase) {
    throw new RuntimeException('Disposable fixture required.');
}
$role = App\Models\Role::firstOrCreate(['name' => 'technician']);
$tech = App\Models\User::factory()->create(['role_id' => $role->id, 'phone' => '3125559010', 'name' => 'Técnico sintético']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
$level = Data::insert('experience_levels', ['name' => 'Sintético', 'description' => 'QA']);
$employee = Data::insert('employees', ['name' => $tech->name, 'email' => $tech->email, 'phone' => $tech->phone, 'salary' => 100, 'experience_level_id' => $level, 'user_id' => $tech->id]);
$products = [];
foreach (['Original contratado', 'Producto físico alternativo', 'Adicional sin control'] as $i => $name) {
    $p = new App\Models\Product;
    $p->forceFill(['name' => $name, 'description' => 'Datos sintéticos', 'sku' => 'REAL-QA-'.$i, 'unit' => $i === 1 ? 'kg' : 'pz', 'product_role_id' => 1, 'active' => true, 'is_event_usable' => true, 'tracks_inventory' => $i !== 2, 'requires_document_review' => false])->save();
    $products[] = $p->id;
    if ($i !== 2) {
        app(App\Services\Inventory\InventoryMovementService::class)->record($p->id, 10, null, $warehouse, 'adjustment_in', $actor->id, 'Existencia sintética');
    }
}
$package = App\Models\Package::forceCreate(['name' => 'Paquete QA', 'price' => 7000]);
Data::insert('package_requirements', ['package_id' => $package->id, 'requirement_type' => 'specific_product', 'product_id' => $products[0], 'quantity' => 2, 'active' => true]);
$event = App\Models\Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(2), 'phone' => '3125559011', 'client_name' => 'Preparación real · datos sintéticos', 'event_address' => 'Ubicación QA', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $warehouse, 'responsible_technician_id' => $tech->id]);
DB::table('employee_event')->insert(['event_id' => $event->id, 'employee_id' => $employee, 'created_at' => now(), 'updated_at' => now()]);
$event->packages()->attach($package->id, ['quantity' => 1, 'price' => 6500]);
app(App\Services\Inventory\EventRequirementService::class)->snapshot($event, $actor->id);
$manifest['real'] = ['event' => $event->id, 'requirement' => DB::table('event_requirements')->where('event_id', $event->id)->value('id'), 'warehouse' => $warehouse, 'products' => $products, 'package' => $package->id, 'technician' => $tech->id];
$manifest['connected']['technician'] = $tech->id;
file_put_contents($eventFixtureManifest, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $manifest['real']], JSON_THROW_ON_ERROR).PHP_EOL;
