<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class PointTerminals
{
    public function synchronize(int $account): void
    {
        $identity = app(PaymentProviderAccounts::class)->account($account);
        Data::assert(! $identity->archived_at, 'Esta cuenta fue retirada del sistema. Vuelve a vincularla antes de sincronizar.');
        Data::assert($identity->auth_type === 'oauth', 'Verifica primero la cuenta mediante OAuth; no se infiere el ambiente de una credencial manual.');
        $client = app(MercadoPagoClient::class);
        $all = [];
        $offset = 0;
        do {
            try {
                $http = $client->httpForAccount($account);
                $response = $http->get('https://api.mercadopago.com/terminals/v1/list', ['limit' => 50, 'offset' => $offset]);
            } catch (\Illuminate\Http\Client\ConnectionException) {
                throw PointTerminalFailure::connection('Consultar terminales');
            }
            if (! $response->successful()) {
                throw PointTerminalFailure::response($response, 'Consultar terminales', $http);
            }
            Data::assert(is_array($response->json('data.terminals')), 'Mercado Pago respondió HTTP '.$response->status().', pero la lista de terminales no tiene el formato esperado. Se conserva la configuración anterior.', 'MP_TERMINALS_INVALID_RESPONSE');
            $rows = $response->json('data.terminals');
            foreach ($rows as $row) {
                Data::assert(is_string($row['id'] ?? null) && strlen($row['id']) <= 150 && in_array($row['operating_mode'] ?? null, ['PDV', 'SELF_SERVICE', 'STANDALONE', 'UNDEFINED'], true), 'La lista de terminales no tiene el formato esperado.');
                $all[] = $row;
            }
            $offset += count($rows);
            $total = (int) $response->json('paging.total', $offset);
            Data::assert($offset <= 5000 && ($offset >= $total || count($rows) > 0), 'No se confirmó la lista completa de terminales.');
        } while ($offset < $total);
        DB::transaction(function () use ($all, $account) {
            app(PaymentProviderAccounts::class)->query()->where('id', $account)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
            DB::table('payment_terminals')->where('account_id', $account)->update(['available' => false]);
            foreach ($all as $row) {
                if (DB::table('payment_terminals')->where('account_id', $account)->where('external_id', $row['id'])->whereNotNull('archived_at')->exists()) {
                    continue;
                }
                DB::table('payment_terminals')->updateOrInsert(['account_id' => $account, 'external_id' => $row['id']], ['model' => mb_substr(explode('__', $row['id'])[0], 0, 80), 'store_id' => $row['store_id'] ?? null, 'pos_id' => $row['pos_id'] ?? null, 'operating_mode' => $row['operating_mode'], 'available' => true, 'synced_at' => now(), 'updated_at' => now()]);
            }
            DB::table('payment_provider_accounts')->where('id', $account)->update(['last_synced_at' => now(), 'updated_at' => now()]);
        });
    }

    public function assign(User $actor, int $id, array $input): void
    {
        $v = Validator::make($input, ['register_id' => 'nullable|integer|exists:pos_registers,id', 'active' => 'required|boolean'])->validate();
        $terminal = DB::table('payment_terminals')->where('id', $id)->firstOrFail();
        app(PaymentProviderAccounts::class)->account($terminal->account_id);
        DB::transaction(function () use ($id, $v, $terminal) {
            app(PaymentProviderAccounts::class)->query()->where('id', $terminal->account_id)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
            $row = DB::table('payment_terminals')->where('id', $id)->lockForUpdate()->firstOrFail();
            Data::assert(! $row->archived_at, 'Esta terminal fue retirada del sistema.');
            Data::assert(! $row->configuring, 'La terminal está actualizando su configuración.');
            Data::assert(! DB::table('pos_payment_intents')->where('active_terminal_id', $id)->exists(), 'La terminal tiene un cobro pendiente; concílialo antes de cambiar su asignación.');
            if ($v['register_id'] ?? null) {
                $register = DB::table('pos_registers')->where('id', $v['register_id'])->lockForUpdate()->firstOrFail();
                Data::assert((bool) $register->active, 'La caja está desactivada.');
                Data::assert(! DB::table('payment_terminals')->where('register_id', $register->id)->where('id', '!=', $id)->exists(), 'La caja ya tiene una terminal asignada.');
            }
            DB::table('payment_terminals')->where('id', $id)->update(['register_id' => $v['register_id'] ?? null, 'active' => $v['active'], 'updated_at' => now()]);
        });
    }

    public function pdv(int $id): void
    {
        $terminal = DB::table('payment_terminals')->where('id', $id)->firstOrFail();
        $identity = app(PaymentProviderAccounts::class)->account($terminal->account_id);
        Data::assert(! $identity->archived_at, 'No se puede configurar la terminal porque su cuenta fue retirada del sistema.');
        Data::assert($identity->auth_type === 'oauth', 'La cuenta de esta terminal no tiene autorización OAuth.');
        Data::assert($identity->status === 'connected', 'La cuenta de esta terminal no está conectada. No se envió la solicitud de modo PDV.');
        DB::transaction(function () use ($id, $terminal) {
            app(PaymentProviderAccounts::class)->query()->where('id', $terminal->account_id)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
            $row = DB::table('payment_terminals')->where('id', $id)->lockForUpdate()->firstOrFail();
            Data::assert(! $row->archived_at, 'Esta terminal fue retirada del sistema.');
            Data::assert(! $row->configuring, 'Ya hay una solicitud de configuración en curso para esta terminal.');
            Data::assert(! DB::table('pos_payment_intents')->where('active_terminal_id', $id)->exists(), 'La terminal tiene un cobro pendiente. No se envió la solicitud de modo PDV.');
            DB::table('payment_terminals')->where('id', $id)->update(['configuring' => true, 'available' => false]);
        });
        try {
            try {
                $http = app(MercadoPagoClient::class)->httpForAccount($terminal->account_id);
            } catch (InventoryException $error) {
                throw new PointTerminalFailure('No se pudo preparar la autorización de la cuenta. '.$error->getMessage(), $error->errorCode, ['provider' => ['operation' => 'Autorizar solicitud', 'provider_message' => $error->getMessage()]], $error->status);
            }
            try {
                $response = $http->patch('https://api.mercadopago.com/terminals/v1/setup', ['terminals' => [['id' => $terminal->external_id, 'operating_mode' => 'PDV']]]);
            } catch (\Illuminate\Http\Client\ConnectionException) {
                throw PointTerminalFailure::connection('Solicitar modo PDV');
            }
            if (! $response->successful()) {
                throw PointTerminalFailure::response($response, 'Solicitar modo PDV', $http);
            }
            try {
                $this->synchronize($terminal->account_id);
            } catch (InventoryException $error) {
                throw PointTerminalFailure::verification($error);
            }
            $confirmed = DB::table('payment_terminals')->where('id', $id)->firstOrFail();
            if (! $confirmed->available || $confirmed->operating_mode !== 'PDV') {
                $detail = $confirmed->available ? 'Modo informado por la última consulta: '.$confirmed->operating_mode.'.' : 'La terminal no aparece en la última lista recibida.';
                throw new PointTerminalFailure('La solicitud recibió una respuesta HTTP exitosa, pero el modo PDV todavía no está confirmado. '.$detail, 'MP_TERMINAL_MODE_UNCONFIRMED', ['provider' => ['operation' => 'Verificar modo PDV', 'provider_message' => $detail, 'setup_accepted' => true]], 409);
            }
        } finally {
            DB::table('payment_terminals')->where('id', $id)->update(['configuring' => false]);
        }
    }

    public function forRegister(int $account, int $register): object
    {
        app(PaymentProviderAccounts::class)->query()->where('id', $account)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
        $terminal = DB::table('payment_terminals')->where('account_id', $account)->whereNull('archived_at')->where('register_id', $register)->lockForUpdate()->firstOrFail();

        return $terminal;
    }
}
