<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ReconcilePosPayment implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public string $uuid) {}

    public function backoff(): array
    {
        return [15, 60, 180, 600];
    }

    public function handle(\App\Services\Payments\PosPaymentSynchronizer $synchronizer): void
    {
        $intent = DB::table('pos_payment_intents')->where('uuid', $this->uuid)->first();
        if (! $intent) {
            return;
        }
        try {
            $synchronizer->refresh($intent);
        } catch (\Throwable) {
            DB::table('pos_payment_intents')->where('id', $intent->id)->update(['last_synced_at' => now(), 'reconciliation_reason' => 'provider_unavailable', 'updated_at' => now()]);
            throw new \RuntimeException('La consulta de Mercado Pago no se confirmó; el estado financiero previo se conserva.');
        }
    }
}
