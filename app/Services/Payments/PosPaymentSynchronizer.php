<?php

namespace App\Services\Payments;

use App\Jobs\FinalizePosPayment;
use App\Services\Inventory\InventoryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PosPaymentSynchronizer
{
    public function refresh(object $intent): void
    {
        $intent = app(PosPaymentService::class)->createAtProvider($intent);
        if (! $intent->provider_order_id) {
            return;
        }
        $gateway = app(PaymentGateways::class)->forAccount($intent->provider_account_id ?? null);
        $this->accept($intent->provider_order_id, $gateway->order($intent->provider_order_id, $intent->provider_account_id ?? null));
        $current = DB::table('pos_payment_intents')->find($intent->id);
        // A queued recovery must also finish a cancellation requested before creation was recovered.
        if ($current->cancel_requested_at && ! $current->applied_at && ! $current->paid_at
            && in_array($current->status, ['created', 'action_required', 'processing'], true)) {
            $gateway->cancel($current->provider_order_id, $current->cancel_key, $current->provider_account_id ?? null);
            $this->accept($current->provider_order_id, $gateway->order($current->provider_order_id, $current->provider_account_id ?? null));
        }
    }

    public function accept(string $order, array $data): void
    {
        if (! Schema::hasTable('pos_payment_intents')) {
            return;
        }
        $finalize = DB::transaction(function () use ($order, $data) {
            $intent = app(PaymentProviderAccounts::class)->scopeIntents(DB::table('pos_payment_intents'))->where('external_reference', $data['external_reference'] ?? '')->lockForUpdate()->first();
            if (! $intent) {
                return null;
            }
            try {
                $seller = ($intent->provider_account_id ?? null) ? app(PaymentProviderAccounts::class)->account($intent->provider_account_id)->external_user_id : null;
                $verified = ($intent->payment_channel ?? 'online') === 'point'
                    ? app(MercadoPagoOrderState::class)->verifyPoint($data, $intent, $order)
                    : app(MercadoPagoOrderState::class)->verify($data, $order, $intent->external_reference, (int) $intent->amount_cents, $intent->provider_order_id, $seller);
            } catch (\Throwable $error) {
                $reason = $error instanceof InventoryException ? $error->errorCode : 'MP_RESPONSE_INVALID';
                DB::table('pos_payment_intents')->where('id', $intent->id)->update(['reconciliation_reason' => $reason, 'last_synced_at' => now(), 'updated_at' => now()]);
                app(PosPaymentService::class)->event($intent->id, 'verification_rejected', $intent->status, $reason);

                return null;
            }
            $time = $verified['provider_updated_at'];
            if ($intent->provider_updated_at && $time->lessThan(\Carbon\Carbon::parse($intent->provider_updated_at, 'UTC'))) {
                return null;
            }
            $state = $verified['status'];
            // Financial reversals are legitimate; an old created/failed read cannot erase accredited funds.
            if (in_array($intent->status, ['approved', 'refunded', 'partially_refunded', 'charged_back']) && in_array($state, ['created', 'processing', 'action_required', 'failed', 'cancelled', 'expired', 'unknown'])) {
                app(PosPaymentService::class)->event($intent->id, 'stale_financial_read', $intent->status, $time->format('YmdHis.u').':'.$state);
                DB::table('pos_payment_intents')->where('id', $intent->id)->update(['last_synced_at' => now()]);

                return null;
            }
            if (in_array($intent->status, ['refunded', 'charged_back']) && $state === 'approved') {
                return null;
            }
            $closedBefore = $intent->active_draft_id === null;
            $values = ['provider_order_id' => $order, 'provider_payment_id' => $verified['provider_payment_id'], 'status' => $state, 'provider_status' => $verified['provider_status'], 'provider_status_detail' => $verified['provider_status_detail'], 'provider_updated_at' => $time->format('Y-m-d H:i:s.u'), 'last_synced_at' => now(), 'verified_at' => now(), 'updated_at' => now()];
            if ($state === 'approved') {
                $values['paid_at'] = $intent->paid_at ?? now();
                if ($closedBefore) {
                    $values['reconciliation_reason'] = 'late_payment_after_closed_intent';
                } elseif (in_array($intent->reconciliation_reason, ['creation_response_unknown', 'cancellation_unconfirmed', 'provider_unavailable', 'MP_IDENTITY_MISMATCH', 'MP_AMOUNT_MISMATCH', 'MP_TIMESTAMP_MISSING', 'MP_RESPONSE_INVALID'], true)) {
                    $values['reconciliation_reason'] = null;
                }
            }
            if (($intent->payment_channel ?? 'online') === 'point' && in_array($state, [...PosPaymentService::SAFE_TERMINAL, 'approved', 'failed'], true)) {
                $values['active_terminal_id'] = null;
            }
            if ($state === 'failed' && ($intent->payment_channel ?? 'online') === 'point' && ! $intent->applied_at) {
                $values['active_draft_id'] = null;
            }
            if (in_array($state, PosPaymentService::SAFE_TERMINAL) && ! $intent->applied_at) {
                $values['active_draft_id'] = null;
            }
            if (in_array($state, ['partially_refunded', 'charged_back', 'reconciliation_required'])) {
                $values['reconciliation_reason'] = $state;
            }
            DB::table('pos_payment_intents')->where('id', $intent->id)->update($values);
            if ($state === 'refunded' && ($intent->payment_channel ?? '') === 'point') {
                DB::table('payment_refunds')->where('intent_id', $intent->id)->update(['status' => 'confirmed', 'updated_at' => now()]);
            }
            app(PosPaymentService::class)->event($intent->id, 'provider_verified', $state, $time->format('YmdHis.u').':'.$state, ['order_id' => $order]);

            return $state === 'approved' && ! $intent->applied_at && ! $closedBefore && ! (int) $intent->cash_applied_cents && ! (int) $intent->transfer_applied_cents ? $intent->uuid : null;
        }, 3);
        if ($finalize) {
            FinalizePosPayment::dispatch($finalize)->afterCommit();
        }
    }
}
