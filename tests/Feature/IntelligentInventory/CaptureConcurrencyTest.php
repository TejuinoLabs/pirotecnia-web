<?php

namespace Tests\Feature\IntelligentInventory;

use App\Models\Product;
use App\Models\User;
use App\Services\IntelligentInventory\CaptureService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Actual competing connections on a disposable SQLite file, never the configured business database. */
class CaptureConcurrencyTest extends TestCase
{
    private ?string $directory = null;

    private User $actor;

    private int $location;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Concurrent process tests require pcntl.');
        }
        $this->directory = sys_get_temp_dir().'/inventory-race-'.Str::uuid();
        mkdir($this->directory, 0700);
        $path = $this->directory.'/isolated.sqlite';
        touch($path);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $path]);
        DB::purge('sqlite');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Material']);
        $this->actor = User::factory()->create(['role_id' => 1, 'phone' => '3121234567']);
        $this->location = Data::insert('inventory_locations', ['name' => 'Almacén', 'code' => 'MAIN', 'type' => 'warehouse']);
        $product = new Product;
        $product->forceFill(['name' => 'Cable', 'description' => '', 'unit' => 'm', 'product_role_id' => 1, 'requires_document_review' => false])->save();
        $this->product = $product->id;
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        if ($this->directory) {
            foreach (glob($this->directory.'/*') as $path) {
                unlink($path);
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    private function reviewed(string $type, float $quantity): array
    {
        $service = app(CaptureService::class);
        $draft = $service->create($this->actor, ['request_id' => (string) Str::uuid(), 'text' => 'Registro para prueba de concurrencia']);

        return $service->save($draft['id'], $this->actor, $draft['version'], [
            'type' => $type, 'location_id' => $this->location, 'destination_id' => $type === 'transfer' ? $this->destination : null,
            'document_reviewed' => false, 'notes' => 'Validación transaccional',
            'items' => [['product_id' => $this->product, 'quantity' => $quantity, 'unit' => 'm', 'asset_ids' => []]],
        ]);
    }

    private int $destination;

    private function compete(array $drafts): array
    {
        $workers = [];
        foreach ($drafts as $index => $draft) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'Could not start isolated worker.');
            if ($pid === 0) {
                DB::purge('sqlite');
                DB::statement('PRAGMA busy_timeout = 1000');
                $deadline = microtime(true) + 5;
                while (! file_exists($this->directory.'/go') && microtime(true) < $deadline) {
                    usleep(10000);
                }
                $result = [];
                // Technical lock failures are retried with the exact same draft/version, as a network retry would be.
                for ($attempt = 0; $attempt < 10; $attempt++) {
                    try {
                        $receipt = app(CaptureService::class)->confirm($draft['id'], User::findOrFail($this->actor->id), $draft['version']);
                        $result = ['folio' => $receipt['receipt']['folio']];
                        break;
                    } catch (\Throwable $e) {
                        $result = ['error' => $e instanceof \App\Services\Inventory\InventoryException ? $e->errorCode : get_class($e)];
                        if (! str_contains(strtolower($e->getMessage()), 'locked')) {
                            break;
                        }
                        usleep(50000);
                    }
                }
                file_put_contents($this->directory.'/result-'.$index, json_encode($result));
                exit(0);
            }
            $workers[] = $pid;
        }
        touch($this->directory.'/go');
        $deadline = microtime(true) + 20;
        foreach ($workers as $pid) {
            while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                if (microtime(true) > $deadline) {
                    posix_kill($pid, SIGKILL);
                    pcntl_waitpid($pid, $status);
                    $this->fail('Isolated worker exceeded its deadline.');
                }
                usleep(10000);
            }
            $this->assertSame(0, pcntl_wexitstatus($status));
        }

        return array_map(fn ($index) => json_decode(file_get_contents($this->directory.'/result-'.$index), true), array_keys($drafts));
    }

    public function test_two_processes_confirming_one_draft_return_one_receipt_and_one_movement(): void
    {
        $draft = $this->reviewed('entry', 10);
        $results = $this->compete([$draft, $draft]);
        $this->assertSame($results[0], $results[1]);
        $this->assertArrayHasKey('folio', $results[0]);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product, 'quantity' => 10]);
    }

    public function test_competing_transfers_cannot_oversell_a_shared_balance(): void
    {
        $this->destination = Data::insert('inventory_locations', ['name' => 'Auxiliar', 'code' => 'AUX', 'type' => 'warehouse']);
        app(InventoryMovementService::class)->record($this->product, 10, null, $this->location, 'adjustment_in', $this->actor->id, 'Inicial');
        $results = $this->compete([$this->reviewed('transfer', 7), $this->reviewed('transfer', 7)]);
        $this->assertCount(1, array_filter($results, fn ($r) => isset($r['folio'])));
        $errors = array_values(array_filter($results, fn ($r) => isset($r['error'])));
        $this->assertSame('INVENTORY_STOCK_INSUFFICIENT', $errors[0]['error']);
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $this->location, 'quantity' => 3]);
        $this->assertDatabaseMissing('inventory_balances', ['location_id' => $this->destination, 'quantity' => 7]);
        $transfer = DB::table('inventory_transfers')->where('status', 'in_transit')->first();
        $this->assertNotNull($transfer);
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $transfer->transit_location_id, 'quantity' => 7]);
        $this->assertDatabaseCount('inventory_movements', 2);
        app(\App\Services\Inventory\InventoryTransferService::class)->transition($transfer->id, $this->actor, 'receive');
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $this->destination, 'quantity' => 7]);
        $this->assertDatabaseCount('inventory_movements', 3);
    }
}
