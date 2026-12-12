<?php

// Synthetic regression scenario only. Never points to the application's database.
$fixture = getenv('PSR_FIXTURE_DB') ?: '/private/tmp/psr-event-preparation-v2.sqlite';
if (! str_starts_with($fixture, '/private/tmp/') || file_exists($fixture)) {
    throw new RuntimeException('Use a new isolated SQLite file under /private/tmp.');
}
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $fixture, 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $fixture]);
touch($fixture);
Illuminate\Support\Facades\DB::purge();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
use App\Services\Inventory\InventoryData;

$role = App\Models\Role::create(['name' => 'admin']);
$actor = App\Models\User::factory()->create(['role_id' => $role->id, 'phone' => '3125550011', 'name' => 'Responsable de prueba']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
Illuminate\Support\Facades\DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto de prueba']);
$warehouse = InventoryData::insert('inventory_locations', ['name' => 'Almacén de prueba', 'code' => 'TEST', 'type' => 'warehouse']);
$event = App\Models\Event::forceCreate(['id' => 544, 'date' => now()->toDateString(), 'event_date' => now()->addDays(7), 'phone' => '3125550012', 'client_name' => 'Cliente de demostración', 'event_address' => 'Ubicación de prueba', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $warehouse]);
InventoryData::insert('event_preparations', ['event_id' => $event->id, 'status' => 'in_progress', 'responsible_id' => $actor->id, 'started_at' => now()]);
foreach ([['Producto solicitado sin registro', null], ['Producto con cero confirmado', 0], ['Producto disponible', 12], ['Producto reservado', 8]] as $i => [$name,$quantity]) {
    $p = new App\Models\Product;
    $p->forceFill(['id' => 110 + $i, 'product_role_id' => 1, 'name' => $name, 'sku' => 'PREP-'.($i + 1), 'description' => 'Datos sintéticos', 'unit' => 'pz', 'tracks_inventory' => true, 'is_event_usable' => true, 'active' => true])->save();
    $id = InventoryData::insert('event_requirements', ['id' => 618 + $i, 'event_id' => $event->id, 'requirement_type' => 'specific_product', 'product_id' => $p->id, 'quantity_required' => 2, 'allow_substitution' => false, 'snapshot' => ['product_name' => $name]]);
    if ($quantity !== null) {
        InventoryData::insert('inventory_balances', ['product_id' => $p->id, 'location_id' => $warehouse, 'quantity' => $quantity]);
    }
    if ($i === 3) {
        InventoryData::insert('requirement_allocations', ['event_requirement_id' => $id, 'product_id' => $p->id, 'quantity' => 2, 'warehouse_location_id' => $warehouse, 'allocated_by' => $actor->id, 'allocated_at' => now()]);
        InventoryData::update('event_requirements', $id, ['quantity_allocated' => 2, 'status' => 'allocated']);
    }
}
echo json_encode(['database' => $fixture, 'event' => $event->id, 'requirement' => 618]);
