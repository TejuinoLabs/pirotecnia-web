<?php

namespace Tests\Integration;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosAccountService;
use App\Services\Cashier\PosDraftService;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class PosAccountsMysqlConcurrencyTest extends TestCase
{
    private ?DisposableMysqlDatabase $database = null;

    private ?string $directory = null;

    private User $seller;

    private int $location;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires opt-in local InnoDB and pcntl.');
        }
        $this->database = DisposableMysqlDatabase::create();
        $this->database->activate();
        $this->database->migrate();
        config(['pos.accounts.enabled' => true, 'pos.accounts.tokens_enabled' => true]);
        $this->directory = sys_get_temp_dir().'/pos-account-race-'.Str::uuid();
        mkdir($this->directory, 0700);
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
        $this->seller = User::factory()->create(['role_id' => 1, 'phone' => '3125550995']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->location = Data::insert('inventory_locations', ['name' => 'Carrera POS', 'code' => 'RACE-POS', 'type' => 'warehouse']);
        $role = DB::table('product_roles')->insertGetId(['name' => 'Mercancía']);
        $p = new Product;
        $p->forceFill(['name' => 'Artículo concurrente', 'sku' => 'RACE-001', 'description' => '', 'unit' => 'pza', 'product_role_id' => $role, 'sale_price' => '100.00', 'is_sellable' => true, 'tracks_inventory' => false, 'requires_document_review' => false])->save();
        $this->product = $p->id;
        request()->headers->set('X-POS-Device', (string) Str::uuid());
        $this->actingAs($this->seller);
    }

    protected function tearDown(): void
    {
        DB::disconnect('mysql');
        $this->database?->drop();
        if ($this->directory) {
            foreach (glob($this->directory.'/*') as $p) {
                unlink($p);
            }rmdir($this->directory);
        }
        parent::tearDown();
    }

    private function account(): array
    {
        return app(PosAccountService::class)->create($this->seller, ['request_id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'location_id' => $this->location]);
    }

    private function saveBody(array $a): array
    {
        return ['request_id' => (string) Str::uuid(), 'revision' => $a['revision'], 'date' => now()->toDateString(), 'location_id' => $this->location, 'items' => [['line_uuid' => (string) Str::uuid(), 'product_id' => $this->product, 'captured_name' => 'Artículo concurrente', 'price_tier' => 'unit', 'quantity' => '2', 'unit_price' => '100.00', 'reference_price' => '100.00', 'price_state' => 'registered']]];
    }

    private function race(callable $operation): array
    {
        DB::disconnect('mysql');
        $workers = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                DB::purge('mysql');
                request()->headers->set('X-POS-Device', (string) Str::uuid());
                $deadline = microtime(true) + 5;
                while (! is_file($this->directory.'/go') && microtime(true) < $deadline) {
                    usleep(10000);
                }
                try {
                    $value = ['ok' => true, 'value' => $operation($i)];
                } catch (\Throwable $e) {
                    $value = ['ok' => false, 'error' => $e instanceof \App\Services\Inventory\InventoryException ? $e->errorCode : get_class($e)];
                }
                file_put_contents($this->directory.'/result-'.$i, json_encode($value, JSON_THROW_ON_ERROR));
                exit(0);
            }$workers[] = $pid;
        }
        touch($this->directory.'/go');
        $deadline = microtime(true) + 25;
        foreach ($workers as $pid) {
            while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                if (microtime(true) > $deadline) {
                    posix_kill($pid, SIGKILL);
                    pcntl_waitpid($pid, $status);
                    $this->fail('Race exceeded deadline.');
                }usleep(10000);
            }$this->assertSame(0, pcntl_wexitstatus($status));
        }
        DB::purge('mysql');
        $results = [];
        for ($i = 0; $i < 2; $i++) {
            $results[] = json_decode(file_get_contents($this->directory.'/result-'.$i), true);
        }
        foreach ($results as $r) {
            $this->assertNotContains($r['error'] ?? null, [\Illuminate\Database\QueryException::class, \PDOException::class]);
        }

        return $results;
    }

    public function test_two_devices_confirm_only_one_sale(): void
    {
        $a = $this->account();
        $a = app(PosDraftService::class)->save($this->seller, $a['uuid'], $this->saveBody($a));
        $body = ['revision' => $a['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 20000, 'expected_total_cents' => 20000, 'physical_stock_confirmed' => true];
        $results = $this->race(fn () => app(PosDraftService::class)->confirm(User::findOrFail($this->seller->id), $a['uuid'], $body)['sale']['id']);
        $this->assertTrue($results[0]['ok'], json_encode($results));
        $this->assertTrue($results[1]['ok'], json_encode($results));
        $this->assertSame($results[0]['value'], $results[1]['value']);
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(1, DB::table('cashier_receipts')->count());
    }

    public function test_two_edits_of_one_revision_have_one_winner(): void
    {
        $a = $this->account();
        $body = $this->saveBody($a);
        $results = $this->race(function ($i) use ($a, $body) {
            $body['request_id'] = (string) Str::uuid();
            $body['items'][0]['quantity'] = (string) ($i + 1);

            return app(PosDraftService::class)->save(User::findOrFail($this->seller->id), $a['uuid'], $body)['revision'];
        });
        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $this->assertSame('DRAFT_REVISION_CONFLICT', array_values(array_filter($results, fn ($r) => ! $r['ok']))[0]['error']);
        $this->assertSame(1, (int) DB::table('pos_drafts')->where('uuid', $a['uuid'])->value('revision'));
    }

    public function test_one_reusable_token_cannot_have_two_live_accounts(): void
    {
        $a = $this->account();
        $b = $this->account();
        $t = (array) app(\App\Services\Cashier\PosAccountTokenService::class)->generate($this->seller, ['request_id' => (string) Str::uuid(), 'location_id' => $this->location, 'from' => 1, 'to' => 1])['data'][0];
        $results = $this->race(function ($i) use ($a, $b, $t) {
            $d = $i ? $b : $a;

            return app(\App\Services\Cashier\PosAccountTokenService::class)->change(User::findOrFail($this->seller->id), $t['id'], ['request_id' => (string) Str::uuid(), 'action' => 'assign', 'uuid' => $d['uuid'], 'revision' => $d['revision']])['uuid'];
        });
        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $this->assertSame(1, DB::table('pos_account_token_assignments')->whereNull('released_at')->count());
    }

    public function test_concurrent_creations_have_distinct_sequential_numbers(): void
    {
        $results = $this->race(fn () => app(PosAccountService::class)->create(User::findOrFail($this->seller->id), ['request_id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'location_id' => $this->location])['account']['number']);
        $this->assertTrue($results[0]['ok']);
        $this->assertTrue($results[1]['ok']);
        $numbers = array_column($results, 'value');
        sort($numbers);
        $this->assertSame([1, 2], $numbers);
    }
}
