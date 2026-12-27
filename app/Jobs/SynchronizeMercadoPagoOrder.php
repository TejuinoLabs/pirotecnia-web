<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SynchronizeMercadoPagoOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public string $order, public ?int $eventId=null, public ?int $providerAccountId = null) {}

    public function backoff(): array
    {
        return [15, 60, 300, 900];
    }

    public function handle(\App\Services\PublicCatalog\MercadoPagoCheckout $checkout): void
    {
        $checkout->synchronize($this->order, $this->providerAccountId ?? null);
        if ($this->eventId) \Illuminate\Support\Facades\DB::table('mercadopago_webhook_events')->where('id',$this->eventId)->update(['processed_at'=>now()]);
    }
}
