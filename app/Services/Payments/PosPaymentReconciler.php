<?php

namespace App\Services\Payments;

use Illuminate\Support\Facades\DB;

/** Scheduler outbox: durable pending work survives missing notifications or stopped workers. */
final class PosPaymentReconciler
{
    public function dispatch(): int
    {
        if (! app(PosPaymentService::class)->available()) {
            return 0;
        }
        $pending = app(PaymentProviderAccounts::class)->scopeIntents(DB::table('pos_payment_intents'))->where(function ($q) {
            $q->whereNull('applied_at')->whereNotIn('status', PosPaymentService::SAFE_TERMINAL)->orWhere(fn ($p) => $p->whereNotNull('applied_at')->where('created_at', '>=', now()->subDays(90))->where(fn ($s) => $s->whereNull('last_synced_at')->orWhere('last_synced_at', '<', now()->subHour())));
        })->where(fn ($q) => $q->whereNull('last_synced_at')->orWhere('last_synced_at', '<', now()->subMinute()))->orderBy('last_synced_at')->orderBy('id')->limit(100)->get();
        foreach ($pending as $intent) {
            \App\Jobs\ReconcilePosPayment::dispatch($intent->uuid)->afterCommit();
            if ($intent->status === 'approved' && ! $intent->applied_at && ! $intent->cash_applied_cents && ! $intent->transfer_applied_cents && (! $intent->finalize_after || now()->gte($intent->finalize_after))) {
                \App\Jobs\FinalizePosPayment::dispatch($intent->uuid)->afterCommit();
            }
        }
        foreach (DB::table('mercadopago_webhook_events')->whereNull('processed_at')->where('created_at', '<=', now()->subMinute())->orderBy('id')->limit(100)->get() as $event) {
            \App\Jobs\SynchronizeMercadoPagoOrder::dispatch($event->order_id, $event->id, $event->provider_account_id ?? null)->afterCommit();
        }

        return $pending->count();
    }
}
