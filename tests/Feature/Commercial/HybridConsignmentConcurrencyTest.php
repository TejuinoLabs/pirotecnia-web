<?php

namespace Tests\Feature\Commercial;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Shared acceptance races; the default fixture is a disposable SQLite file. */
class HybridConsignmentConcurrencyTest extends TestCase
{
    private ?string $directory = null;

    protected string $raceConnection = 'sqlite';

    private User $actor;

    private int $location;

    private int $product;

    private int $account;

    private int $payment;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Concurrent process tests require pcntl.');
        }
        $this->directory = sys_get_temp_dir().'/inventory-race-'.Str::uuid();
        mkdir($this->directory, 0700);
        $this->prepareRaceDatabase($this->directory);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Material']);
        $this->actor = User::factory()->create(['role_id' => 1, 'phone' => '3121234567']);
        $this->location = Data::insert('inventory_locations', ['name' => 'Almacén', 'code' => 'MAIN', 'type' => 'warehouse']);
        $reg = app(\App\Services\Cashier\PosShiftService::class)->registers($this->actor, ['location_id' => $this->location, 'name' => 'Caja concurrente']);
        app(\App\Services\Cashier\PosShiftService::class)->open($this->actor, ['uuid' => (string) Str::uuid(), 'register_id' => $reg['id'], 'opening_cents' => 0]);
        $product = new Product;
        $product->forceFill(['name' => 'Cable', 'description' => '', 'unit' => 'm', 'product_role_id' => 1, 'requires_document_review' => false])->save();
        $this->product = $product->id;
        app(\App\Services\Inventory\InventoryMovementService::class)->record($product->id, 100, null, $this->location, 'adjustment_in', $this->actor->id, 'Stock de concurrencia');
        $client = Data::insert('clients', ['name' => 'Cliente de carrera', 'phone' => '3125550120', 'active' => true]);
        $service = app(\App\Services\Commercial\ConsignmentService::class);
        $d = $service->create($this->actor, ['request_id' => (string) Str::uuid(), 'client_id' => $client, 'location_id' => $this->location, 'kind' => 'person', 'year' => (int) date('Y'), 'name' => 'Temporada de prueba']);
        $this->account = $d['summary']['id'];
        $service->command($this->actor, $this->account, 'delivery', ['request_id' => (string) Str::uuid(), 'date' => app(\App\Services\Commercial\OperationService::class)->today(), 'items' => [['product_id' => $product->id, 'quantity' => '10', 'unit_price' => '100']]]);
        $this->payment = $service->goods($this->account)[0]['id'];
    }

    protected function tearDown(): void
    {
        $this->closeRaceDatabase();
        if ($this->directory) {
            foreach (glob($this->directory.'/*') as $path) {
                unlink($path);
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    protected function prepareRaceDatabase(string $directory): void
    {
        $path = $directory.'/isolated.sqlite';
        touch($path);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $path]);
        DB::purge('sqlite');
    }

    protected function closeRaceDatabase(): void
    {
        DB::disconnect($this->raceConnection);
    }

    private function compete(array $requests): array
    {
        // Never share a live database socket across forked PHP processes.
        DB::disconnect($this->raceConnection);
        $workers = [];
        foreach ($requests as $index => $request) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'Could not start isolated worker.');
            if ($pid === 0) {
                DB::purge($this->raceConnection);
                if ($this->raceConnection === 'sqlite') {
                    DB::statement('PRAGMA busy_timeout = 1000');
                }
                $deadline = microtime(true) + 5;
                while (! file_exists($this->directory.'/go') && microtime(true) < $deadline) {
                    usleep(10000);
                }
                $result = [];
                // Technical lock failures are retried with the exact same draft/version, as a network retry would be.
                for ($attempt = 0; $attempt < 10; $attempt++) {
                    try {
                        $receipt = app(\App\Services\Commercial\ConsignmentService::class)->command(User::findOrFail($this->actor->id), $this->account, $request['action'], $request['body']);
                        $result = ['folio' => $receipt['operation_id']];
                        break;
                    } catch (\Throwable $e) {
                        $result = ['error' => $e instanceof \App\Services\Inventory\InventoryException ? $e->errorCode : get_class($e)];
                        $message = strtolower($e->getMessage());
                        if (! str_contains($message, 'locked') && ! str_contains($message, 'deadlock') && ! str_contains($message, 'lock wait timeout')) {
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

        $results = array_map(fn ($index) => json_decode(file_get_contents($this->directory.'/result-'.$index), true), array_keys($requests));
        foreach ($results as $result) {
            $this->assertNotContains($result['error'] ?? null, [\Illuminate\Database\QueryException::class, \PDOException::class], 'A database failure is not a business rejection.');
        }

        return $results;
    }

    public function test_two_returns_cannot_reserve_more_than_delivered(): void
    {
        $body = ['date' => app(\App\Services\Commercial\OperationService::class)->today(), 'closed_goods' => true, 'items' => [['line_id' => $this->payment, 'quantity' => '7']]];
        $results = $this->compete([['action' => 'return', 'body' => $body + ['request_id' => (string) Str::uuid()]], ['action' => 'return', 'body' => $body + ['request_id' => (string) Str::uuid()]]]);
        $this->assertCount(1, array_filter($results, fn ($r) => isset($r['folio'])));
        $this->assertSame(7000, (int) DB::table('commercial_lines')->where('delivery_line_id', $this->payment)->sum('commercial_quantity_milli'));
    }

    public function test_two_person_payments_cannot_reserve_an_overpayment(): void
    {
        $body = ['date' => app(\App\Services\Commercial\OperationService::class)->today(), 'amount' => '700', 'method' => 'cash'];
        $results = $this->compete([['action' => 'payment', 'body' => $body + ['request_id' => (string) Str::uuid()]], ['action' => 'payment', 'body' => $body + ['request_id' => (string) Str::uuid()]]]);
        $this->assertCount(1, array_filter($results, fn ($r) => isset($r['folio'])));
        $this->assertSame(70000, (int) DB::table('commercial_operations')->where('hybrid_action', 'payment')->sum('amount_cents'));
    }

    public function test_delivery_retry_from_competing_workers_moves_stock_once(): void
    {
        $request = ['action' => 'delivery', 'body' => ['request_id' => (string) Str::uuid(), 'date' => app(\App\Services\Commercial\OperationService::class)->today(), 'items' => [['product_id' => $this->product, 'quantity' => '3', 'unit_price' => '100']]]];
        $results = $this->compete([$request, $request]);
        $this->assertSame($results[0], $results[1]);
        $this->assertArrayHasKey('folio', $results[0]);
        $this->assertSame(2, DB::table('commercial_operations')->where('hybrid_action', 'delivery')->count());
        $this->assertSame(2, DB::table('inventory_movements')->where('source_type', 'hybrid_consignment')->count());
    }

    public function test_final_cut_and_new_delivery_cannot_close_an_unreconciled_account(): void
    {
        $service = app(\App\Services\Commercial\ConsignmentService::class);
        $date = app(\App\Services\Commercial\OperationService::class)->today();
        $payment = $service->command($this->actor, $this->account, 'payment', ['request_id' => (string) Str::uuid(), 'date' => $date, 'amount' => '1000', 'method' => 'cash']);
        $reviewer = User::factory()->create(['role_id' => 1, 'phone' => '3125550130']);
        $service->command($reviewer, $this->account, 'approve', ['request_id' => (string) Str::uuid(), 'date' => $date, 'operation_id' => $payment['operation_id'], 'reason' => 'Revisión independiente concurrente']);
        $this->compete([
            ['action' => 'final_cut', 'body' => ['request_id' => (string) Str::uuid(), 'date' => $date, 'items' => [['line_id' => $this->payment, 'sold' => '10', 'kept' => '0']]]],
            ['action' => 'delivery', 'body' => ['request_id' => (string) Str::uuid(), 'date' => $date, 'items' => [['product_id' => $this->product, 'quantity' => '1', 'unit_price' => '100']]]],
        ]);
        DB::purge($this->raceConnection);
        $summary = $service->summary($this->account);
        $deliveries = DB::table('commercial_operations')->where('hybrid_action', 'delivery')->count();
        if ($summary['state'] === 'settled') {
            $this->assertSame(1, $deliveries);
            $this->assertSame(0, $summary['balance_cents']);
        } else {
            $this->assertSame('pending_settlement', $summary['state']);
            $this->assertSame(2, $deliveries);
            $this->assertSame(10000, $summary['balance_cents']);
        }
        $this->assertTrue($summary['financial_matches']);
    }
}
