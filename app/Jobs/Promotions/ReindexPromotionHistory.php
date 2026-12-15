<?php

namespace App\Jobs\Promotions;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReindexPromotionHistory implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function handle(): void
    {
        app(\App\Services\Promotions\PromotionRedemptionService::class)->rebuild();
    }
}
