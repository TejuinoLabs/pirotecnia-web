<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SeasonService
{
    public function create(int $account, User $actor, array $input): array
    {
        \App\Services\Inventory\InventoryData::assert(DB::table('commercial_accounts')->where('id', $account)->value('consignment_model') !== 'hybrid', 'Usa los cortes de consignación del POS.');
        app(CommercialAccess::class)->authorize($actor, $account, 'finance');
        $currentYear = (int) now(config('mobile.event_timezone'))->format('Y');
        $input['year'] ??= $currentYear;
        $validated = Validator::make($input, ['year' => ['required', 'integer', 'between:1900,'.$currentYear], 'name' => ['prohibited'], 'from_date' => ['prohibited'], 'to_date' => ['prohibited']])->validate();
        $year = (int) $validated['year'];
        $data = ['year' => $year, 'name' => 'Temporada '.$year, 'from_date' => sprintf('%04d-01-01', $year), 'to_date' => sprintf('%04d-12-31', $year)];

        return app(InventoryTransaction::class)->run(function () use ($account, $actor, $data) {
            $a = app(CommercialAccess::class)->account($actor, $account, true);
            $old = DB::table('commercial_seasons')->where('account_id', $account)->where('year', $data['year'])->first();
            if ($old) {
                Data::assert($old->from_date === $data['from_date'] && $old->to_date === $data['to_date'], 'La temporada ya tiene otro periodo.', 'SEASON_CONFLICT');

                return (array) $old;
            }
            Data::assert(! DB::table('commercial_seasons')->where('account_id', $account)->whereNull('year')->where('from_date', '<=', $data['to_date'])->where('to_date', '>=', $data['from_date'])->exists(), 'Existe una temporada histórica sin año clasificado. Revisa su identidad antes de abrir otra para el mismo año.', 'SEASON_LEGACY_REVIEW_REQUIRED');
            $principal = User::whereKey($a->principal_id)->where('status', 'active')->lockForUpdate()->first();
            Data::assert($principal && $a->active && $a->authorization === 'approved', 'La cuenta necesita autorización y responsable activo.');
            $id = Data::insert('commercial_seasons', $data + ['account_id' => $account, 'principal_id' => $principal->id, 'principal_name' => $principal->name, 'created_by' => $actor->id]);
            app(AuditService::class)->record($actor->id, 'commercial_season_created', 'commercial_account', $account, ['season_id' => $id] + $data);

            return (array) Data::get('commercial_seasons', $id);
        });
    }

    /** Idempotent calendar rollover; also used when a new account becomes eligible. */
    public function ensureCurrent(int $account, ?User $actor = null): ?array
    {
        if ($actor) {
            app(CommercialAccess::class)->account($actor, $account);
        }

        return app(InventoryTransaction::class)->run(function () use ($account, $actor) {
            $a = DB::table('commercial_accounts')->where('id', $account)->lockForUpdate()->first();
            $principal = $a ? User::whereKey($a->principal_id)->where('status', 'active')->first() : null;
            if (($a->consignment_model ?? 'legacy') === 'hybrid') {
                return null; // Explicit hybrid accounts never acquire legacy calendar seasons.
            }
            if (! $a || ! $a->active || $a->authorization !== 'approved' || ! $principal) {
                return null;
            }
            $year = (int) now(config('mobile.event_timezone'))->format('Y');
            $old = DB::table('commercial_seasons')->where('account_id', $account)->where('year', $year)->first();
            if ($old) {
                return (array) $old; // Never reopen or replace a closed season.
            }
            $from = sprintf('%04d-01-01', $year);
            $to = sprintf('%04d-12-31', $year);
            Data::assert(! DB::table('commercial_seasons')->where('account_id', $account)->whereNull('year')->where('from_date', '<=', $to)->where('to_date', '>=', $from)->exists(), 'La temporada histórica necesita identificar su año antes de iniciar otra.', 'SEASON_LEGACY_REVIEW_REQUIRED');
            $id = Data::insert('commercial_seasons', ['account_id' => $account, 'year' => $year, 'name' => 'Temporada '.$year, 'from_date' => $from, 'to_date' => $to, 'principal_id' => $principal->id, 'principal_name' => $principal->name, 'created_by' => $actor?->id ?? $principal->id]);
            app(AuditService::class)->record($actor?->id ?? $principal->id, 'commercial_season_started_automatically', 'commercial_account', $account, ['season_id' => $id, 'year' => $year, 'automatic' => true]);

            return (array) Data::get('commercial_seasons', $id);
        });
    }

    public function forPointOfSale(User $actor): array
    {
        $access = app(CommercialAccess::class);
        if (! ($access->staff($actor, 'deliver') && $access->staff($actor, 'prices')) && ! $access->staff($actor, 'finance')) {
            return [];
        }
        $seasons = [];
        foreach ($access->accounts($actor)->where('active', true)->where('authorization', 'approved')->pluck('id') as $id) {
            $s = $this->ensureCurrent((int) $id, $actor);
            if ($s && ! $s['closed_at']) {
                $seasons[] = array_intersect_key($s, array_flip(['id', 'name', 'year', 'principal_name', 'account_id']));
            }
        }

        return $seasons;
    }

    public function validate(int $account, ?int $season, string $date): void
    {
        if ($season === null) {
            return; // Existing operations are not assigned to a season by inference.
        }
        $row = DB::table('commercial_seasons')->where('id', $season)->where('account_id', $account)->lockForUpdate()->first();
        Data::assert($row !== null, 'La temporada no pertenece a esta cuenta.', 'SEASON_ACCOUNT_MISMATCH');
        Data::assert($row->closed_at === null, 'La temporada está cerrada.', 'SEASON_CLOSED');
        Data::assert($date >= $row->from_date && $date <= $row->to_date, 'La fecha está fuera de la temporada.', 'SEASON_DATE_MISMATCH');
    }

    /** Settlement projection only. No resale report or money is invented. */
    public function statement(int $account, int $season, User $actor): array
    {
        return app(InventoryTransaction::class)->run(function () use ($account, $season, $actor) {
            app(CommercialAccess::class)->account($actor, $account, true);
            $s = DB::table('commercial_seasons')->where('id', $season)->where('account_id', $account)->first();
            abort_unless($s, 404);
            if ($s->consignment_kind !== null) {
                $hybrid = app(ConsignmentService::class)->show($actor, $season);
                $sum = $hybrid['summary'];

                return ['season' => (array) $s, 'model' => 'hybrid', 'currency' => 'MXN', 'delivered_cents' => $sum['delivered_cents'], 'returned_cents' => $sum['returned_cents'], 'paid_cents' => $sum['paid_cents'], 'refunded_cents' => $sum['refunded_cents'], 'settlement_cents' => $sum['balance_cents'], 'remaining_cents' => max(0, $sum['balance_cents']), 'credit_cents' => max(0, -$sum['balance_cents']), 'pending_count' => $sum['pending_movements'], 'amounts_are_partial' => $sum['provisional'], 'pending_valuation_count' => $sum['pending_prices'], 'is_final' => $sum['state'] === 'settled', 'operations' => $hybrid['movements']];
            }
            if ($s->closing_snapshot) {
                return json_decode(\Illuminate\Support\Facades\Crypt::decryptString($s->closing_snapshot), true, flags: JSON_THROW_ON_ERROR);
            }
            $ops = DB::table('commercial_operations')->where('account_id', $account)->where('season_id', $season)->orderBy('id')->get();
            $posted = $ops->whereNotNull('confirmed_at');
            $delivered = (int) $posted->where('type', 'delivery')->sum('amount_cents');
            $returned = (int) $posted->where('type', 'return')->sum('amount_cents');
            $paid = (int) $posted->where('type', 'payment')->sum('amount_cents') - (int) $posted->where('type', 'payment_reversal')->sum('amount_cents');
            $checkoutIds = $posted->where('type', 'delivery')->pluck('pos_checkout_id')->filter()->unique()->values();
            $shipping = $checkoutIds->isEmpty() ? 0 : (int) DB::table('pos_checkouts')->whereIn('id', $checkoutIds)->pluck('receipt')->sum(fn ($receipt) => json_decode(\Illuminate\Support\Facades\Crypt::decryptString($receipt), true)['shipping_cents'] ?? 0);
            $balance = $delivered + $shipping - $returned - $paid;

            return ['season' => (array) $s, 'currency' => 'MXN', 'delivered_cents' => $delivered, 'returned_cents' => $returned, 'paid_cents' => $paid, 'shipping_cents' => $shipping,
                'settlement_cents' => $balance, 'remaining_cents' => max(0, $balance), 'credit_cents' => max(0, -$balance),
                'pending_count' => $ops->whereIn('status', ['draft', 'pending'])->count(),
                'amounts_are_partial' => $posted->where('pricing_status', '!=', 'valued')->isNotEmpty(), 'pending_valuation_count' => $posted->where('pricing_status', '!=', 'valued')->count(), 'is_final' => false, 'operations' => $ops->map(fn ($op) => ['id' => $op->id, 'type' => $op->type, 'status' => $op->status, 'business_date' => $op->business_date, 'amount_cents' => (int) $op->amount_cents, 'method' => $op->method, 'registered_by' => $op->created_by])->all()];
        });
    }

    public function close(int $account, int $season, User $actor): array
    {
        \App\Services\Inventory\InventoryData::assert(DB::table('commercial_accounts')->where('id', $account)->value('consignment_model') !== 'hybrid', 'Usa los cortes de consignación del POS.');
        app(CommercialAccess::class)->authorize($actor, $account, 'finance');

        return app(InventoryTransaction::class)->run(function () use ($account, $season, $actor) {
            app(CommercialAccess::class)->account($actor, $account, true);
            $row = DB::table('commercial_seasons')->where('id', $season)->where('account_id', $account)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->closing_snapshot) {
                return $this->statement($account, $season, $actor);
            }
            Data::assert($row->to_date <= app(OperationService::class)->today(), 'Espera al final de la temporada para conciliar definitivamente.');
            $snapshot = $this->statement($account, $season, $actor);
            Data::assert(($snapshot['pending_valuation_count'] ?? 0) === 0, 'Hay consignaciones pendientes de valoración.');
            Data::assert($snapshot['pending_count'] === 0, 'Hay operaciones sin validar.');
            Data::assert(! DB::table('commercial_operations')->where('season_id', $season)->where('requires_resolution', true)->whereNull('resolved_at')->whereNotIn('status', ['rejected', 'cancelled'])->exists(), 'Hay incidencias sin resolver.');
            Data::assert(! DB::table('commercial_stock_reconciliations as s')->join('commercial_lines as l', 'l.id', '=', 's.line_id')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.season_id', $season)->where('s.status', 'pending')->exists(), 'Hay entregas con faltante administrativo sin conciliar.');
            $physical = app(StatementService::class)->statement($account, $actor);
            Data::assert($physical['reconciliation']['financial_matches'], 'Resuelve las diferencias del libro antes de cerrar.');
            $posted = (int) DB::table('commercial_ledger as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.season_id', $season)->sum('l.amount_cents');
            $settlement = app(OperationService::class)->settleSeason($account, $season, $actor, $snapshot['settlement_cents'] - $posted, $row->to_date);
            $snapshot['settlement_operation_id'] = $settlement['id'];
            $snapshot['is_final'] = true;
            $snapshot['closed_at'] = now()->toIso8601String();
            $snapshot['closed_by'] = $actor->id;
            Data::update('commercial_seasons', $season, ['closed_at' => now(), 'closed_by' => $actor->id, 'closing_snapshot' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR))]);
            app(AuditService::class)->record($actor->id, 'commercial_season_closed', 'commercial_account', $account, ['season_id' => $season, 'settlement_cents' => $snapshot['settlement_cents']]);

            return $snapshot;
        });
    }
}
