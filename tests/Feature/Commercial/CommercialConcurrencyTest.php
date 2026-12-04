<?php

namespace Tests\Feature\Commercial;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Competing processes against a disposable SQLite file. No business database is touched. */
class CommercialConcurrencyTest extends TestCase
{
    private ?string $directory = null;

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
        $this->account = app(\App\Services\Commercial\AccountService::class)->save($this->actor, ['name' => 'Concurrency', 'type' => 'stand', 'mode' => 'consignment', 'principal_id' => $this->actor->id, 'active' => true, 'authorization' => 'approved'])['id'];
        $ops = app(\App\Services\Commercial\OperationService::class);
        $op = $ops->create($this->account, $this->actor, ['request_id' => (string) Str::uuid()]);
        $op = $ops->save($this->account, $op['id'], $this->actor, $op['version'], ['type' => 'payment', 'date' => $ops->today(), 'currency' => 'MXN', 'amount' => '100.00', 'method' => 'cash', 'document_reviewed' => false, 'items' => []]);
        $op = $ops->submit($this->account, $op['id'], $this->actor, $op['version']);
        $this->payment = $ops->confirm($this->account, $op['id'], $this->actor, $op['version'])['id'];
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

    private function compete(array $requests): array
    {
        $workers = [];
        foreach ($requests as $index => $request) {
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
                        $receipt = app(\App\Services\Commercial\OperationService::class)->apply($this->account, $this->payment, User::findOrFail($this->actor->id), $request);
                        $result = ['folio' => $receipt['id']];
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

        return array_map(fn ($index) => json_decode(file_get_contents($this->directory.'/result-'.$index), true), array_keys($requests));
    }

    public function test_same_application_uuid_creates_one_entry_across_processes(): void
    {
        $request = ['request_id' => (string) Str::uuid(), 'amount' => '70.00'];
        $results = $this->compete([$request, $request]);
        $this->assertSame($results[0], $results[1]);
        $this->assertArrayHasKey('folio', $results[0]);
        $this->assertDatabaseCount('commercial_applications', 1);
        $this->assertDatabaseCount('commercial_ledger', 1);
    }

    public function test_competing_applications_cannot_exceed_confirmed_payment(): void
    {
        $results = $this->compete([
            ['request_id' => (string) Str::uuid(), 'amount' => '70.00'],
            ['request_id' => (string) Str::uuid(), 'amount' => '70.00'],
        ]);
        $this->assertCount(1, array_filter($results, fn ($r) => isset($r['folio'])));
        $this->assertDatabaseCount('commercial_applications', 1);
        $this->assertSame(7000, (int) DB::table('commercial_applications')->sum('amount_cents'));
        $this->assertSame(-7000, (int) DB::table('commercial_ledger')->sum('amount_cents'));
    }
}
