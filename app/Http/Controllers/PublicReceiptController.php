<?php

namespace App\Http\Controllers;

use App\Services\Cashier\PublicReceiptService;
use Illuminate\Http\Request;

final class PublicReceiptController extends Controller
{
    public function show(Request $request, string $reference)
    {
        abort_unless($request->hasValidSignature(), 403, 'El enlace no es válido o ha vencido.');

        return response()->view('public.receipt', app(PublicReceiptService::class)->read($reference))->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'X-Content-Type-Options' => 'nosniff']);
    }
}
