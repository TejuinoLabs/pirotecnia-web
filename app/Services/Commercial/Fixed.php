<?php

namespace App\Services\Commercial;

use App\Services\Inventory\InventoryData as Data;

/** Decimal strings at every monetary boundary; never round a binary float. */
class Fixed
{
    public static function parse(mixed $value, int $scale = 2, bool $signed = false): int
    {
        Data::assert(is_string($value) || is_int($value), 'Usa un importe o cantidad decimal como texto, sin separadores de miles.');
        $text = (string) $value;
        $pattern = $signed ? '-?' : '';
        Data::assert((bool) preg_match('/^'.$pattern.'\d{1,9}(?:\.\d{1,'.$scale.'})?$/D', $text), 'Valor decimal inválido.');
        $negative = str_starts_with($text, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($text, '-')), 2, '');
        $result = ((int) $whole) * (10 ** $scale) + (int) str_pad($fraction, $scale, '0');

        return $negative ? -$result : $result;
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function quantity(int $milli): string
    {
        return intdiv($milli, 1000).'.'.str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);
    }

    public static function line(int $quantity, int $price): int
    {
        if ($quantity === 0 && $price >= 0) {
            return 0;
        }
        Data::assert($quantity > 0 && $price >= 0 && $price <= intdiv(PHP_INT_MAX - 500, $quantity), 'Cantidad o precio fuera de rango.');
        $amount = intdiv($quantity * $price + 500, 1000);
        Data::assert($amount <= 1000000000000, 'El importe de la línea excede el límite.');

        return $amount;
    }
}
