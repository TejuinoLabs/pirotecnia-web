<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class FinalizePosPayment implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 45;

    public function __construct(public string $uuid) {}

    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(\App\Services\Payments\PosPaymentFinalizer $finalizer): void
    {
        $finalizer->finish($this->uuid);
    }
}
