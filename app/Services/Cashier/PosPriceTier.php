<?php

namespace App\Services\Cashier;

/** Recover UI selection keys from older carts without accepting arbitrary rates. */
final class PosPriceTier
{
    public static function normalize(array $line): array
    {
        $tier = $line['price_tier'] ?? null;
        $presentation = $line['presentation_id'] ?? null;
        if (is_string($tier)
            && preg_match('/^presentation:([1-9]\d*):(unit|package|wholesale_package|distributor)$/D', $tier, $match)
            && (is_int($presentation) || is_string($presentation))
            && (string) $presentation === $match[1]) {
            $line['price_tier'] = $match[2];
        }

        return $line;
    }

    public static function normalizeItems(array $input): array
    {
        if (isset($input['items']) && is_array($input['items'])) {
            foreach ($input['items'] as &$line) {
                if (is_array($line)) {
                    $line = self::normalize($line);
                }
            }
        }

        return $input;
    }
}
