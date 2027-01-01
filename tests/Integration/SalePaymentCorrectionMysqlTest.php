<?php

namespace Tests\Integration;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Cashier\CashierService;
use App\Services\Cashier\SaleCorrectionService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryException;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class SalePaymentCorrectionMysqlTest extends TestCase
{
    public function test_concurrent_corrections_commit_only_one_payment_distribution_and_stock_revision(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires explicit local MySQL opt-in and pcntl.');
        }
        $database = DisposableMysqlDatabase::create();
        $directory = sys_get_temp_dir().'/psr-sale-correction-race-'.Str::uuid();
        mkdir($directory, 0700);
        try {
            $database->activate();
            $database->migrate();
            $role = Role::create(['name' => 'admin']);
            $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550491']);
            $this->seed(\Database\Seeders\AuthorizationSeeder::class);
            Data::insert('product_roles', ['name' => 'Mercancía']);
            $location = Data::insert('inventory_locations', ['name' => 'Caja sintética', 'code' => 'SALE-RACE', 'type' => 'warehouse']);
            $product = Product::forceCreate(['name' => 'Producto sintético', 'sku' => 'SALE-RACE', 'description' => '', 'unit' => 'pz', 'sale_price' => '10.00', 'product_role_id' => 1, 'is_sellable' => true, 'tracks_inventory' => true, 'requires_document_review' => false]);
            app(InventoryMovementService::class)->record($product->id, 10, null, $location, 'adjustment_in', $actor->id, 'Fixture sintético');
            $sale = app(CashierService::class)->create($actor, ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente sintético', 'warehouse_location_id' => $location, 'method' => 'cash', 'cash_received_cents' => 1000, 'items' => [['product_id' => $product->id, 'quantity' => '1']]]);
            $id = $sale['sale']['id'];
            $body = ['expected_revision' => 0, 'client_name' => 'Cliente sintético', 'discount' => '0.00', 'tax' => '0.00', 'reason' => 'Reponer producto omitido', 'items' => [['product_id' => $product->id, 'quantity' => '2', 'unit_price' => '10.00']], 'payment' => ['cash_received_cents' => 1000, 'transfer_received_cents' => 0, 'card_received_cents' => 1000, 'card_reference' => 'SYNTHETIC-APPROVED', 'card_payment_confirmed' => true]];
            DB::disconnect('mysql');
            $workers = [];
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid);
                if ($pid === 0) {
                    DB::purge('mysql');
                    $deadline = microtime(true) + 5;
                    while (! is_file($directory.'/go') && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    try {
                        $user = User::findOrFail($actor->id);
                        $data = app(SaleCorrectionService::class)->validate($body);
                        app(IdempotencyService::class)->run($user->id, (string) Str::uuid(), 'sale:'.$id.':correction', $data, fn () => app(SaleCorrectionService::class)->save($user, $id, $data));
                        $result = 'saved';
                    } catch (InventoryException $error) {
                        $result = $error->errorCode;
                    } catch (\Throwable $error) {
                        $result = get_class($error);
                    }
                    file_put_contents($directory.'/result-'.$index, $result);
                    exit(0);
                }
                $workers[] = $pid;
            }
            touch($directory.'/go');
            foreach ($workers as $pid) {
                $deadline = microtime(true) + 20;
                while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                    if (microtime(true) > $deadline) {
                        posix_kill($pid, SIGKILL);
                        pcntl_waitpid($pid, $status);
                        $this->fail('Correction exceeded deadline.');
                    }
                    usleep(10000);
                }
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            DB::purge('mysql');
            $results = [file_get_contents($directory.'/result-0'), file_get_contents($directory.'/result-1')];
            sort($results);
            $this->assertSame(['SALE_REVISION_CONFLICT', 'saved'], $results);
            $this->assertDatabaseCount('sale_revisions', 1);
            $this->assertDatabaseCount('cashier_receipts', 1);
            $this->assertDatabaseHas('sales', ['id' => $id, 'edit_revision' => 1, 'total' => '20.00']);
            $this->assertSame(8.0, (float) DB::table('inventory_balances')->where('product_id', $product->id)->value('quantity'));
            $receipt = Data::json(DB::table('cashier_receipts')->value('receipt'));
            $this->assertSame(1000, $receipt['card_cents']);
        } finally {
            $database->drop();
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
