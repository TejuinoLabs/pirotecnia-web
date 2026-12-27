<?php

namespace App\Services\Payments\Contracts;

use Illuminate\Http\Client\Response;

/** Provider boundary for the existing intent lifecycle; no SDK reaches the POS. */
interface PaymentGateway
{
    public function create(array $body, string $key, ?int $account = null): Response;

    public function order(string $id, ?int $account = null): array;

    public function cancel(string $id, string $key, ?int $account = null): Response;

    public function refund(string $id, string $key, int $account): Response;

    public function checkoutUrl(mixed $url): bool;
}
