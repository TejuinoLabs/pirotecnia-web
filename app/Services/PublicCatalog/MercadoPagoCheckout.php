<?php

namespace App\Services\PublicCatalog;

use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use App\Services\Payments\MercadoPagoClient;
use App\Services\Payments\MercadoPagoOrderState;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Provider money is confirmed only by a server-to-server read, never by the browser return. */
final class MercadoPagoCheckout
{
    public function enabled(): bool
    {
        return config('mercadopago.enabled') && app(MercadoPagoClient::class)->configured() && Schema::hasTable('public_request_payments');
    }

    public function payment(int $request): ?object
    {
        return Schema::hasTable('public_request_payments') ? DB::table('public_request_payments')->where('request_id', $request)->first() : null;
    }

    public function forDraft(int $draft): ?object
    {
        if ($intent = app(\App\Services\Payments\PosPaymentService::class)->forDraft($draft)) return $intent;
        $id = DB::table('public_catalog_requests')->where('draft_id', $draft)->value('id');

        return $id ? $this->payment($id) : null;
    }

    public function label(string $status): string
    {
        return ['approved' => 'Pago confirmado', 'ready' => 'Pendiente de pago', 'created' => 'Pendiente de pago', 'processing' => 'Pago en proceso', 'action_required' => 'Completa el pago en Mercado Pago', 'failed' => 'Pago no aprobado', 'cancelled' => 'Pago cancelado', 'refunded' => 'Pago reembolsado', 'processed' => 'Pago pendiente de conciliación', 'quote_pending' => 'Precios o envío pendientes de confirmar'][$status] ?? 'Esperando confirmación';
    }

    public function summary(object $request, bool $public = false): ?array
    {
        if ($public && ($request->catalog_client_id ?? null)) {
            $grant = app(CustomerCatalogAccess::class)->forUser(request()->user());
            if (! $grant || (int) $grant->client_id !== (int) $request->catalog_client_id || (int) $grant->client_type_id !== (int) $request->catalog_client_type_id) {
                return null;
            }
        }
        $payment = $this->payment($request->id);
        if ($payment) {
            return ['label' => $this->label($payment->status), 'status' => $payment->status, 'amount_cents' => (int) $payment->amount_cents, 'provider' => $payment->provider ?? 'mercadopago'];
        }
        $customer = json_decode(Crypt::decryptString($request->customer), true);
        if (($customer['payment_method'] ?? null) !== 'mercadopago') {
            return null;
        }
        try {
            return ['label' => $this->label('ready'), 'status' => 'ready', 'amount_cents' => $this->snapshot($request)['amount_cents']];
        } catch (\App\Services\Inventory\InventoryException) {
            return ['label' => $this->label('quote_pending'), 'status' => 'quote_pending', 'amount_cents' => null];
        }
    }

    public function assertMutable(int $id): void
    {
        $payment = $this->payment($id);
        Data::assert(! $payment || in_array($payment->status, ['cancelled', 'refunded'], true), 'El pedido tiene un pago registrado. Cancela o concilia ese pago antes de cambiar importes.');
    }

    public function assertDraftUnchanged(object $draft, array $input): void
    {
        $payment = $this->forDraft($draft->id);
        if (! $payment || in_array($payment->status, ['cancelled', 'refunded'], true)) {
            return;
        }
        if (($payment->source_type ?? null) === 'pos') {
            foreach (['client_name','client_phone','client_address','client_permit'] as $field) {
                Data::assert((string)($input[$field]??'') === (string)($draft->{$field}??''), 'Esta cuenta tiene un pago QR activo. Conserva los datos originales del cliente.');
            }
            Data::assert((int) ($input['customer_id'] ?? 0) === (int) $draft->customer_id && (int) ($input['location_id'] ?? 0) === (int) $draft->location_id && ($input['promotion_code'] ?? null) === ($draft->promotion_code ?? null), 'Esta cuenta tiene un pago QR activo. Conserva cliente, sucursal y promoción.');
        }
        $normalize = fn ($lines) => collect($lines)->map(fn ($l) => [(int) $l['product_id'], (int) ($l['presentation_id'] ?? 0), $l['price_tier'] ?? 'unit', Fixed::parse((string) $l['quantity'], 3), $l['unit_price'] === null ? null : Fixed::parse((string) $l['unit_price'])])->sortBy(fn ($l) => json_encode($l))->values()->all();
        $before = DB::table('pos_draft_items')->where('draft_id', $draft->id)->get()->map(fn ($l) => (array) $l)->all();
        Data::assert($normalize($before) === $normalize($input['items'] ?? []) && Fixed::parse($input['shipping_cost'] ?? Fixed::money($draft->shipping_cents ?? 0)) === (int) ($draft->shipping_cents ?? 0) && ($input['sale_mode'] ?? 'cash') === 'cash' && (int) ($input['client_type_id'] ?? 0) === (int) $draft->client_type_id && Data::json($draft->discounts) === ($input['discounts'] ?? []), 'El pedido tiene un pago registrado: conserva los productos, tarifas, envío y descuentos originales.');
    }

    public function snapshot(object $request): array
    {
        $items = Data::json($request->items);
        $total = 0;
        $ids = array_column($items, 'presentation_id');
        Data::assert(count($ids) > 0 && app(PublicCatalogService::class)->requestablePresentations()->whereIn('p.id', $ids)->count() === count($ids), 'Los productos requieren revisión antes de aceptar pagos en línea.');
        foreach ($items as $line) {
            Data::assert($line['unit_price'] !== null, 'Completa los precios antes de pagar con Mercado Pago.');
            $total += Fixed::line(Fixed::parse((string) $line['quantity'], 3), Fixed::parse((string) $line['unit_price']));
        }
        $promotion = Data::json($request->promotion_estimate ?? null);
        $shipping = (int) (Data::json($request->delivery_quote)['fee_cents'] ?? 0);
        Data::assert(! $request->delivery_quote || isset(Data::json($request->delivery_quote)['fee_cents']), 'Confirma el costo de envío antes de pagar.');
        $total = $total - (int) ($promotion['discount_cents'] ?? 0) + $shipping;
        Data::assert($total > 0, 'El pedido no tiene un importe pagable.');

        return ['items' => $items, 'shipping_cents' => $shipping, 'discount_cents' => (int) ($promotion['discount_cents'] ?? 0), 'amount_cents' => $total];
    }

    public function start(object $request): array
    {
        Data::assert($this->enabled(), 'Mercado Pago todavía no está configurado.');
        $payment = DB::transaction(function () use ($request) {
            $r = DB::table('public_catalog_requests')->where('id', $request->id)->lockForUpdate()->firstOrFail();
            Data::assert(! in_array($r->status, ['cancelled', 'rejected', 'completed'], true), 'El pedido no admite otro pago.');
            $snapshot = $this->snapshot($r);
            $hash = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
            $old = $this->payment($r->id);
            if ($old) {
                Data::assert(($old->provider ?? 'mercadopago') === 'mercadopago', 'El pedido ya tiene una transferencia registrada.');
                Data::assert(hash_equals($old->snapshot_hash, $hash), 'El pedido cambió; revisa el pago anterior antes de continuar.');

                return $old;
            }
            $uuid = (string) Str::uuid();
            $customer = json_decode(Crypt::decryptString($r->customer), true, flags: JSON_THROW_ON_ERROR);
            $return = app(PublicCatalogService::class)->trackingUrl($r);
            $body = ['type' => 'online', 'processing_mode' => 'manual', 'capture_mode' => 'automatic_async', 'total_amount' => Fixed::money($snapshot['amount_cents']), 'external_reference' => $uuid, 'description' => $r->reference, 'items' => [['title' => 'Pedido '.$r->reference.' (productos y envío)', 'quantity' => 1, 'unit_price' => Fixed::money($snapshot['amount_cents'])]], 'config' => ['online' => ['success_url' => $return, 'failure_url' => $return, 'pending_url' => $return, 'auto_return' => 'all']]];
            if (filter_var($customer['email'] ?? null, FILTER_VALIDATE_EMAIL)) {
                $body['payer'] = ['email' => $customer['email']];
            }
            $id = DB::table('public_request_payments')->insertGetId(['request_id' => $r->id, 'uuid' => $uuid, 'amount_cents' => $snapshot['amount_cents'], 'currency' => 'MXN', 'snapshot_hash' => $hash, 'provider_request' => Crypt::encryptString(json_encode($body, JSON_THROW_ON_ERROR)), 'status' => 'created', 'created_at' => now(), 'updated_at' => now()]);

            return DB::table('public_request_payments')->find($id);
        });
        if ($payment->status === 'approved') {
            return ['status' => 'approved', 'checkout_url' => null];
        }
        Data::assert(! in_array($payment->status, ['cancelled', 'refunded'], true), 'Ese pago se cerró; contacta al equipo para revisar el pedido.');
        if ($payment->checkout_url) {
            return ['status' => $payment->status, 'checkout_url' => $payment->checkout_url];
        }
        // The exact encrypted body and idempotency key survive a timeout and are reused unchanged.
        try {
            $response = app(MercadoPagoClient::class)->create(json_decode(Crypt::decryptString($payment->provider_request), true, flags: JSON_THROW_ON_ERROR), $payment->uuid);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new \App\Services\Inventory\InventoryException('No pudimos confirmar la comunicación con Mercado Pago. Reintenta el mismo pedido.', 'PAYMENT_PROVIDER_UNAVAILABLE', [], 503);
        }
        Data::assert($response->successful(), 'Mercado Pago no pudo iniciar el pago. Conservamos tu pedido.');
        $data = $response->json();
        $url = $data['checkout_url'] ?? '';
        Data::assert(preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $data['id'] ?? '') && filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === 'www.mercadopago.com.mx', 'La respuesta de Mercado Pago no contiene un checkout válido.');
        DB::table('public_request_payments')->where('id', $payment->id)->update(['provider_id' => $data['id'], 'checkout_url' => $url, 'updated_at' => now()]);

        return ['status' => $payment->status, 'checkout_url' => $url];
    }

    public function synchronize(string $order, ?int $accountId = null): void
    {
        // Resolve a recorded order to its original account; never try alternative sellers after failure.
        $intent = \Illuminate\Support\Facades\Schema::hasColumn('pos_payment_intents', 'provider_account_id') ? DB::table('pos_payment_intents')->where('provider_order_id', $order)->first() : null;
        $data = app(MercadoPagoClient::class)->order($order, $intent->provider_account_id ?? $accountId);
        if (str_starts_with((string) ($data['external_reference'] ?? ''), 'POS-')) {
            app(\App\Services\Payments\PosPaymentSynchronizer::class)->accept($order, $data);
            return;
        }
        DB::transaction(function () use ($order, $data) {
            $payment = DB::table('public_request_payments')->where('uuid', $data['external_reference'] ?? '')->lockForUpdate()->first();
            if (! $payment) {
                return;
            }
            Data::assert(($payment->provider ?? 'mercadopago') === 'mercadopago', 'El pago no pertenece a Mercado Pago.');
            $verified = app(MercadoPagoOrderState::class)->verify($data, $order, $payment->uuid, (int) $payment->amount_cents, $payment->provider_id);
            $state = $verified['status'];
            $modified = $verified['provider_updated_at'];
            if ($payment->provider_updated_at && $modified->lessThan(\Carbon\Carbon::parse($payment->provider_updated_at, 'UTC'))) {
                return;
            }
            // A stale notification never supplies a status: this value came from a fresh provider read.
            DB::table('public_request_payments')->where('id', $payment->id)->update(['provider_id' => $order, 'status' => $state, 'provider_updated_at' => $modified->format('Y-m-d H:i:s.u'), 'verified_at' => now(), 'updated_at' => now()]);
        });
    }

    public function verifyWebhook(\Illuminate\Http\Request $request): string
    {
        abort_unless(config('mercadopago.webhook_secret') || config('mercadopago.oauth_webhook_secret'), 503);
        $parts = [];
        foreach (explode(',', $request->header('x-signature', '')) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) === 2) {
                $parts[trim($pair[0])] = trim($pair[1]);
            }
        }
        $id = $request->query('data_id') ?? $request->query('data.id');
        $rid = $request->header('x-request-id');
        $ts = $parts['ts'] ?? '';
        abort_unless(is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id) && is_string($rid) && strlen($rid) <= 200 && ctype_digit($ts) && isset($parts['v1']), 401);
        $seconds = strlen($ts) > 10 ? (int) floor((int) $ts / 1000) : (int) $ts;
        abort_unless(abs(time() - $seconds) <= 300, 401);
        $manifest = 'id:'.$id.';request-id:'.$rid.';ts:'.$ts.';';
        $valid = false;
        foreach (array_filter([config('mercadopago.webhook_secret'), config('mercadopago.oauth_webhook_secret')]) as $secret) {
            $valid = hash_equals(hash_hmac('sha256', $manifest, $secret), $parts['v1']) || $valid;
        }
        abort_unless($valid, 401);

        return $id;
    }
}
