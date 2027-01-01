<?php

namespace Tests\Integration;

use App\Models\User;
use App\Services\Cashier\SalePaymentFilter;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class SalesPaymentFilterMysqlTest extends TestCase
{
    public function test_native_json_filter_and_legacy_numeric_casts_in_disposable_mysql(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('Requires explicit local MySQL opt-in.');
        }
        $database = DisposableMysqlDatabase::create();
        try {
            $database->activate();
            $database->migrate();
            $user = User::factory()->create(['phone' => '3120009091']);
            $add = function (string $method, array $receipt) use ($user): int {
                $id = DB::table('sales')->insertGetId(['client_name' => 'Prueba sintética', 'client_email' => '', 'client_phone' => '', 'date' => '2026-12-24', 'status' => 'completed', 'total' => '50.00']);
                DB::table('cashier_receipts')->insert(['sale_id' => $id, 'received_by' => $user->id, 'amount_cents' => 5000, 'method' => $method, 'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR)]);

                return $id;
            };
            $legacy = $add('mixed', ['cash_received_cents' => 1000, 'change_cents' => 900, 'transfer_received_cents' => 4900]);
            $card = $add('mixed', ['payment_breakdown' => ['cash_cents' => 0, 'card_cents' => 5000]]);
            $cash = $add('cash', []);
            $changeOnly = $add('mixed', ['cash_received_cents' => 6000, 'change_cents' => 6000, 'transfer_received_cents' => 5000]);
            $read = function (string $method): array {
                $query = DB::table('sales');
                app(SalePaymentFilter::class)->apply($query, $method);

                return $query->orderBy('id')->pluck('id')->all();
            };
            $this->assertSame([$legacy, $cash], $read('cash'));
            $this->assertSame([$card], $read('card'));
            $this->assertSame([$legacy, $changeOnly], $read('transfer'));
            $this->assertSame([$legacy, $card, $changeOnly], $read('mixed'));
            $this->assertSame([], $read('unrecorded'));
            $this->assertSame(4, DB::table('sales')->count());
        } finally {
            $database->drop();
        }
    }
}
