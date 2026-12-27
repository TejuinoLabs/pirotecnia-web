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
        $accountId = null;
        if (\Illuminate\Support\Facades\Schema::hasColumn('pos_payment_intents', 'provider_account_id')) {
            $accountId = \Illuminate\Support\Facades\DB::table('pos_payment_intents')->where('provider_order_id', $id)->value('provider_account_id');
            // The event's user ID is only a routing hint after signature verification; the resource is read
            // with that account and its owner/reference/amount are independently verified before application.
            $userId = $request->input('user_id');
            if (! $accountId && is_scalar($userId) && ctype_digit((string) $userId)) {
                $accountId = app(\App\Services\Payments\PaymentProviderAccounts::class)->query()->where('external_user_id', (string) $userId)->value('id');
            }
        }
        $eventId=null;
        if (\Illuminate\Support\Facades\Schema::hasTable('mercadopago_webhook_events')) {
            $key=hash('sha256',$id.'|'.$request->header('x-request-id').'|'.$request->header('x-signature'));
            \Illuminate\Support\Facades\DB::table('mercadopago_webhook_events')->insertOrIgnore(['event_key'=>$key,'order_id'=>$id,'created_at'=>now()] + (\Illuminate\Support\Facades\Schema::hasColumn('mercadopago_webhook_events', 'provider_account_id') ? ['provider_account_id' => $accountId] : []));
            $event=\Illuminate\Support\Facades\DB::table('mercadopago_webhook_events')->where('event_key',$key)->first();
            if ($event->processed_at) return response()->json(['received'=>true]);
            $eventId=$event->id;
        }
        \App\Jobs\SynchronizeMercadoPagoOrder::dispatch($id,$eventId,$accountId)->afterCommit();

        return response()->json(['received' => true]);
    }
}
