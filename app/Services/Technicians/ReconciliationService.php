<?php

namespace App\Services\Technicians;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReconciliationService
{
    public function __construct(private EarningsService $ledger) {}

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['items' => $message]);
        }
    }

    public function rate(User $actor, int $employee, array $data): void
    {
        $this->ledger->authorize($actor, 'configure');
        app(InventoryTransaction::class)->run(function () use ($actor, $employee, $data) {
            DB::table('employees')->where('id', $employee)->lockForUpdate()->firstOrFail();
            $old = DB::table('technician_default_rates')->where('employee_id', $employee)->first();
            $this->require((int) ($data['version'] ?? 0) === (int) ($old->version ?? 0), 'La tarifa cambió. Actualiza antes de guardar.');
            $base = isset($data['base']) && $data['base'] !== '' ? $this->ledger->money($data['base'], 'base') : null;
            $allowance = array_key_exists('allowance', $data) ? (isset($data['allowance']) && $data['allowance'] !== '' ? $this->ledger->money($data['allowance'], 'allowance') : null) : ($old->allowance_cents ?? null);
            if ($allowance !== ($old->allowance_cents ?? null) && app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
                app(\App\Services\Authorization\AuthorizationService::class)->authorize($actor, 'finance.allowance.record');
            }
            $values = ['allowance_cents' => $allowance, 'base_cents' => $base, 'version' => (int) ($old->version ?? 0) + 1, 'updated_by' => $actor->id, 'updated_at' => now()];
            if ($old) {
                DB::table('technician_default_rates')->where('id', $old->id)->update($values);
                $id = $old->id;
            } else {
                $id = DB::table('technician_default_rates')->insertGetId($values + ['employee_id' => $employee, 'created_at' => now()]);
            }
            app(AuditService::class)->record($actor->id, 'technician_default_rate_changed', 'technician_default_rate', $id, $values, (array) $old);
        });
    }

    public function bulkCompensation(User $actor, int $employee, array $items): void
    {
        $this->ledger->authorize($actor, 'configure');
        app(InventoryTransaction::class)->run(function () use ($actor, $employee, $items) {
            foreach ($items as $item) {
                $event = (int) $item['event_id'];
                $c = DB::table('technician_compensations')->where('employee_id', $employee)->where('event_id', $event)->first();
                $review = DB::table('technician_reconciliations')->where('employee_id', $employee)->where('event_id', $event)->first();
                $this->require(! $c || ((int) $c->base_cents + (int) $c->bonus_cents + (int) $c->allowance_cents + (int) $c->adjustment_cents > 0 && ! DB::table('technician_payment_allocations')->where('compensation_id', $c->id)->exists()), 'Una selección tiene movimientos. Edita ese acuerdo individualmente. No se aplicó ningún cambio.');
                $this->require(! $review || ($review->historical_paid_cents === null && ! in_array($review->status, ['paid_history', 'partial_history'], true)), 'No modifiques en lote acuerdos con pagos históricos.');
                $this->require((int) ($item['review_version'] ?? 0) === (int) ($review->version ?? 0), 'La conciliación cambió. Actualiza la selección.');
                $this->ledger->configure($actor, $employee, $event, ['base' => $item['base'], 'version' => $item['version']]);
            }
        });
    }

    public function reconcile(User $actor, int $employee, array $items, array $data): void
    {
        $this->ledger->authorize($actor, 'reconcile');
        app(InventoryTransaction::class)->run(function () use ($actor, $employee, $items, $data) {
            DB::table('employees')->where('id', $employee)->lockForUpdate()->firstOrFail();
            $statuses = ['paid_history', 'pending', 'partial_history', 'no_agreement', 'not_applicable'];
            $this->require(in_array($data['status'], $statuses, true), 'Selecciona un resultado de revisión válido.');
            foreach ($items as $item) {
                $event = DB::table('events')->where('id', $item['event_id'])->lockForUpdate()->firstOrFail();
                $this->require(\Carbon\CarbonImmutable::parse($event->event_date, config('mobile.event_timezone', 'America/Mexico_City'))->isPast(), 'Solo puedes conciliar eventos históricos.');
                $c = DB::table('technician_compensations')->where('employee_id', $employee)->where('event_id', $event->id)->first();
                $this->require($c || DB::table('employee_event')->where('employee_id', $employee)->where('event_id', $event->id)->exists(), 'El técnico no pertenece al evento.');
                $this->require(! $c || ! DB::table('technician_payment_allocations')->where('compensation_id', $c->id)->exists(), 'Este evento ya tiene transacciones. Utiliza el historial de pagos; no dupliques su conciliación.');
                $old = DB::table('technician_reconciliations')->where('employee_id', $employee)->where('event_id', $event->id)->first();
                $this->require((int) $item['review_version'] === (int) ($old->version ?? 0) && (int) $item['version'] === (int) ($c->version ?? 0), 'El registro cambió. Actualiza antes de confirmar.');
                $base = isset($item['base']) && $item['base'] !== '' ? $item['base'] : null;
                $this->require(! in_array($data['status'], ['no_agreement', 'not_applicable'], true) || $base === null, 'Esta clasificación no admite una remuneración acordada.');
                if ($base !== null) {
                    // Reconciliation can correct opening facts, but never transactions already posted.
                    $cdata = ['base' => $base, 'version' => (int) ($c->version ?? 0), 'bonus' => $c ? \App\Services\Commercial\Fixed::money((int) $c->bonus_cents) : '0', 'allowance' => $c ? \App\Services\Commercial\Fixed::money((int) $c->allowance_cents) : '0', 'adjustment' => $c ? \App\Services\Commercial\Fixed::money((int) $c->adjustment_cents) : '0', 'notes' => $c->notes ?? null];
                    if ($event->status === 'cancelled') {
                        $cdata['cancellation'] = $base;
                    }
                    // Independent permission: reconciliation also authorizes specifying an opening agreement.
                    $this->ledger->configure($actor, $employee, $event->id, $cdata, true);
                    $c = DB::table('technician_compensations')->where('employee_id', $employee)->where('event_id', $event->id)->first();
                }
                $total = $c ? ($event->status === 'cancelled' ? (int) ($c->cancellation_cents ?? 0) : (int) $c->base_cents + (int) $c->bonus_cents + (int) $c->allowance_cents + (int) $c->adjustment_cents) : null;
                $paid = isset($item['paid']) && $item['paid'] !== '' ? $this->ledger->money($item['paid'], 'paid') : null;
                $status = $data['status'];
                if ($status === 'pending') {
                    $this->require($total !== null && $total > 0, 'Indica la remuneración acordada para confirmar una deuda histórica.');
                    $paid = 0;
                }
                if ($status === 'partial_history') {
                    $this->require($total !== null && $paid !== null && $paid > 0 && $paid < $total, 'Para un pago parcial indica el total acordado y un importe recibido mayor que cero y menor al total.');
                }
                if ($status === 'paid_history' && $paid !== null && $total !== null) {
                    $this->require($paid === $total, 'Si conoces ambos importes, un pago histórico completo debe coincidir con el total acordado.');
                }
                if (in_array($status, ['no_agreement', 'not_applicable'], true)) {
                    $this->require($paid === null, 'Esta clasificación no admite importes pagados.');
                }
                $paidOn = $data['historical_paid_on'] ?? null;
                $this->require(in_array($status, ['paid_history', 'partial_history'], true) || ! $paidOn, 'La fecha de pago solo aplica a pagos históricos.');
                $values = ['status' => $status, 'historical_paid_cents' => $paid, 'historical_paid_on' => $paidOn, 'notes' => $data['notes'] ?? null, 'evidence_path' => $data['evidence_path'] ?? ($old->evidence_path ?? null), 'version' => (int) ($old->version ?? 0) + 1, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'updated_at' => now()];
                if ($old) {
                    DB::table('technician_reconciliations')->where('id', $old->id)->update($values);
                    $id = $old->id;
                } else {
                    $id = DB::table('technician_reconciliations')->insertGetId($values + ['employee_id' => $employee, 'event_id' => $event->id, 'created_at' => now()]);
                }
                app(AuditService::class)->record($actor->id, 'technician_historical_reconciliation', 'technician_reconciliation', $id, $values, (array) $old);
            }
        });
    }
}
