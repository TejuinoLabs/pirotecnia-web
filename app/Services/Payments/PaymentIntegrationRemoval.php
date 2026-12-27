<?php

namespace App\Services\Payments;

use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;

/** Remove local configuration without deleting identities referenced by financial history. */
final class PaymentIntegrationRemoval
{
    public function account(int $id): void
    {
        DB::transaction(function () use ($id) {
            $account = app(PaymentProviderAccounts::class)->query()->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($account->archived_at) {
                return;
            }
            $terminals = DB::table('payment_terminals')->where('account_id', $id)->orderBy('id')->lockForUpdate()->get();
            Data::assert(! $terminals->contains(fn ($row) => (bool) $row->configuring), 'Hay una terminal actualizando su configuración. Espera a que termine antes de quitar la cuenta.');
            Data::assert(! DB::table('pos_payment_intents')->where('provider_account_id', $id)
                ->where(fn ($query) => $query->whereNotNull('active_draft_id')->orWhereNotNull('active_terminal_id'))->exists(),
                'Esta cuenta tiene cobros pendientes. Consulta su estado y concílialos antes de quitarla.');

            DB::table('payment_provider_settings')->where('active_account_id', $id)->update(['active_account_id' => null, 'updated_at' => now()]);
            DB::table('payment_terminals')->where('account_id', $id)->whereNull('archived_at')->update($this->terminalValues());
            DB::table('payment_provider_accounts')->where('id', $id)->update(['archived_at' => now(), 'status' => 'disconnected', 'updated_at' => now()]);
        }, 3);
    }

    public function terminal(int $id): void
    {
        $terminal = DB::table('payment_terminals')->where('id', $id)->firstOrFail();
        DB::transaction(function () use ($terminal, $id) {
            app(PaymentProviderAccounts::class)->query()->where('id', $terminal->account_id)->lockForUpdate()->firstOrFail();
            $row = DB::table('payment_terminals')->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($row->archived_at) {
                return;
            }
            Data::assert(! $row->configuring, 'La terminal está actualizando su configuración. Espera a que termine antes de quitarla.');
            Data::assert(! DB::table('pos_payment_intents')->where('active_terminal_id', $id)->exists(), 'La terminal tiene un cobro pendiente. Consulta su estado antes de quitarla.');
            DB::table('payment_terminals')->where('id', $id)->update($this->terminalValues());
        }, 3);
    }

    private function terminalValues(): array
    {
        return ['archived_at' => now(), 'register_id' => null, 'active' => false, 'available' => false, 'updated_at' => now()];
    }

    public function restoreTerminal(int $id): void
    {
        $terminal = DB::table('payment_terminals')->where('id', $id)->firstOrFail();
        DB::transaction(function () use ($terminal, $id) {
            app(PaymentProviderAccounts::class)->query()->where('id', $terminal->account_id)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
            $row = DB::table('payment_terminals')->where('id', $id)->lockForUpdate()->firstOrFail();
            if (! $row->archived_at) {
                return;
            }
            DB::table('payment_terminals')->where('id', $id)->update(['archived_at' => null, 'register_id' => null, 'active' => false, 'available' => false, 'updated_at' => now()]);
        }, 3);
    }
}
