<?php

namespace App\Services\Payments;

use App\Services\Inventory\InventoryData as Data;
use App\Services\Payments\Contracts\PaymentGateway;

final class PaymentGateways
{
    public function forAccount(?int $id): PaymentGateway
    {
        $provider = $id ? app(PaymentProviderAccounts::class)->account($id)->provider : 'mercadopago';
        $implementation = config('payment_gateways.'.$provider, $provider === 'mercadopago' ? MercadoPagoClient::class : null);
        Data::assert(is_string($implementation) && is_a($implementation, PaymentGateway::class, true), 'El proveedor de esta operación no está disponible. No se cambió a otra cuenta.');

        return app($implementation);
    }
}
