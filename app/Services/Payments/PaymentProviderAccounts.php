<?php

namespace App\Services\Payments;

use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Credentials are resolved by immutable account identity, never by a fallback seller. */
final class PaymentProviderAccounts
{
    public function scope(): array
    {
        $environment = config('mercadopago.environment');
        Data::assert(in_array($environment, ['test', 'production'], true), 'Configura el ambiente de Mercado Pago.');

        return ['organization_key' => config('mercadopago.organization_key'), 'environment' => $environment, 'provider' => 'mercadopago'];
    }

    public function query(): \Illuminate\Database\Query\Builder
    {
        return DB::table('payment_provider_accounts')->where($this->scope());
    }

    public function scopeIntents(\Illuminate\Database\Query\Builder $query, string $prefix = ''): \Illuminate\Database\Query\Builder
    {
        if (! Schema::hasColumn('pos_payment_intents', 'provider_account_id')) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNull($prefix.'provider_account_id')->orWhereIn($prefix.'provider_account_id', $this->query()->select('id')));
    }

    public function account(int $id): object
    {
        return $this->query()->where('id', $id)->firstOrFail();
    }

    public function selectedId(): ?int
    {
        if (! Schema::hasTable('payment_provider_settings')) {
            return null;
        }
        $id = DB::table('payment_provider_settings')->where($this->scope())->value('active_account_id');

        return $id ? (int) $id : null;
    }

    public function active(): ?object
    {
        if (! Schema::hasTable('payment_provider_settings')) {
            return null;
        }
        $id = $this->selectedId();
        $account = $id ? $this->query()->where('id', $id)->whereNull('archived_at')->lockForUpdate()->first() : null;

        return $account?->status === 'connected' ? $account : null;
    }

    public function importManual(): ?object
    {
        if (! config('mercadopago.access_token') || ! config('mercadopago.seller_id')) {
            return null;
        }
        $identity = $this->scope() + ['external_user_id' => (string) config('mercadopago.seller_id')];
        DB::table('payment_provider_accounts')->insertOrIgnore($identity + ['auth_type' => 'manual', 'status' => 'legacy', 'legacy_access_token' => Crypt::encryptString(config('mercadopago.access_token')), 'created_at' => now(), 'updated_at' => now()]);

        return $this->query()->where('external_user_id', $identity['external_user_id'])->first();
    }

    public function activate(int $id, ?int $expected): void
    {
        DB::transaction(function () use ($id, $expected) {
            $account = $this->query()->where('id', $id)->lockForUpdate()->firstOrFail();
            Data::assert(! $account->archived_at && $account->status === 'connected', 'Reconecta esta cuenta antes de activarla.');
            DB::table('payment_provider_settings')->insertOrIgnore($this->scope() + ['created_at' => now(), 'updated_at' => now()]);
            $setting = DB::table('payment_provider_settings')->where($this->scope())->lockForUpdate()->first();
            Data::assert(($setting->active_account_id ? (int) $setting->active_account_id : null) === $expected, 'La cuenta activa cambió. Actualiza la página antes de confirmar.');
            DB::table('payment_provider_settings')->where('id', $setting->id)->update(['active_account_id' => $id, 'updated_at' => now()]);
        });
    }

    public function disconnect(int $id): void
    {
        $account = $this->account($id);
        Data::assert($account->auth_type === 'oauth', 'La configuración manual anterior se conserva en el servidor; migra mediante OAuth para administrar esta conexión.');
        DB::transaction(function () use ($id) {
            DB::table('payment_provider_settings')->where($this->scope())->where('active_account_id', $id)->update(['active_account_id' => null, 'updated_at' => now()]);
            $this->query()->where('id', $id)->update(['status' => 'disconnected', 'updated_at' => now()]);
            // Keep encrypted credentials and history for outstanding reconciliation. No remote revocation is implied.
        });
    }

    public function tokenResponse(array $grant): array
    {
        Data::assert(config('mercadopago.oauth_client_id') && config('mercadopago.oauth_client_secret'), 'Faltan las credenciales de la aplicación OAuth.');
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(12)->post('https://api.mercadopago.com/oauth/token', $grant + ['client_id' => config('mercadopago.oauth_client_id'), 'client_secret' => config('mercadopago.oauth_client_secret')]);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new \App\Services\Inventory\InventoryException('No se confirmó la renovación o autorización. Reconecta la cuenta; no se cambió a otra cuenta.', 'MP_AUTH_UNKNOWN', [], 503);
        }
        Data::assert($response->successful(), 'Mercado Pago no confirmó la autorización. Reconecta la cuenta.', 'MP_AUTH_REJECTED');
        $data = $response->json();
        Data::assert(is_array($data) && is_string($data['access_token'] ?? null) && $data['access_token'] !== '' && is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '' && ctype_digit((string) ($data['user_id'] ?? '')) && (int) ($data['expires_in'] ?? 0) > 0 && is_bool($data['live_mode'] ?? null), 'Respuesta OAuth incompleta.', 'MP_AUTH_INVALID');
        Data::assert($data['live_mode'] === ($this->scope()['environment'] === 'production'), 'La autorización corresponde a otro ambiente.', 'MP_AUTH_ENVIRONMENT');

        return $data;
    }

    public function credentials(array $data): array
    {
        return ['access_token' => Crypt::encryptString($data['access_token']), 'refresh_token' => Crypt::encryptString($data['refresh_token']), 'expires_at' => now()->addSeconds((int) $data['expires_in']), 'auth_type' => 'oauth', 'status' => 'connected', 'refresh_owner' => null, 'refresh_started_at' => null, 'last_error' => null, 'updated_at' => now()];
    }

    public function token(int $id): string
    {
        $account = $this->account($id);
        if ($account->auth_type === 'manual') {
            Data::assert((bool) $account->legacy_access_token, 'Las credenciales manuales no están disponibles.');

            return Crypt::decryptString($account->legacy_access_token);
        }
        Data::assert($account->access_token && ! in_array($account->status, ['reconnect_required', 'refresh_unknown'], true), 'Reconecta la cuenta de Mercado Pago.', 'MP_RECONNECT_REQUIRED');
        if ($account->expires_at && now()->addMinutes(5)->lt($account->expires_at)) {
            return Crypt::decryptString($account->access_token);
        }
        $owner = (string) Str::uuid();
        $reserved = DB::transaction(function () use ($id, $owner) {
            $row = $this->query()->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($row->expires_at && now()->addMinutes(5)->lt($row->expires_at)) {
                return $row;
            }
            Data::assert(! $row->refresh_owner, 'Hay una renovación pendiente. Consulta nuevamente; si persiste, reconecta.', 'MP_REFRESH_PENDING');
            $this->query()->where('id', $id)->update(['refresh_owner' => $owner, 'refresh_started_at' => now(), 'updated_at' => now()]);

            return $row;
        });
        if ($reserved->expires_at && now()->addMinutes(5)->lt($reserved->expires_at)) {
            return Crypt::decryptString($reserved->access_token);
        }
        try {
            $data = $this->tokenResponse(['grant_type' => 'refresh_token', 'refresh_token' => Crypt::decryptString($reserved->refresh_token)]);
            Data::assert((string) $data['user_id'] === (string) $reserved->external_user_id, 'La renovación cambió de titular.', 'MP_AUTH_IDENTITY');
            $values = $this->credentials($data);
            // Local disconnection still permits recovery of already-created payments, not new charges.
            $changed = DB::transaction(function () use ($id, $owner, $values) {
                $current = $this->query()->where('id', $id)->where('refresh_owner', $owner)->lockForUpdate()->first();
                if (! $current) {
                    return 0;
                }
                $values['status'] = $current->status === 'disconnected' ? 'disconnected' : 'connected';

                return $this->query()->where('id', $id)->where('refresh_owner', $owner)->update($values);
            });
            Data::assert($changed === 1, 'La cuenta cambió durante la renovación. Vuelve a consultar.');

            return $data['access_token'];
        } catch (\Throwable $error) {
            $this->query()->where('id', $id)->where('refresh_owner', $owner)->update(['status' => 'refresh_unknown', 'last_error' => 'MP_REFRESH_RECONNECT', 'updated_at' => now()]);
            throw new \App\Services\Inventory\InventoryException('No se confirmó la renovación. Reconecta la misma cuenta para recuperar el acceso.', 'MP_REFRESH_RECONNECT', [], 503);
        }
    }
}
