<?php

namespace Tests\Feature\Technicians;

use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Competing processes against a disposable SQLite file. No business database is touched. */
class EarningsConcurrencyTest extends TestCase
{
    private ?string $directory = null;

    private User $actor;

    private int $employee;

    private int $event;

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
        $this->actor = User::factory()->create(['role_id' => 1, 'phone' => '3121234567']);
        $this->employee = Data::insert('employees', ['name' => 'Técnico', 'email' => 'tech@example.test', 'phone' => '3120000000', 'salary' => '0']);
        $event = \App\Models\Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'Prueba', 'phone' => '3121110000', 'event_address' => 'Salón']);
        $event->employees()->attach($this->employee);
        $this->event = $event->id;
        app(\App\Services\Technicians\EarningsService::class)->configure($this->actor, $this->employee, $this->event, ['base' => '100.00', 'version' => 0]);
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
                        $receipt = app(\App\Services\Technicians\EarningsService::class)->pay(User::findOrFail($this->actor->id), $request);
                        $result = ['folio' => $receipt];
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

    private function request(): array
    {
        return ['employee_id' => $this->employee, 'idempotency_key' => (string) Str::uuid(), 'method' => 'cash', 'paid_on' => now()->toDateString(), 'allocations' => [['event_id' => $this->event, 'amount' => '70.00']]];
    }

    public function test_same_payment_uuid_creates_one_payment_across_processes(): void
    {
        $request = $this->request();
        $results = $this->compete([$request, $request]);
        $this->assertSame($results[0], $results[1]);
        $this->assertArrayHasKey('folio', $results[0]);
        $this->assertDatabaseCount('technician_payments', 1);
        $this->assertDatabaseCount('technician_payment_allocations', 1);
    }

    public function test_competing_payments_cannot_exceed_compensation(): void
    {
        $results = $this->compete([$this->request(), $this->request()]);
        $this->assertCount(1, array_filter($results, fn ($r) => isset($r['folio'])));
        $this->assertDatabaseCount('technician_payments', 1);
        $this->assertSame(7000, (int) DB::table('technician_payment_allocations')->sum('amount_cents'));
    }
}
