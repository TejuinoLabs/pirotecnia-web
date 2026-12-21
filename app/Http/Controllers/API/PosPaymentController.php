<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Payments\PosPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PosPaymentController extends Controller
{
    public function report(Request $r): array
    {
        return ['data' => app(\App\Services\Payments\PosPaymentReport::class)->listing($r->user(), $r->all())];
    }

    public function events(Request $r, string $uuid): array
    {
        return ['data' => app(\App\Services\Payments\PosPaymentReport::class)->events($r->user(), $uuid)];
    }

    public function state(Request $r, PosPaymentService $payments): array
    {
        abort_unless(app(\App\Services\Cashier\PosAccess::class)->internal($r->user()), 403);
        $v = $r->validate(['accounts' => 'required|array|max:50', 'accounts.*' => 'required|uuid']);
        $drafts = DB::table('pos_drafts')->whereIn('uuid', $v['accounts'])->get()->all();
        $rows = $payments->forAccounts($r->user(), $drafts);

        return ['data' => ['enabled' => $payments->enabled(), 'polling_interval' => config('mercadopago.pos_polling_interval'), 'payments' => $rows]];
    }

    public function create(Request $r, string $uuid, PosPaymentService $payments): array
    {
        return ['data' => $payments->start($r->user(), $uuid, $r->all())];
    }

    public function show(Request $r, string $uuid, PosPaymentService $payments): array
    {
        return ['data' => $payments->present($payments->intent($r->user(), $uuid))];
    }

    public function refresh(Request $r, string $uuid, PosPaymentService $payments): array
    {
        $intent = $payments->intent($r->user(), $uuid, 'checkout');
        \App\Jobs\ReconcilePosPayment::dispatch($intent->uuid)->afterCommit();

        return ['data' => $payments->present(DB::table('pos_payment_intents')->find($intent->id))];
    }

    public function cancel(Request $r, string $uuid, PosPaymentService $payments): array
    {
        return ['data' => $payments->cancel($r->user(), $uuid)];
    }

    public function finalize(Request $r, string $uuid): array
    {
        $money = $r->validate(['cash_received_cents' => 'required|integer|min:0|max:999999999999', 'transfer_received_cents' => 'required|integer|min:0|max:999999999999', 'transfer_reference' => 'nullable|string|max:150']);

        return ['data' => app(\App\Services\Payments\PosPaymentFinalizer::class)->finish($uuid, $r->user(), $money)];
    }

    public function qr(Request $r, string $uuid, PosPaymentService $payments)
    {
        $intent = $payments->intent($r->user(), $uuid);
        $data = $payments->present($intent);
        abort_unless($data['checkout_url'], 409, 'El QR no está disponible; consulta su estado.');
        $geometry = app(\App\Services\Products\ProductLabelCode::class)->geometry($data['checkout_url'], 'qr', 2048);
        abort_unless($geometry, 409);
        $size = $geometry['width'];
        $path = implode('', array_map(fn ($p) => 'M'.$p['x'].' '.$p['y'].'h1v1h-1z', $geometry['modules']));

        return response('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$size.' '.$size.'" shape-rendering="crispEdges" role="img" aria-label="Código QR de pago"><rect width="100%" height="100%" fill="#fff"/><path fill="#111" d="'.$path.'"/></svg>', 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'none'; sandbox"]);
    }
}
