<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Services\PublicCatalog\MercadoPagoCheckout;
use App\Services\PublicCatalog\RequestCollaboration;
use Illuminate\Http\Request;

final class PublicPaymentController extends Controller
{
    public function start(string $token, MercadoPagoCheckout $checkout)
    {
        $record = app(RequestCollaboration::class)->requestFromToken($token);
        app(\App\Services\PublicCatalog\CustomerCatalogAccess::class)->assertViewer($record);
        $customer = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($record->customer), true);
        abort_unless(($customer['payment_method'] ?? null) === 'mercadopago', 404);
        $result = $checkout->start($record);

        return $result['checkout_url'] ? redirect()->away($result['checkout_url']) : redirect()->to(app(\App\Services\PublicCatalog\PublicCatalogService::class)->trackingUrl($record));
    }

    public function webhook(Request $request, MercadoPagoCheckout $checkout)
    {
        $id = $checkout->verifyWebhook($request);
        abort_unless(in_array($request->query('type') ?? $request->input('type'), ['order', 'orders', 'orders_v2'], true), 400);
        \App\Jobs\SynchronizeMercadoPagoOrder::dispatch($id)->afterCommit();

        return response()->json(['received' => true]);
    }
}
