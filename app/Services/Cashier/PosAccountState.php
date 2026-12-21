<?php

namespace App\Services\Cashier;

enum PosAccountState: string
{
    case Open = 'OPEN';
    case Ready = 'READY_FOR_CHECKOUT';
    case CheckingOut = 'CHECKOUT_IN_PROGRESS';
    case Completed = 'COMPLETED';
    case Cancelled = 'CANCELLED';
    case Merged = 'MERGED';

    public static function of(object $draft): self
    {
        return match ($draft->status) {
            'confirmed', 'consigned' => self::Completed,
            'payment_pending' => self::CheckingOut,
            'cancelled' => self::Cancelled,
            'merged' => self::Merged,
            default => ! empty($draft->ready_at) ? self::Ready : self::Open,
        };
    }

    public function terminal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled, self::Merged], true);
    }
}
