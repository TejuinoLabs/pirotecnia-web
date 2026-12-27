<?php

namespace App\Services\Payments;

use App\Services\Inventory\InventoryData as Data;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** All provider traffic stays server-side; creation flags never disable reconciliation. */
final class MercadoPagoClient implements \App\Services\Payments\Contracts\PaymentGateway
{
    public function configured(): bool
    {
        return (bool) (config('mercadopago.access_token') && config('mercadopago.webhook_secret') && config('mercadopago.seller_id'));
    }

    public function create(array $body, string $key, ?int $account = null): Response
    {
        return $this->request($account)->withHeaders(['X-Idempotency-Key' => $key])->post('https://api.mercadopago.com/v1/orders', $body);
    }

    public function order(string $id, ?int $account = null): array
    {
        Data::assert((bool) preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id), 'La referencia del proveedor no es válida.');
        try {
            $response = $this->request($account)->get('https://api.mercadopago.com/v1/orders/'.rawurlencode($id));
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new \App\Services\Inventory\InventoryException('No se pudo consultar la orden. Conservamos el estado anterior.', 'MP_PROVIDER_UNAVAILABLE', [], 503);
        }
        Data::assert($response->successful(), 'El proveedor no pudo confirmar la consulta de la orden.', 'MP_PROVIDER_UNAVAILABLE');
        $data = $response->json();
        Data::assert(is_array($data), 'La consulta del proveedor no devolvió un recurso válido.');

        return $data;
    }

    public function cancel(string $id, string $key, ?int $account = null): Response
    {
        Data::assert((bool) preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id), 'La referencia del proveedor no es válida.');

        return $this->request($account)->withHeaders(['X-Idempotency-Key' => $key])->withBody('{}', 'application/json')->post('https://api.mercadopago.com/v1/orders/'.rawurlencode($id).'/cancel');
    }

    public function refund(string $id, string $key, int $account): Response
    {
        Data::assert((bool) preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id), 'La referencia del proveedor no es válida.');

        return $this->request($account)->withHeaders(['X-Idempotency-Key' => $key])->withBody('{}', 'application/json')->post('https://api.mercadopago.com/v1/orders/'.rawurlencode($id).'/refund');
    }

    public function checkoutUrl(mixed $url): bool
    {
        return is_string($url) && strlen($url) <= 2048 && filter_var($url, FILTER_VALIDATE_URL)
            && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === 'www.mercadopago.com.mx'
            && ! parse_url($url, PHP_URL_USER) && ! parse_url($url, PHP_URL_PASS) && in_array(parse_url($url, PHP_URL_PORT), [null, 443], true)
            && str_starts_with(parse_url($url, PHP_URL_PATH) ?? '', '/checkout/');
    }

    public function httpForAccount(int $id): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withToken(app(PaymentProviderAccounts::class)->token($id))->acceptJson()->connectTimeout(5)->timeout(12);
    }

    private function request(?int $account = null): \Illuminate\Http\Client\PendingRequest
    {
        if ($account !== null) {
            return $this->httpForAccount($account);
        }
        Data::assert(config('mercadopago.access_token') && config('mercadopago.seller_id'), 'Mercado Pago no está configurado para consultar esta operación.');

        return Http::withToken(config('mercadopago.access_token'))->acceptJson()->connectTimeout(5)->timeout(12);
    }
}
