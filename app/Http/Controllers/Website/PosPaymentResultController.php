<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Services\Payments\PosPaymentService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class PosPaymentResultController extends Controller
{
    private function resolve(string $token): object
    {
        abort_if(strlen($token) > 2048, 404);
        try {
            $payload = json_decode(Crypt::decryptString(base64_decode(strtr($token, '-_', '+/'), true) ?: ''), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(404);
        }
        abort_unless(($payload['purpose'] ?? '') === 'pos-payment-result' && isset($payload['uuid'],$payload['expires']) && is_int($payload['expires']) && $payload['expires'] > now()->timestamp, 404);
        abort_unless(app(PosPaymentService::class)->available(), 404);

        return DB::table('pos_payment_intents')->where('uuid', $payload['uuid'])->firstOrFail();
    }

    public function show(string $token, PosPaymentService $payments)
    {
        $intent = $this->resolve($token);

        return response()->view('public.pos-payment-result', ['payment' => $payments->present($intent, true), 'token' => $token])->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow, noarchive']);
    }

    public function state(string $token, PosPaymentService $payments)
    {
        $intent = $this->resolve($token);
        $data = $payments->present($intent, true);
        if ($intent->applied_at && $intent->sale_id) {
            $reference = Crypt::encryptString(json_encode(['type' => 'sale', 'id' => (string) $intent->sale_id], JSON_THROW_ON_ERROR));
            $expires = \Carbon\Carbon::parse($intent->created_at)->addDays(30);
            if ($expires->isFuture()) {
                $data['receipt_url'] = \Illuminate\Support\Facades\URL::temporarySignedRoute('pos.public-receipt', $expires, ['reference' => $reference]);
            }
        }

        return response()->json(['data' => $data])->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
