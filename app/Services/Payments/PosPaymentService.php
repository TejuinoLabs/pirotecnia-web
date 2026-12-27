<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Cashier\PosAccess;
use App\Services\Cashier\PosAccountService;
use App\Services\Cashier\PosDraftService;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PosPaymentService
{
    public const SAFE_TERMINAL = ['cancelled', 'expired', 'refunded'];

    public const LABELS = ['creating' => 'Preparando QR', 'created' => 'Esperando pago QR', 'processing' => 'Procesando pago', 'action_required' => 'El cliente debe completar el pago', 'approved' => 'Pago recibido', 'failed' => 'Pago no aprobado', 'cancel_requested' => 'Cancelación por verificar', 'cancelled' => 'Cobro cancelado', 'expired' => 'Enlace vencido', 'unknown' => 'Resultado desconocido', 'reconciliation_required' => 'Revisión requerida', 'partially_refunded' => 'Reembolso parcial', 'refunded' => 'Pago reembolsado', 'charged_back' => 'Contracargo'];

    public function available(): bool
    {
        return Schema::hasTable('pos_payment_intents');
    }

    public function enabled(): bool
    {
        return $this->available() && config('mercadopago.enabled') && config('mercadopago.pos_enabled') && app(MercadoPagoClient::class)->configured();
    }

    public function draft(User $actor, string $uuid, string $action = 'view', bool $lock = false): object
    {
        $q = DB::table('pos_drafts')->where('uuid', $uuid);
        $draft = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($draft, 404);
        if (! empty($draft->is_account)) {
            return app(PosAccountService::class)->get($actor, $uuid, $action, $lock);
        }
        app(PosDraftService::class)->show($actor, $uuid);

        return $draft;
    }

    public function intent(User $actor, string $uuid, string $action = 'view'): object
    {
        abort_unless($this->available(), 404);
        $intent = app(PaymentProviderAccounts::class)->scopeIntents(DB::table('pos_payment_intents'))->where('uuid', $uuid)->first();
        abort_unless($intent, 404);
        $draft = DB::table('pos_drafts')->find($intent->draft_id);
        abort_unless($draft, 404);
        $this->draft($actor, $draft->uuid, $action);

        return $intent;
    }

    public function forDraft(int $draft): ?object
    {
        if (! $this->available()) {
            return null;
        }
        $intent = DB::table('pos_payment_intents')->where('active_draft_id', $draft)->first();
        if ($intent && ($intent->provider_account_id ?? null)) {
            app(PaymentProviderAccounts::class)->account($intent->provider_account_id);
        }
        if (! $intent) {
            return null;
        }

        return (object) ['payment_channel' => $intent->payment_channel ?? 'online', 'provider_account_id' => $intent->provider_account_id ?? null, 'terminal_id' => $intent->terminal_id ?? null, 'id' => $intent->id, 'uuid' => $intent->uuid, 'source_type' => 'pos', 'shift_id' => $intent->shift_id, 'provider' => 'mercadopago', 'status' => $intent->status, 'amount_cents' => (int) $intent->amount_cents, 'total_cents' => (int) $intent->total_cents, 'cash_due_cents' => (int) $intent->cash_applied_cents, 'transfer_due_cents' => (int) $intent->transfer_applied_cents, 'transfer_reference' => $intent->transfer_reference, 'verified_at' => $intent->verified_at, 'applied_at' => $intent->applied_at, 'reconciliation_reason' => $intent->reconciliation_reason];
    }

    public function assertUnencumbered(int $draft): void
    {
        Data::assert(! $this->forDraft($draft), 'Esta cuenta tiene un pago QR activo o recibido. Consulta el pago antes de cancelar, mover o transferir la cuenta.', 'POS_QR_LOCKED');
    }

    public function start(User $actor, string $draftUuid, array $input, string $channel = 'online'): array
    {
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'revision' => 'required|integer|min:0', 'cash_component_cents' => 'sometimes|integer|min:0|max:999999999999', 'transfer_component_cents' => 'sometimes|integer|min:0|max:999999999999', 'transfer_reference' => 'nullable|string|max:150', 'physical_stock_confirmed' => 'sometimes|boolean'])->validate();
        abort_unless($this->available(), 503, 'Falta habilitar el esquema de cobros QR.');
        $intent = DB::transaction(function () use ($actor, $draftUuid, $v, $channel) {
            $draft = $this->draft($actor, $draftUuid, 'checkout', true);
            app(PosAccess::class)->authorize($actor, 'sales.record_own');
            $old = DB::table('pos_payment_intents')->where('uuid', $v['request_id'])->first();
            if ($old) {
                if ($old->provider_account_id ?? null) {
                    app(PaymentProviderAccounts::class)->account($old->provider_account_id);
                }
                abort_unless((int) $old->draft_id === (int) $draft->id, 409);

                return $old;
            }
            $old = DB::table('pos_payment_intents')->where('active_draft_id', $draft->id)->first();
            if ($old) {
                if ($old->provider_account_id ?? null) {
                    app(PaymentProviderAccounts::class)->account($old->provider_account_id);
                }

                return $old;
            }
            $account = null;
            $terminal = null;
            if ($channel !== 'online') {
                Data::assert(in_array($channel, ['point', 'oauth_online'], true) && ($channel !== 'point' || config('mercadopago.point_enabled')), 'Este medio de pago no está habilitado.');
                Data::assert(config('mercadopago.environment') === 'test' || config('mercadopago.production_authorized'), 'La activación productiva todavía no está autorizada.');
                app(PaymentIntegrationAccess::class)->at($actor, 'payments.initiate', (int) $draft->location_id);
                $account = app(PaymentProviderAccounts::class)->active();
                Data::assert($account !== null, 'Vincula y activa una cuenta de Mercado Pago.');
                Data::assert($account->auth_type === 'oauth', 'Migra y verifica la cuenta mediante OAuth antes de usar este medio de pago.');
            } else {
                Data::assert($this->enabled(), 'Tarjeta / QR no está disponible. Los demás métodos siguen funcionando.');
            }
            Data::assert(in_array($draft->status, ['open', 'suspended']) && ! $draft->payment_request, 'La cuenta no permite iniciar otro cobro.');
            Data::assert((int) $draft->revision === $v['revision'], 'La cuenta cambió. Guarda y recarga antes de generar el QR.', 'DRAFT_REVISION_CONFLICT');
            Data::assert(! DB::table('public_catalog_requests')->where('draft_id', $draft->id)->exists(), 'Este pedido tiene su propio flujo de pago del catálogo; revísalo desde solicitudes.');
            $snapshot = app(PosPaymentSnapshot::class)->capture($actor, $draft, true);
            if ($account) {
                app(NonPyrotechnicEligibility::class)->assertItems($snapshot['items']);
            }
            $cash = (int) ($v['cash_component_cents'] ?? 0);
            $transfer = (int) ($v['transfer_component_cents'] ?? 0);
            Data::assert($cash + $transfer < $snapshot['total_cents'], 'El componente electrónico debe ser positivo.');
            if ($transfer) {
                app(PosAccess::class)->authorize($actor, 'sales.payment.record');
                Data::assert(strlen(trim($v['transfer_reference'] ?? '')) >= 3, 'Identifica la transferencia prevista con su referencia bancaria.');
            }
            $shift = DB::table('pos_shifts')->where('active_owner', $actor->id)->where('location_id', $draft->location_id)->first();
            Data::assert(! app(PosAccess::class)->scoped($actor) || $shift, 'Abre el turno de caja antes de cobrar con QR.');
            if ($channel === 'point') {
                Data::assert($shift !== null, 'Abre el turno de la caja que tiene asignada la terminal.');
                $terminal = app(PointTerminals::class)->forRegister($account->id, $shift->register_id);
            }
            $amount = $snapshot['total_cents'] - $cash - $transfer;
            $uuid = $v['request_id'];
            $reference = 'POS-'.$uuid;
            $return = $this->customerUrl($uuid, now());
            $body = ['type' => 'online', 'processing_mode' => 'manual', 'capture_mode' => 'automatic_async', 'total_amount' => Fixed::money($amount), 'external_reference' => $reference, 'description' => 'Cuenta '.($draft->account_number ?? $draft->id), 'expiration_time' => 'PT'.config('mercadopago.pos_expiration_minutes').'M', 'items' => app(PosPaymentSnapshot::class)->items($snapshot, $reference, $amount), 'config' => ['online' => ['success_url' => $return, 'failure_url' => $return, 'pending_url' => $return, 'auto_return' => 'all']]];
            if ($terminal) {
                $body = ['type' => 'point', 'external_reference' => $reference, 'expiration_time' => 'PT15M', 'description' => $reference, 'transactions' => ['payments' => [['amount' => Fixed::money($amount)]]], 'config' => ['point' => ['terminal_id' => $terminal->external_id, 'print_on_terminal' => 'no_ticket']]];
            }
            $providerFields = $account ? ['provider_account_id' => $account->id, 'terminal_id' => $terminal?->id, 'active_terminal_id' => $terminal?->id, 'payment_channel' => $channel] : [];
            $id = DB::table('pos_payment_intents')->insertGetId($providerFields + ['uuid' => $uuid, 'draft_id' => $draft->id, 'active_draft_id' => $draft->id, 'location_id' => $draft->location_id, 'created_by' => $actor->id, 'register_id' => $shift?->register_id, 'shift_id' => $shift?->id, 'external_reference' => $reference, 'idempotency_key' => $uuid, 'cancel_key' => (string) Str::uuid(), 'amount_cents' => $amount, 'total_cents' => $snapshot['total_cents'], 'cash_applied_cents' => $cash, 'transfer_applied_cents' => $transfer, 'transfer_reference' => $v['transfer_reference'] ?? null, 'status' => 'creating', 'physical_stock_confirmed' => (bool) ($v['physical_stock_confirmed'] ?? false), 'snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), 'snapshot_hash' => app(PosPaymentSnapshot::class)->hash($snapshot), 'provider_request' => Crypt::encryptString(json_encode($body, JSON_THROW_ON_ERROR)), 'expires_at' => now()->addMinutes(config('mercadopago.pos_expiration_minutes')), 'created_at' => now(), 'updated_at' => now()]);
            $this->event($id, 'created', 'creating', 'created');

            return DB::table('pos_payment_intents')->find($id);
        }, 3);

        return $this->present($this->createAtProvider($intent));
    }

    public function createAtProvider(object $intent): object
    {
        if ($intent->provider_order_id || in_array($intent->status, self::SAFE_TERMINAL)) {
            return $intent;
        }
        try {
            if ($intent->provider_account_id ?? null) {
                app(NonPyrotechnicEligibility::class)->assertItems(json_decode(Crypt::decryptString($intent->snapshot), true, flags: JSON_THROW_ON_ERROR)['items']);
            }
            $response = app(PaymentGateways::class)->forAccount($intent->provider_account_id ?? null)->create(json_decode(Crypt::decryptString($intent->provider_request), true, flags: JSON_THROW_ON_ERROR), $intent->idempotency_key, $intent->provider_account_id ?? null);
            Data::assert($response->successful(), 'Mercado Pago no confirmó la creación. Recupera esta misma operación.', 'MP_CREATE_UNKNOWN');
            $data = $response->json();
            $url = ($intent->payment_channel ?? 'online') === 'point' ? null : ($data['checkout_url'] ?? null);
            Data::assert(preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $data['id'] ?? '') && (($intent->payment_channel ?? 'online') === 'point' || app(MercadoPagoClient::class)->checkoutUrl($url)), 'La respuesta no incluye un checkout oficial válido.', 'MP_CREATE_UNKNOWN');
            DB::transaction(function () use ($intent, $data, $url) {
                $locked = DB::table('pos_payment_intents')->where('id', $intent->id)->lockForUpdate()->firstOrFail();
                Data::assert(! $locked->provider_order_id || $locked->provider_order_id === $data['id'], 'La referencia de la orden cambió. Requiere conciliación.');
                DB::table('pos_payment_intents')->where('id', $intent->id)->update(['provider_order_id' => $data['id'], 'checkout_url' => $url, 'status' => in_array($locked->status, ['creating', 'unknown']) ? 'created' : $locked->status, 'updated_at' => now()]);
            });
        } catch (\Throwable $e) {
            DB::table('pos_payment_intents')->where('id', $intent->id)->whereIn('status', ['creating', 'unknown'])->update(['status' => 'unknown', 'reconciliation_reason' => 'creation_response_unknown', 'updated_at' => now()]);
            if (! ($e instanceof \Illuminate\Http\Client\ConnectionException) && ! ($e instanceof \App\Services\Inventory\InventoryException)) {
                report(new \RuntimeException('Fallo interno al preparar una orden QR; no se registró el cuerpo del proveedor.'));
            }
        }

        return DB::table('pos_payment_intents')->find($intent->id);
    }

    public function present(object $intent, bool $public = false, ?object $knownDraft = null): array
    {
        $draft = $knownDraft ?? DB::table('pos_drafts')->find($intent->draft_id);
        $usable = $intent->checkout_url && app(MercadoPagoClient::class)->checkoutUrl($intent->checkout_url) && in_array($intent->status, ['created', 'action_required', 'failed']) && ! $intent->cancel_requested_at && (! $intent->expires_at || now()->lt($intent->expires_at));
        $data = ['uuid' => $intent->uuid, 'account_uuid' => $draft->uuid, 'account_number' => $draft->account_number ?? null, 'reference' => 'MP-'.strtoupper(substr($intent->uuid, 0, 8)), 'status' => $intent->status, 'label' => $intent->status === 'approved' && ! $intent->applied_at ? 'Pago recibido, venta pendiente de finalizar' : (self::LABELS[$intent->status] ?? 'Revisión requerida'), 'amount_cents' => (int) $intent->amount_cents, 'total_cents' => (int) $intent->total_cents, 'cash_component_cents' => (int) $intent->cash_applied_cents, 'transfer_component_cents' => (int) $intent->transfer_applied_cents, 'currency' => 'MXN', 'paid_at' => $intent->paid_at, 'applied_at' => $intent->applied_at, 'expires_at' => $intent->expires_at, 'checkout_url' => $usable ? $intent->checkout_url : null, 'can_cancel' => in_array($intent->status, ['creating', 'unknown', 'created', 'action_required', 'processing', 'failed', 'cancel_requested']), 'can_finalize' => $intent->status === 'approved' && ! $intent->applied_at, 'can_retry' => in_array($intent->status, self::SAFE_TERMINAL), 'sale_id' => $intent->sale_id];
        if ($public) {
            return array_intersect_key($data, array_flip(['reference', 'status', 'label', 'amount_cents', 'total_cents', 'currency', 'paid_at', 'applied_at']));
        }
        foreach (['expires_at', 'paid_at', 'applied_at'] as $date) {
            $data[$date] = $intent->{$date} ? \Carbon\Carbon::parse($intent->{$date})->toIso8601String() : null;
        }
        if ($intent->cancel_requested_at && ! $intent->paid_at && ! in_array($intent->status, self::SAFE_TERMINAL)) {
            $data['label'] = 'Cancelación pendiente de confirmar';
        }
        $data['customer_phone'] = $draft->client_phone;
        $data['account_alias'] = $draft->label;
        $data['account_customer_name'] = $draft->client_name;
        $data['reconciliation_reason'] = $intent->reconciliation_reason;
        $data['qr_url'] = $usable ? route('pos.payments.qr', ['uuid' => $intent->uuid]) : null;
        $viewer = request()->user();
        $data['can_refund'] = ($intent->payment_channel ?? '') === 'point' && $intent->status === 'approved' && (bool) $intent->applied_at && $viewer && app(PosAccess::class)->at($viewer, 'payments.refunds.authorize', (int) $intent->location_id);
        $data['payment_channel'] = $intent->payment_channel ?? 'online';
        $data['provider_account_id'] = $intent->provider_account_id ?? null;
        $data['terminal_name'] = ($intent->terminal_id ?? null) ? DB::table('payment_terminals')->where('id', $intent->terminal_id)->value('external_id') : null;
        if ($data['payment_channel'] === 'point' && in_array($intent->status, ['creating', 'created'], true)) {
            $data['label'] = $intent->status === 'creating' ? 'Enviando a terminal' : 'Esperando pago en terminal';
        }
        $data['customer_url'] = $this->customerUrl($intent->uuid, \Carbon\Carbon::parse($intent->created_at));

        return $data;
    }

    /** One grouped read, including recent paid accounts that have already left the open-account strip. */
    public function forAccounts(User $actor, array $drafts): array
    {
        if (! $this->available()) {
            return [];
        }
        $ids = array_map(fn ($draft) => (int) $draft->id, $drafts);
        $recent = DB::table('pos_payment_intents')->where('created_by', $actor->id)->where(function ($q) {
            $q->whereNotIn('status', self::SAFE_TERMINAL)->whereNull('applied_at')->orWhere('paid_at', '>=', now()->subDay());
        })->orderByDesc('id')->limit(50)->pluck('draft_id')->all();
        $candidates = DB::table('pos_drafts')->whereIn('id', array_unique([...$ids, ...$recent]))->get()->filter(function ($draft) use ($actor) {
            if (! empty($draft->is_account)) {
                return app(\App\Services\Cashier\PosAccountAccess::class)->allows($actor, $draft);
            }

            return (int) $draft->owner_id === $actor->id && hash_equals((string) $draft->device_id, (string) request()->header('X-POS-Device')) && app(PosAccess::class)->at($actor, 'sales.view_own', $draft->location_id);
        })->keyBy('id');
        if ($candidates->isEmpty()) {
            return [];
        }
        $latest = DB::table('pos_payment_intents')->whereIn('draft_id', $candidates->keys())->groupBy('draft_id')->selectRaw('MAX(id)');

        return app(PaymentProviderAccounts::class)->scopeIntents(DB::table('pos_payment_intents'))->whereIn('id', $latest)->get()->map(fn ($intent) => $this->present($intent, false, $candidates[$intent->draft_id]))->all();
    }

    public function customerUrl(string $uuid, \DateTimeInterface $created): string
    {
        $payload = ['uuid' => $uuid, 'purpose' => 'pos-payment-result', 'expires' => \Carbon\Carbon::instance($created)->addDays(30)->timestamp];
        $token = rtrim(strtr(base64_encode(Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR))), '+/', '-_'), '=');

        return url('/pago/'.$token);
    }

    public function event(int $intent, string $kind, string $status, string $suffix, array $metadata = []): void
    {
        DB::table('pos_payment_events')->insertOrIgnore(['intent_id' => $intent, 'event_key' => $intent.':'.$kind.':'.$suffix, 'kind' => $kind, 'status' => $status, 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    public function cancel(User $actor, string $uuid): array
    {
        $intent = $this->intent($actor, $uuid, 'checkout');
        if ($intent->provider_account_id ?? null) {
            app(PaymentIntegrationAccess::class)->at($actor, 'payments.cancel', (int) $intent->location_id);
        }
        if (in_array($intent->status, self::SAFE_TERMINAL) || $intent->applied_at) {
            return $this->present($intent);
        }
        DB::table('pos_payment_intents')->where('id', $intent->id)->whereNull('cancel_requested_at')->update(['cancel_requested_at' => now(), 'updated_at' => now()]);
        $intent = $this->createAtProvider($intent);
        if (! $intent->provider_order_id) {
            return $this->present($intent);
        }
        try {
            app(PosPaymentSynchronizer::class)->refresh($intent);
            $current = DB::table('pos_payment_intents')->find($intent->id);
            if (in_array($current->status, ['created', 'action_required', 'processing'])) {
                app(PaymentGateways::class)->forAccount($current->provider_account_id ?? null)->cancel($current->provider_order_id, $current->cancel_key, $current->provider_account_id ?? null);
                app(PosPaymentSynchronizer::class)->refresh($current);
            }
        } catch (\Throwable) {
            DB::table('pos_payment_intents')->where('id', $intent->id)->whereNotIn('status', ['approved', 'cancelled', 'expired', 'refunded', 'partially_refunded', 'charged_back'])->update(['status' => 'cancel_requested', 'reconciliation_reason' => 'cancellation_unconfirmed', 'updated_at' => now()]);
        }

        return $this->present(DB::table('pos_payment_intents')->find($intent->id));
    }
}
