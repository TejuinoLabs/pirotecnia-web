<?php

// Loaded only by the localhost-only acceptance router against its private SQLite fixture.
if (app()->environment() !== 'testing' || ! str_starts_with($fixture['database'], '/private/tmp/psr-access-phase2-')) {
    throw new RuntimeException('Isolated QR fixture required');
}
config(['mercadopago.enabled' => true, 'mercadopago.pos_enabled' => true, 'mercadopago.access_token' => 'synthetic-browser-token', 'mercadopago.seller_id' => '501', 'mercadopago.webhook_secret' => 'synthetic-browser-secret']);
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(function ($request) use ($fixture) {
    $file = dirname($fixture['database']).'/qr-provider.json';
    $orders = is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
    if ($request->method() === 'POST' && $request->url() === 'https://api.mercadopago.com/v1/orders') {
        $id = 'ORD-'.str_replace('-', '', $request->header('X-Idempotency-Key')[0]);
        if (! isset($orders[$id])) {
            $orders[$id] = ['body' => $request->data(), 'status' => 'created'];
            file_put_contents($file, json_encode($orders, JSON_THROW_ON_ERROR), LOCK_EX);
        }

        return Illuminate\Support\Facades\Http::response(['id' => $id, 'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id='.$id], 201);
    }
    $id = basename($request->url());
    if ($request->method() === 'GET' && isset($orders[$id])) {
        $order = $orders[$id];
        $body = $order['body'];
        $status = $order['status'];

        return Illuminate\Support\Facades\Http::response(['id' => $id, 'external_reference' => $body['external_reference'], 'user_id' => '501', 'currency' => 'MXN', 'status' => $status, 'status_detail' => $status === 'processed' ? 'accredited' : $status, 'total_amount' => $body['total_amount'], 'total_paid_amount' => $status === 'processed' ? $body['total_amount'] : '0.00', 'last_updated_date' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), 'transactions' => ['payments' => [['id' => 'PAY-'.$id]]]], 200);
    }
    if ($request->method() === 'POST' && str_ends_with($request->url(), '/cancel')) {
        $id = basename(dirname($request->url()));
        if (isset($orders[$id])) {
            $orders[$id]['status'] = 'canceled';
            file_put_contents($file, json_encode($orders, JSON_THROW_ON_ERROR), LOCK_EX);

            return Illuminate\Support\Facades\Http::response(['id' => $id], 200);
        }
    }

    return Illuminate\Support\Facades\Http::response([],404);
});
