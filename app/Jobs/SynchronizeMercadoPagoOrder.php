<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SynchronizeMercadoPagoOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public string $order) {}

    public function backoff(): array
    {
        return [15, 60, 300, 900];
    }

    public function handle(\App\Services\PublicCatalog\MercadoPagoCheckout $checkout): void
    {
        $checkout->synchronize($this->order);
    }
}
