<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Cashier\PosAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Branch-scoped electronic ledger; it never infers fees or cash from gross electronic sales. */
final class PosPaymentReport
{
    public function listing(User $actor, array $input): array
    {
        $v = Validator::make($input, ['from' => 'sometimes|date_format:Y-m-d', 'to' => 'sometimes|date_format:Y-m-d|after_or_equal:from', 'location_id' => 'nullable|integer|min:1', 'seller_id' => 'nullable|integer|min:1', 'status' => 'nullable|string|max:40', 'reference' => 'nullable|string|max:100', 'page' => 'sometimes|integer|min:1', 'method' => 'nullable|in:mercadopago,mixed,point,oauth_online'])->validate();
        abort_unless(app(PosPaymentService::class)->available(), 503, 'Falta instalar el esquema de cobros QR.');
        $access = app(PosAccess::class);
        abort_unless($access->internal($actor), 403);
        $locations = DB::table('inventory_locations')->pluck('id')->filter(fn ($id) => $access->at($actor, 'finance.cash.view', (int) $id))->all();
        abort_unless(count($locations), 403);
        $from = \Carbon\Carbon::parse($v['from'] ?? now(config('pos.timezone'))->toDateString(), config('pos.timezone'))->startOfDay();
        $to = \Carbon\Carbon::parse($v['to'] ?? $from->toDateString(), config('pos.timezone'))->endOfDay();
        abort_if($from->diffInDays($to) > 366, 422, 'Elige un rango de hasta un año.');
        $query = DB::table('pos_payment_intents as p')->whereIn('p.location_id', $locations)->whereBetween('p.created_at', [$from->copy()->setTimezone(config('app.timezone')), $to->copy()->setTimezone(config('app.timezone'))]);
        app(PaymentProviderAccounts::class)->scopeIntents($query, 'p.');
        foreach (['location_id', 'seller_id' => 'created_by', 'status'] as $key => $column) {
            $field = is_int($key) ? $column : $key;
            if (! empty($v[$field])) {
                $query->where('p.'.$column, $v[$field]);
            }
        }
        if (! empty($v['reference'])) {
            $query->where(fn ($q) => $q->where('p.external_reference', 'like', '%'.$v['reference'].'%')->orWhere('p.provider_order_id', $v['reference'])->orWhere('p.provider_payment_id', $v['reference']));
        }
        if (($v['method'] ?? null) === 'mixed') {
            $query->whereRaw('(p.cash_applied_cents + p.transfer_applied_cents) > 0');
        }
        if (($v['method'] ?? null) === 'mercadopago') {
            $query->where('p.cash_applied_cents', 0)->where('p.transfer_applied_cents', 0);
        }
        if (in_array($v['method'] ?? null, ['point', 'oauth_online'], true)) {
            $query->where('p.payment_channel', $v['method']);
        }
        $summary = (clone $query)->selectRaw("COUNT(*) as operations, SUM(CASE WHEN p.paid_at IS NOT NULL THEN p.amount_cents ELSE 0 END) as accredited_gross_cents, SUM(CASE WHEN p.applied_at IS NOT NULL THEN p.cash_applied_cents ELSE 0 END) as physical_cash_cents, SUM(CASE WHEN p.applied_at IS NOT NULL THEN p.transfer_applied_cents ELSE 0 END) as transfer_cents, SUM(CASE WHEN p.paid_at IS NOT NULL AND p.applied_at IS NULL THEN 1 ELSE 0 END) as unapplied, SUM(CASE WHEN p.status IN ('refunded','partially_refunded','charged_back') THEN 1 ELSE 0 END) as reversals")->first();
        $refunds = \Illuminate\Support\Facades\Schema::hasTable('payment_refunds')
            ? (int) DB::table('payment_refunds')->where('status', 'confirmed')->whereIn('intent_id', (clone $query)->select('p.id'))->sum('amount_cents') : 0;
        $summary->refunded_electronic_cents = $refunds;
        $rows = $query->leftJoin('users as u', 'u.id', '=', 'p.created_by')->leftJoin('inventory_locations as l', 'l.id', '=', 'p.location_id')->orderByDesc('p.id')->paginate(25, ['p.*', 'u.name as seller_name', 'l.name as location_name'], 'page', $v['page'] ?? 1);
        $rows->setCollection($rows->getCollection()->map(function ($p) {
            $result = app(PosPaymentService::class)->present($p);

            return $result + ['created_at' => $p->created_at, 'seller_name' => $p->seller_name, 'location_name' => $p->location_name, 'register_id' => $p->register_id, 'shift_id' => $p->shift_id, 'provider_order_id' => $p->provider_order_id, 'provider_payment_id' => $p->provider_payment_id, 'verified_at' => $p->verified_at, 'external_reference' => $p->external_reference, 'fee_cents' => null, 'fee_tax_cents' => null, 'net_cents' => null, 'funds_available_at' => null];
        }));

        return ['payments' => $rows, 'summary' => (array) $summary, 'fees_note' => 'Comisiones, impuestos y disponibilidad no informados por la consulta de órdenes. No se estiman.'];
    }

    public function events(User $actor, string $uuid): array
    {
        $intent = app(PaymentProviderAccounts::class)->scopeIntents(DB::table('pos_payment_intents'))->where('uuid', $uuid)->firstOrFail();
        abort_unless(app(PosAccess::class)->at($actor, 'finance.cash.view', $intent->location_id), 403);

        return DB::table('pos_payment_events')->where('intent_id', $intent->id)->orderByDesc('id')->limit(100)->get(['kind', 'status', 'created_at'])->all();
    }
}
