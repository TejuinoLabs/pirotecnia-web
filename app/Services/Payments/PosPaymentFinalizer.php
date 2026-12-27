<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Cashier\PosAccess;
use App\Services\Cashier\PosDraftService;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Money verification survives any failure of the existing sale/inventory transaction. */
final class PosPaymentFinalizer
{
    public function assertContext(object $intent, User $actor): void
    {
        Data::assert((int) $intent->created_by === (int) $actor->id && $actor->status === 'active', 'El cobro debe finalizarse con el vendedor y la caja originales; requiere conciliación.', 'QR_ORIGINAL_SELLER');
        if ($intent->shift_id) {
            Data::assert(DB::table('pos_shifts')->where('id', $intent->shift_id)->where('active_owner', $actor->id)->where('location_id', $intent->location_id)->where('register_id', $intent->register_id)->where('status', 'open')->exists(), 'La caja original cerró. El pago se conserva para conciliación.', 'QR_ORIGINAL_SHIFT_CLOSED');
        } else {
            Data::assert(! app(PosAccess::class)->scoped($actor), 'La operación no conserva una caja válida. Requiere conciliación.');
        }
    }

    public function finish(string $uuid, ?User $operator = null, array $money = []): array
    {
        $intent = DB::table('pos_payment_intents')->where('uuid', $uuid)->firstOrFail();
        if ($operator) {
            app(PosPaymentService::class)->intent($operator, $uuid, 'checkout');
        }
        Data::assert($intent->status === 'approved' && $intent->verified_at, 'El proveedor no ha confirmado el pago.');
        if ($intent->applied_at) {
            return app(PosPaymentService::class)->present($intent);
        }
        Data::assert($intent->active_draft_id !== null, 'Hay un pago tardío de una operación cerrada. Requiere conciliación.');
        $actor = User::findOrFail($intent->created_by);
        $draft = DB::table('pos_drafts')->find($intent->draft_id);
        $previous = request();
        $local = Request::create('/api/cashier/drafts/'.$draft->uuid.'/confirm', 'POST');
        $local->setUserResolver(fn () => $actor);
        if ($draft->device_id) {
            $local->headers->set('X-POS-Device', $draft->device_id);
        }
        $local->attributes->set('pos_location', $intent->location_id);
        app()->instance('request', $local);
        try {
            Data::assert($actor->status === 'active', 'El vendedor original ya no está activo. Requiere conciliación.');
            if ($intent->shift_id) {
                Data::assert(DB::table('pos_shifts')->where('id', $intent->shift_id)->where('active_owner', $actor->id)->where('location_id', $intent->location_id)->where('register_id', $intent->register_id)->where('status', 'open')->exists(), 'La caja original cerró. El pago se conserva para conciliación.', 'QR_ORIGINAL_SHIFT_CLOSED');
            } else {
                Data::assert(! app(PosAccess::class)->scoped($actor), 'La operación no conserva una caja válida. Requiere conciliación.');
            }
            Data::assert((int) $draft->location_id === (int) $intent->location_id, 'La cuenta cambió de sucursal.');
            if ($draft->status !== 'confirmed') {
                $snapshot = app(PosPaymentSnapshot::class)->capture($actor, $draft);
                if ($intent->provider_account_id ?? null) {
                    app(NonPyrotechnicEligibility::class)->assertItems($snapshot['items']);
                }
                Data::assert(hash_equals($intent->snapshot_hash, app(PosPaymentSnapshot::class)->hash($snapshot)), 'El estado comercial cambió. El pago se conserva para conciliación.', 'QR_SNAPSHOT_CHANGED');
            }
            $cash = (int) ($money['cash_received_cents'] ?? 0);
            $bank = (int) ($money['transfer_received_cents'] ?? 0);
            Data::assert($operator || (! $intent->cash_applied_cents && ! $intent->transfer_applied_cents), 'Recibe los componentes previstos antes de finalizar.');
            if (! $draft->payment_request) {
                Data::assert($bank === (int) $intent->transfer_applied_cents, 'Verifica el importe exacto de la transferencia prevista.');
                Data::assert($cash >= (int) $intent->cash_applied_cents && ((int) $intent->cash_applied_cents > 0 || $cash === 0), 'El efectivo recibido no cubre el componente previsto.');
                if ($bank) {
                    Data::assert(($money['transfer_reference'] ?? '') === $intent->transfer_reference, 'La referencia no coincide con la transferencia prevista.');
                }
            }
            $body = $draft->payment_request ? json_decode(Crypt::decryptString($draft->payment_request), true, flags: JSON_THROW_ON_ERROR) : ['revision' => (int) $draft->revision, 'date' => now(config('pos.timezone'))->toDateString(), 'cash_received_cents' => $cash, 'transfer_received_cents' => $bank, 'transfer_reference' => $money['transfer_reference'] ?? null, 'expected_total_cents' => (int) $intent->total_cents, 'physical_stock_confirmed' => (bool) $intent->physical_stock_confirmed];
            // A repeated confirmation goes through the same persisted draft key and returns its existing receipt.
            $sale = app(PosDraftService::class)->confirm($actor, $draft->uuid, $body);
            DB::transaction(function () use ($intent, $sale) {
                $locked = DB::table('pos_payment_intents')->where('id', $intent->id)->lockForUpdate()->firstOrFail();
                if ($locked->applied_at) {
                    return;
                }
                Data::assert($locked->status === 'approved', 'El pago cambió durante la finalización. Requiere conciliación.');
                DB::table('pos_payment_intents')->where('id', $intent->id)->update(['sale_id' => $sale['sale']['id'], 'applied_at' => now(), 'reconciliation_reason' => null, 'updated_at' => now()]);
                app(PosPaymentService::class)->event($intent->id, 'applied', 'approved', 'sale:'.$sale['sale']['id'], ['sale_id' => $sale['sale']['id']]);
            });
        } catch (\Throwable $error) {
            DB::table('pos_payment_intents')->where('id', $intent->id)->whereNull('applied_at')->update(['reconciliation_reason' => $error instanceof \App\Services\Inventory\InventoryException ? $error->errorCode : 'SALE_FINALIZATION_FAILED', 'finalize_after' => now()->addMinute(), 'updated_at' => now()]);
            app(PosPaymentService::class)->event($intent->id, 'finalization_pending', 'approved', substr(hash('sha256', get_class($error).':'.$error->getMessage()), 0, 20));
            if ($operator) {
                throw $error;
            }
        } finally {
            app()->instance('request', $previous);
        }

        return app(PosPaymentService::class)->present(DB::table('pos_payment_intents')->find($intent->id));
    }
}
