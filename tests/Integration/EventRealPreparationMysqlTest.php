<?php

namespace Tests\Integration;

use App\Models\Event;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\EventRealPreparation;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryException;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class EventRealPreparationMysqlTest extends TestCase
{
    public function test_two_warehouse_users_cannot_reserve_the_last_unit_for_different_events(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires explicit local InnoDB opt-in and pcntl.');
        }
        $database = DisposableMysqlDatabase::create();
        $directory = sys_get_temp_dir().'/psr-event-real-race-'.Str::uuid();
        mkdir($directory, 0700);
        try {
            $database->activate();
            $database->migrate();
            $role = Role::create(['name' => 'admin']);
            $actors = [User::factory()->create(['role_id' => $role->id, 'phone' => '3125551110']), User::factory()->create(['role_id' => $role->id, 'phone' => '3125551111'])];
            $this->seed(\Database\Seeders\AuthorizationSeeder::class);
            $productRole = DB::table('product_roles')->insertGetId(['name' => 'Producto sintético']);
            $warehouse = Data::insert('inventory_locations', ['name' => 'Almacén sintético', 'code' => 'ACTUAL-RACE', 'type' => 'warehouse']);
            $product = new Product;
            $product->forceFill(['name' => 'Última unidad sintética', 'sku' => 'ACTUAL-RACE', 'description' => 'Prueba aislada', 'unit' => 'pz', 'product_role_id' => $productRole, 'tracks_inventory' => true, 'active' => true, 'is_event_usable' => true, 'requires_document_review' => false])->save();
            app(InventoryMovementService::class)->record($product->id, 1, null, $warehouse, 'adjustment_in', $actors[0]->id, 'Saldo sintético');
            $commands = [];
            foreach ($actors as $actor) {
                $event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'phone' => '3125551112', 'client_name' => 'Evento sintético', 'event_address' => 'Prueba', 'status' => 'confirmed', 'logistics_status' => 'preparing', 'inventory_location_id' => $warehouse]);
                $r = Data::insert('event_requirements', ['event_id' => $event->id, 'requirement_type' => 'specific_product', 'product_id' => $product->id, 'quantity_required' => 1, 'snapshot' => ['product_name' => $product->name, 'quantity_required' => 1]]);
                $commands[] = ['event' => $event->id, 'actor' => $actor->id, 'payload' => ['request_id' => (string) Str::uuid(), 'expected_version' => app(EventRealPreparation::class)->show($actor, $event->id)['version'], 'requirement_id' => $r, 'product_id' => $product->id, 'warehouse_location_id' => $warehouse, 'quantity' => '1.000']];
            }
            DB::disconnect('mysql');
            $workers = [];
            foreach ($commands as $i => $command) {
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid);
                if ($pid === 0) {
                    DB::purge('mysql');
                    $deadline = microtime(true) + 5;
                    while (! is_file($directory.'/go') && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    try {
                        app(EventRealPreparation::class)->mutate(User::findOrFail($command['actor']), $command['event'], 'allocate_real', $command['payload']);
                        $result = ['ok' => true];
                    } catch (\Throwable $e) {
                        $result = ['ok' => false, 'error' => $e instanceof InventoryException ? $e->errorCode : get_class($e)];
                    }
                    file_put_contents($directory.'/result-'.$i, json_encode($result, JSON_THROW_ON_ERROR));
                    exit(0);
                }$workers[] = $pid;
            }
            touch($directory.'/go');
            $deadline = microtime(true) + 30;
            foreach ($workers as $pid) {
                while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                    if (microtime(true) > $deadline) {
                        posix_kill($pid, SIGKILL);
                        pcntl_waitpid($pid, $status);
                        $this->fail('Reservation race exceeded deadline.');
                    }usleep(10000);
                }$this->assertSame(0, pcntl_wexitstatus($status));
            }
            DB::purge('mysql');
            $results = [];
            foreach ($commands as $i => $command) {
                $results[] = json_decode(file_get_contents($directory.'/result-'.$i), true);
            }
            $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']));
            $this->assertSame('INVENTORY_STOCK_INSUFFICIENT', collect($results)->firstWhere('ok', false)['error']);
            $this->assertEquals(1, DB::table('requirement_allocations')->where('status', 'reserved')->sum('quantity'));
            $this->assertDatabaseCount('inventory_movements', 1);
        } finally {
            DB::disconnect('mysql');
            $database->drop();
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }rmdir($directory);
        }
    }
}
