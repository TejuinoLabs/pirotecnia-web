<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Full refunds are separately authorized requests; only a verified provider read confirms reversal. */
final class PointRefunds
{
    public function request(User $actor, string $uuid, array $input): array
    {
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'reason' => 'required|string|min:5|max:500'])->validate();
        $intent = app(PosPaymentService::class)->intent($actor, $uuid);
        app(PaymentIntegrationAccess::class)->at($actor, 'payments.refunds.authorize', (int) $intent->location_id);
        Data::assert(($intent->payment_channel ?? '') === 'point' && $intent->provider_account_id && $intent->provider_order_id && $intent->paid_at && $intent->applied_at, 'El reembolso requiere un pago Point verificado y aplicado.');
        $refund = DB::transaction(function () use ($intent, $actor, $v) {
            $locked = DB::table('pos_payment_intents')->where('id', $intent->id)->lockForUpdate()->firstOrFail();
            $old = DB::table('payment_refunds')->where('intent_id', $intent->id)->first();
            if ($old) {
                return $old;
            }
            Data::assert($locked->status === 'approved', 'El pago cambió. Actualiza la conciliación antes de solicitar otro reembolso.');
            $id = DB::table('payment_refunds')->insertGetId(['intent_id' => $intent->id, 'request_id' => $v['request_id'], 'authorized_by' => $actor->id, 'amount_cents' => $intent->amount_cents, 'reason' => $v['reason'], 'status' => 'requested', 'created_at' => now(), 'updated_at' => now()]);
            app(\App\Services\Inventory\AuditService::class)->record($actor->id, 'point_refund_authorized', 'payment_refund', $id, ['intent_id' => $intent->id, 'amount_cents' => (int) $intent->amount_cents]);

            return DB::table('payment_refunds')->find($id);
        });
        if ($refund->status !== 'confirmed') {
            try {
                $response = app(PaymentGateways::class)->forAccount($intent->provider_account_id)->refund($intent->provider_order_id, $refund->request_id, $intent->provider_account_id);
                DB::table('payment_refunds')->where('id', $refund->id)->where('status', '!=', 'confirmed')->update(['status' => $response->successful() ? 'pending_verification' : 'unknown', 'updated_at' => now()]);
                app(PosPaymentSynchronizer::class)->refresh($intent);
            } catch (\Throwable) {
                DB::table('payment_refunds')->where('id', $refund->id)->where('status', '!=', 'confirmed')->update(['status' => 'unknown', 'updated_at' => now()]);
            }
        }

        return app(PosPaymentService::class)->present(DB::table('pos_payment_intents')->find($intent->id));
    }
}
