<?php

namespace Tests\Feature\Inventory;

use App\Models\Event;
use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Two real PHP workers compete against an isolated file database, never the configured business DB. */
class InventoryConcurrencyTest extends TestCase
{
    public function test_sale_and_event_reservation_cannot_commit_the_same_units(): void
    {
        $directory = sys_get_temp_dir().'/inventory-race-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $database = $directory.'/isolated.sqlite';
        touch($database);
        $original = config('database.connections.sqlite');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $database, 'database.connections.sqlite.busy_timeout' => 10000]);
        DB::purge('sqlite');
        $workers = [];
        try {
            $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
            DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
            DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
            $actor = User::factory()->create(['role_id' => 1, 'phone' => '3129990000']);
            $product = Product::create(['name' => 'Artículo concurrente', 'description' => '', 'unit' => 'pz', 'product_role_id' => 1, 'active' => true, 'tracks_inventory' => true, 'is_sellable' => true, 'is_event_usable' => true]);
            $location = InventoryData::insert('inventory_locations', ['name' => 'Almacén aislado', 'code' => 'RACE', 'type' => 'warehouse']);
            app(InventoryMovementService::class)->record($product->id, 10, null, $location, 'adjustment_in', $actor->id, 'Stock real para prueba concurrente');
            $event = Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDays(5), 'client_name' => 'Evento concurrente', 'phone' => '3129990000', 'event_address' => 'Lugar']);
            $event->products()->attach($product->id, ['quantity' => 8, 'price' => 0]);
            $script = <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app=require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['app.env'=>'testing','database.default'=>'sqlite','database.connections.sqlite.database'=>$argv[2].'/isolated.sqlite','database.connections.sqlite.busy_timeout'=>10000,'queue.default'=>'sync','cache.default'=>'array','mail.default'=>'array']);
Illuminate\Support\Facades\DB::purge('sqlite');
[$actor,$product,$location,$event]=array_map('intval',array_slice($argv,4,4));
file_put_contents($argv[2].'/'.$argv[3].'.ready','ready');
$deadline=microtime(true)+10;
while(!file_exists($argv[2].'/go')){if(microtime(true)>$deadline)exit(3);usleep(1000);}
try {
    if($argv[3]==='event')app(App\Services\Inventory\InventorySupplyService::class)->synchronize(App\Models\Event::findOrFail($event),$actor,$location);
    else app(App\Services\Inventory\SaleService::class)->save(['date'=>now()->toDateString(),'client_name'=>'Venta concurrente','warehouse_location_id'=>$location,'status'=>'completed','items'=>[['product_id'=>$product,'quantity'=>8,'unit_price'=>10]]],$actor);
    echo 'committed';
}catch(App\Services\Inventory\InventoryException $e){echo 'rejected:'.$e->getMessage();}
WORKER;
            file_put_contents($directory.'/worker.php', $script);
            foreach (['event', 'sale'] as $name) {
                $workers[$name] = new Process([PHP_BINARY, $directory.'/worker.php', base_path(), $directory, $name, (string) $actor->id, (string) $product->id, (string) $location, (string) $event->id]);
                $workers[$name]->setTimeout(20);
                $workers[$name]->start();
            }
            $deadline = microtime(true) + 10;
            while (! file_exists($directory.'/event.ready') || ! file_exists($directory.'/sale.ready')) {
                if (microtime(true) > $deadline) {
                    $this->fail('Los procesos no alcanzaron la barrera.');
                }usleep(1000);
            }
            touch($directory.'/go');
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            }
            DB::reconnect('sqlite');
            $physical = (float) DB::table('inventory_balances')->where('product_id', $product->id)->where('location_id', $location)->value('quantity');
            $reserved = (float) DB::table('requirement_allocations')->where('product_id', $product->id)->whereIn('status', ['reserved', 'picked'])->sum('quantity');
            $sold = (float) DB::table('inventory_movements')->where('movement_type', 'sale')->sum('quantity');
            $this->assertGreaterThanOrEqual(0, $physical);
            $this->assertLessThanOrEqual($physical, $reserved);
            $this->assertLessThanOrEqual(10, $sold + $reserved);
            $this->assertEquals(10, $physical + $sold);
            $this->assertStringContainsString('committed', $workers['event']->getOutput());
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            DB::disconnect('sqlite');
            config(['database.connections.sqlite' => $original]);
            DB::purge('sqlite');
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }rmdir($directory);
        }
    }
}
