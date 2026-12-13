<?php

namespace App\Services\Events;

use App\Services\Commercial\Fixed;

/** Customer-facing collection amounts only; costs and employee salaries are excluded. */
class EventCollectionSummary
{
    public function baseCents(object $event): int
    {
        $price = Fixed::parse((string) ($event->price ?? '0'));
        if ($price > 0) {
            return $price;
        }
        foreach ($event->packages ?? [] as $package) {
            $snapshot = $package->pivot->price ?? $package->price ?? '0';
            $unitPrice = (float) $snapshot > 0 ? $snapshot : ($package->price ?? '0');
            $quantity = max(1, (int) ($package->pivot->quantity ?? $package->quantity ?? 1));
            $price += Fixed::parse((string) $unitPrice) * $quantity;
        }

        return $price;
    }

    public function forEvent(object $event): array
    {
        $base = $this->baseCents($event);
        $discount = (string) ($event->discount ?? '0');
        $discountCents = (float) $discount <= 1
            ? intdiv($base * Fixed::parse($discount, 4) + 5000, 10000)
            : Fixed::parse($discount);
        $total = max(0, $base - $discountCents + Fixed::parse((string) ($event->travel_expenses ?? '0')));
        $advance = Fixed::parse((string) ($event->advance ?? '0'));

        return ['total' => Fixed::money($total), 'advance' => Fixed::money($advance), 'balance' => Fixed::money(max(0, $total - $advance))];
    }
}
