<?php

namespace App\Services\Payments;

use App\Services\Inventory\InventoryData as Data;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class MercadoPagoOAuth
{
    public function begin(Request $r): string
    {
        $redirect = config('mercadopago.oauth_redirect_uri');
        Data::assert(is_string($redirect) && filter_var($redirect, FILTER_VALIDATE_URL) && parse_url($redirect, PHP_URL_SCHEME) === 'https' && config('mercadopago.oauth_client_id') && config('mercadopago.oauth_client_secret'), 'Configura una URL HTTPS de retorno y el Client ID en el servidor.');
        $accounts = app(PaymentProviderAccounts::class);
        $accounts->importManual();
        $state = bin2hex(random_bytes(32));
        $verifier = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
        DB::table('payment_oauth_states')->insert(['state_hash' => hash('sha256', $state), 'session_hash' => hash('sha256', $r->session()->getId()), 'user_id' => $r->user()->id, ...array_diff_key($accounts->scope(), ['provider' => true]), 'verifier' => Crypt::encryptString($verifier), 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);

        return 'https://auth.mercadopago.com/authorization?'.http_build_query(['response_type' => 'code', 'client_id' => config('mercadopago.oauth_client_id'), 'platform_id' => 'mp', 'redirect_uri' => $redirect, 'state' => $state, 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256']);
    }

    public function callback(Request $r): object
    {
        $input = $r->validate(['state' => 'required|string|size:64', 'code' => 'nullable|string|max:2048', 'error' => 'nullable|string|max:100']);
        $accounts = app(PaymentProviderAccounts::class);
        $state = DB::transaction(function () use ($r, $input, $accounts) {
            $row = DB::table('payment_oauth_states')->where('state_hash', hash('sha256', $input['state']))->where('user_id', $r->user()->id)->where(array_diff_key($accounts->scope(), ['provider' => true]))->lockForUpdate()->first();
            abort_unless($row && ! $row->consumed_at && now()->lt($row->expires_at) && hash_equals($row->session_hash, hash('sha256', $r->session()->getId())), 403, 'La solicitud de vinculación no es válida o venció.');
            DB::table('payment_oauth_states')->where('id', $row->id)->update(['consumed_at' => now(), 'updated_at' => now()]);

            return $row;
        });
        Data::assert(empty($input['error']) && ! empty($input['code']), 'No se autorizó la vinculación. La cuenta anterior se conserva.', 'MP_OAUTH_DENIED');
        $data = $accounts->tokenResponse(['grant_type' => 'authorization_code', 'code' => $input['code'], 'code_verifier' => Crypt::decryptString($state->verifier), 'redirect_uri' => config('mercadopago.oauth_redirect_uri'), 'test_token' => $accounts->scope()['environment'] === 'test' ? 'true' : 'false']);

        return DB::transaction(function () use ($accounts, $data) {
            $identity = $accounts->scope() + ['external_user_id' => (string) $data['user_id']];
            DB::table('payment_provider_accounts')->insertOrIgnore($identity + ['auth_type' => 'oauth', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            $row = $accounts->query()->where('external_user_id', $identity['external_user_id'])->lockForUpdate()->firstOrFail();
            $accounts->query()->where('id', $row->id)->update($accounts->credentials($data) + ['archived_at' => null]);
            $activeId = $accounts->selectedId();
            $manualId = (string) config('mercadopago.seller_id');
            if (($activeId === (int) $row->id) || ($activeId === null && ($manualId === '' || $manualId === $identity['external_user_id']))) {
                $accounts->activate($row->id, $activeId);
            }

            // A different seller is saved but requires explicit activation in the administrative screen.
            return $accounts->account($row->id);
        });
    }
}
