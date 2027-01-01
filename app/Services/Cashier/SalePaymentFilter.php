<?php

namespace App\Services\Cashier;

use Illuminate\Database\Query\Builder;

/** Filters recorded sale receipts without multiplying rows or decoding private collection records. */
final class SalePaymentFilter
{
    public const METHODS = ['cash', 'card', 'transfer', 'mercadopago', 'mixed', 'pending', 'unrecorded'];

    public function apply(Builder $sales, string $method): void
    {
        abort_unless(in_array($method, self::METHODS, true), 422);
        if ($method === 'unrecorded') {
            $sales->whereNotExists(fn (Builder $receipts) => $receipts->selectRaw('1')->from('cashier_receipts as payments')->whereColumn('payments.sale_id', 'sales.id'));

            return;
        }
        $sales->whereExists(function (Builder $receipts) use ($method) {
            $receipts->selectRaw('1')->from('cashier_receipts as payments')->whereColumn('payments.sale_id', 'sales.id');
            if ($method === 'mixed') {
                $receipts->whereIn('payments.method', ['mixed', 'multiple']);

                return;
            }
            $receipts->where(function (Builder $match) use ($method) {
                $match->where('payments.method', $method);
                $component = ['cash' => 'cash_cents', 'card' => 'card_cents', 'transfer' => 'transfer_cents', 'mercadopago' => 'mercadopago_cents'][$method] ?? null;
                if ($component === null) {
                    return;
                }
                $match->orWhere(function (Builder $mixed) use ($method, $component) {
                    $mixed->whereIn('payments.method', ['mixed', 'multiple'])->where(function (Builder $amounts) use ($method, $component) {
                        $path = 'payments.receipt->payment_breakdown->'.$component;
                        $amounts->where($path, '>', 0)->orWhere(function (Builder $legacy) use ($method, $path) {
                            $legacy->whereNull($path);
                            $field = ['cash' => 'cash_received_cents', 'card' => 'card_cents', 'transfer' => 'transfer_received_cents', 'mercadopago' => 'other_cents'][$method];
                            $grammar = $legacy->getGrammar();
                            $amount = 'COALESCE(CAST('.$grammar->wrap('payments.receipt->'.$field).' AS DECIMAL(20, 0)), 0)';
                            // Change is not money applied to the sale, including in older mixed receipts.
                            $change = $method === 'cash' ? 'COALESCE(CAST('.$grammar->wrap('payments.receipt->change_cents').' AS DECIMAL(20, 0)), 0)' : '0';
                            $legacy->whereRaw($amount.' > '.$change);
                        });
                    });
                });
            });
        });
    }
}
