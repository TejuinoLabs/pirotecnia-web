<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryException;
use App\Services\Payments\MercadoPagoOAuth;
use App\Services\Payments\PaymentIntegrationAccess;
use App\Services\Payments\PaymentIntegrationRemoval;
use App\Services\Payments\PaymentProviderAccounts;
use App\Services\Payments\PointTerminals;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PaymentIntegrationController extends Controller
{
    private function authorize(Request $r, string $permission): void
    {
        app(PaymentIntegrationAccess::class)->admin($r->user(), $permission);
    }

    public function index(Request $r)
    {
        $this->authorize($r, 'payments.transactions.view');
        $accounts = app(PaymentProviderAccounts::class);
        $allRows = $accounts->query()->get(['id', 'external_user_id', 'environment', 'auth_type', 'status', 'last_error', 'expires_at', 'last_synced_at', 'archived_at']);
        $rows = $allRows->whereNull('archived_at')->values();
        $terminals = DB::table('payment_terminals')->whereIn('account_id', $rows->pluck('id'))->whereNull('archived_at')->get();
        $archivedTerminals = DB::table('payment_terminals')->whereIn('account_id', $rows->pluck('id'))->whereNotNull('archived_at')->get();
        $transactions = DB::table('pos_payment_intents')->whereIn('provider_account_id', $allRows->pluck('id'))->orderByDesc('id')->limit(50)->get(['uuid', 'status', 'payment_channel', 'amount_cents', 'register_id', 'provider_account_id', 'created_at', 'reconciliation_reason', 'sale_id']);

        $active = $accounts->active();

        return response()->view('panel.integrations.mercadopago', ['accounts' => $rows, 'archivedAccounts' => $allRows->whereNotNull('archived_at')->values(), 'archivedTerminals' => $archivedTerminals, 'active' => $active ? (object) ['id' => $active->id, 'external_user_id' => $active->external_user_id] : null, 'activeId' => $accounts->selectedId(), 'permissions' => app(\App\Services\Authorization\AuthorizationService::class)->effective($r->user()), 'terminals' => $terminals, 'transactions' => $transactions, 'registers' => DB::table('pos_registers')->where('active', true)->get(['id', 'name']), 'manualConfigured' => (bool) config('mercadopago.seller_id'), 'environment' => $accounts->scope()['environment']])->header('Cache-Control', 'private, no-store');
    }

    public function removeAccount(Request $r, int $id)
    {
        $this->authorize($r, 'payments.accounts.disconnect');
        $r->validate(['confirm' => 'required|accepted']);
        app(PaymentIntegrationRemoval::class)->account($id);
        app(AuditService::class)->record($r->user()->id, 'payment_account_removed', 'payment_provider_account', $id);

        return back()->with('integration_status', 'Cuenta retirada del panel. Sus terminales se retiraron y sus cajas quedaron libres. El historial se conserva.');
    }

    public function removeTerminal(Request $r, int $id)
    {
        $this->authorize($r, 'payments.terminals.manage');
        $this->authorize($r, 'payments.terminals.assign');
        $r->validate(['confirm' => 'required|accepted']);
        app(PaymentIntegrationRemoval::class)->terminal($id);
        app(AuditService::class)->record($r->user()->id, 'payment_terminal_removed', 'payment_terminal', $id);

        return back()->with('integration_status', 'Terminal retirada del panel y caja liberada. El historial se conserva.');
    }

    public function restoreTerminal(Request $r, int $id)
    {
        $this->authorize($r, 'payments.terminals.manage');
        $this->authorize($r, 'payments.terminals.assign');
        $r->validate(['confirm' => 'required|accepted']);
        app(PaymentIntegrationRemoval::class)->restoreTerminal($id);
        app(AuditService::class)->record($r->user()->id, 'payment_terminal_restored', 'payment_terminal', $id);

        return back()->with('integration_status', 'Terminal recuperada sin caja y deshabilitada. Revisa su configuración antes de volver a usarla.');
    }

    public function connect(Request $r)
    {
        $this->authorize($r, 'payments.accounts.link');

        return redirect()->away(app(MercadoPagoOAuth::class)->begin($r));
    }

    public function callback(Request $r)
    {
        $this->authorize($r, 'payments.accounts.link');
        try {
            $account = app(MercadoPagoOAuth::class)->callback($r);
            app(AuditService::class)->record($r->user()->id, 'payment_account_linked', 'payment_provider_account', $account->id, ['auth_type' => 'oauth']);

            return redirect()->route('integrations.mercadopago')->with('integration_status', 'Cuenta vinculada. Si es una cuenta diferente, confirma su activación.');
        } catch (InventoryException $e) {
            return redirect()->route('integrations.mercadopago')->with('integration_error', $e->getMessage());
        }
    }

    public function manual(Request $r)
    {
        $this->authorize($r, 'payments.accounts.link');
        $account = app(PaymentProviderAccounts::class)->importManual();
        abort_unless($account, 422, 'No existe configuración manual en el servidor.');
        app(AuditService::class)->record($r->user()->id, 'payment_manual_account_registered', 'payment_provider_account', $account->id);

        return back()->with('integration_status', 'Configuración manual identificada. Las operaciones anteriores conservan sus credenciales.');
    }

    public function activate(Request $r, int $id)
    {
        $this->authorize($r, 'payments.accounts.switch');
        $v = $r->validate(['confirm' => 'required|accepted', 'expected_active_id' => 'nullable|integer']);
        app(PaymentProviderAccounts::class)->activate($id, isset($v['expected_active_id']) ? (int) $v['expected_active_id'] : null);
        app(AuditService::class)->record($r->user()->id, 'payment_account_activated', 'payment_provider_account', $id);

        return back()->with('integration_status', 'Cuenta activa para nuevos cobros elegibles.');
    }

    public function disconnect(Request $r, int $id)
    {
        $this->authorize($r, 'payments.accounts.disconnect');
        $r->validate(['confirm' => 'required|accepted']);
        app(PaymentProviderAccounts::class)->disconnect($id);
        app(AuditService::class)->record($r->user()->id, 'payment_account_disconnected', 'payment_provider_account', $id);

        return back()->with('integration_status', 'Cuenta desvinculada localmente para nuevos cobros. Se conserva el historial y acceso de conciliación.');
    }

    public function synchronize(Request $r, int $id)
    {
        $this->authorize($r, 'payments.terminals.manage');
        app(PaymentProviderAccounts::class)->account($id);
        app(PointTerminals::class)->synchronize($id);
        app(AuditService::class)->record($r->user()->id, 'payment_terminals_synchronized', 'payment_provider_account', $id);

        return back()->with('integration_status', 'Terminales sincronizadas.');
    }

    public function reconcile(Request $r, int $id)
    {
        $this->authorize($r, 'payments.reconcile');
        app(PaymentProviderAccounts::class)->account($id);
        $intents = DB::table('pos_payment_intents')->where('provider_account_id', $id)->orderByDesc('id')->limit(100)->pluck('uuid');
        foreach ($intents as $uuid) {
            \App\Jobs\ReconcilePosPayment::dispatch($uuid)->afterCommit();
        }
        app(AuditService::class)->record($r->user()->id, 'payment_reconciliation_requested', 'payment_provider_account', $id, ['operations' => $intents->count()]);

        return back()->with('integration_status', 'Consulta de conciliación solicitada para las últimas operaciones.');
    }

    public function assign(Request $r, int $id)
    {
        $this->authorize($r, 'payments.terminals.assign');
        app(PointTerminals::class)->assign($r->user(), $id, $r->all());
        app(AuditService::class)->record($r->user()->id, 'payment_terminal_assigned', 'payment_terminal', $id, $r->only('register_id', 'active'));

        return back()->with('integration_status', 'Asignación guardada.');
    }

    public function pdv(Request $r, int $id)
    {
        $this->authorize($r, 'payments.terminals.manage');
        $r->validate(['confirm' => 'required|accepted']);
        abort_if(config('mercadopago.environment') === 'production' && ! config('mercadopago.production_authorized'), 403, 'La configuración productiva todavía no está autorizada.');
        app(PointTerminals::class)->pdv($id);
        app(AuditService::class)->record($r->user()->id, 'payment_terminal_pdv_requested', 'payment_terminal', $id);

        return back()->with('integration_status', 'Configuración PDV consultada. Verifica y reinicia la terminal según la guía del proveedor.');
    }
}
