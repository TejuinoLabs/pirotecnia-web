<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

final class PosSaleReceivableService
{
    public function available(): bool
    {
        return Schema::hasTable('pos_sale_receivables');
    }

    public function receipt(int $saleId, array $receipt): array
    {
        if (! $this->available() || ! ($debt = DB::table('pos_sale_receivables')->where('sale_id', $saleId)->first())) {
            return $receipt;
        }
        $payment = $debt->payment_receipt ? json_decode(Crypt::decryptString($debt->payment_receipt), true, flags: JSON_THROW_ON_ERROR) : [];
        $cancelled = DB::table('sales')->where('id', $saleId)->value('status') === 'cancelled';

        return array_replace($receipt, $payment, [
            'total_cents' => (int) $debt->total_cents,
            'balance_due_cents' => $debt->paid_at || $cancelled ? 0 : (int) $debt->total_cents,
            'payment_status' => $cancelled ? 'cancelled' : ($debt->paid_at ? 'paid' : 'pending'),
            'payment_recorded' => (bool) $debt->paid_at,
            'deferred_delivery_payment' => true,
        ]);
    }

    public function pending(User $actor): array
    {
        app(PosAccess::class)->authorize($actor, 'sales.record_own');
        abort_unless($this->available(), 503, 'Falta habilitar las cuentas por cobrar del POS.');
        $access = app(PosAccess::class);
        $locations = app(CashierService::class)->locations($actor)->pluck('id');
        $branch = $access->scoped($actor) ? $locations->filter(fn ($id) => $access->at($actor, 'sales.view', $id))->all() : [];
        $own = $locations->filter(fn ($id) => $access->at($actor, 'sales.view_own', $id))->all();
        $rows = DB::table('pos_sale_receivables as r')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->whereNull('r.paid_at')->where('s.status', 'completed')
            ->where(fn ($q) => $q->whereIn('s.warehouse_location_id', $branch)->orWhere(fn ($q) => $q->where('s.created_by', $actor->id)->whereIn('s.warehouse_location_id', $own)))
            ->orderBy('r.id')->limit(100)->get(['r.sale_id', 'r.total_cents', 's.client_name', 's.date']);

        return $rows->map(fn ($row) => ['sale_id' => $row->sale_id, 'total_cents' => (int) $row->total_cents, 'client_name' => $row->client_name, 'date' => $row->date])->all();
    }

    /** A single full settlement: no second sale, inventory issue or replacement of the original receipt. */
    public function settle(User $actor, int $saleId, array $input): array
    {
        app(PosAccess::class)->authorize($actor, 'sales.record_own');
        abort_unless($this->available(), 503, 'Falta habilitar las cuentas por cobrar del POS.');
        $v = Validator::make($input, [
            'request_id' => ['required', 'uuid'], 'method' => ['required', 'in:cash,transfer,mixed'],
            'expected_total_cents' => ['required', 'integer', 'min:1'],
            'cash_received_cents' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'transfer_received_cents' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'transfer_reference' => ['nullable', 'string', 'max:255'],
        ])->validate();
        // Authorize before returning any cached idempotent response.
        app(CashierService::class)->show($actor, $saleId);

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'pos-receivable:'.$saleId, $v, function () use ($actor, $saleId, $v) {
            $sale = Data::get('sales', $saleId, true);
            $debt = DB::table('pos_sale_receivables')->where('sale_id', $saleId)->lockForUpdate()->first();
            Data::assert($sale->status === 'completed' && $debt && ! $debt->paid_at, 'La venta ya no tiene un saldo pendiente de cobro.', 'RECEIVABLE_NOT_PENDING');
            abort_unless(app(PosAccess::class)->at($actor, 'sales.record_own', $sale->warehouse_location_id), 403);
            $total = (int) $debt->total_cents;
            $cash = (int) $v['cash_received_cents'];
            $bank = (int) $v['transfer_received_cents'];
            Data::assert((int) $v['expected_total_cents'] === $total, 'El saldo cambió. Consulta la venta antes de cobrar.', 'PRICE_CHANGED');
            Data::assert($bank <= $total && $cash + $bank >= $total, 'El dinero recibido debe cubrir el saldo completo.', 'CASH_INSUFFICIENT');
            Data::assert(($v['method'] !== 'cash' || $bank === 0) && ($v['method'] !== 'transfer' || $cash === 0) && ($v['method'] !== 'mixed' || ($cash > 0 && $bank > 0)), 'Los importes no corresponden al método de pago.');
            $payment = ['amount_cents' => $total, 'method' => $v['method'], 'cash_received_cents' => $cash,
                'transfer_received_cents' => $bank, 'change_cents' => $cash + $bank - $total,
                'transfer_reference' => $v['transfer_reference'] ?? null, 'payment_received_at' => now()->toIso8601String()];
            DB::table('pos_sale_receivables')->where('id', $debt->id)->update(['paid_at' => now(), 'paid_by' => $actor->id, 'payment_receipt' => Crypt::encryptString(json_encode($payment, JSON_THROW_ON_ERROR)), 'updated_at' => now()]);
            app(PosShiftService::class)->attach($actor, $sale->warehouse_location_id, 'receivable_payment', $debt->id, $payment);
            app(AuditService::class)->record($actor->id, 'pos_receivable_paid', 'sale', $saleId, ['amount_cents' => $total, 'method' => $v['method'], 'request_id' => $v['request_id']]);

            return app(CashierService::class)->show($actor, $saleId);
        });
    }
}
