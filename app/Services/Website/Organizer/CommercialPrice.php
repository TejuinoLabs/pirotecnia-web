<?php

namespace App\Services\Website\Organizer;

use App\Models\WebsiteCommercialProfile;
use App\Services\Commercial\Fixed;

/** Public commercial price only; never consults the operational package. */
final class CommercialPrice
{
    public static function project(WebsiteCommercialProfile $profile): array
    {
        $mode = $profile->price_mode ?? ($profile->show_price ? 'from' : 'quote');
        $amount = $profile->show_price && in_array($mode, ['fixed', 'from'], true) && $profile->price_cents > 0 ? $profile->price_cents : null;
        if ($amount === null && in_array($mode, ['fixed', 'from'], true)) {
            $mode = 'quote';
        }

        return ['mode' => $mode, 'amount_cents' => $amount, 'label' => $amount !== null
            ? ($mode === 'from' ? 'Desde ' : '').'$'.Fixed::money($amount).' MXN'
            : ($mode === 'hidden' ? 'Consulta los detalles con nuestro equipo' : 'Cotización personalizada')];
    }
}
