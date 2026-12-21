<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;

class StatementService
{
    public function custody(int $account, ?string $until = null): array
    {
        $until ??= app(OperationService::class)->today();
        $delivered = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.account_id', $account)->where('o.type', 'delivery')->whereNotNull('o.confirmed_at')->where('o.business_date', '<=', $until)->orderBy('l.id')->get(['l.*', 'o.mode', 'o.business_date', 'o.id as delivery_id']);
        $used = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.account_id', $account)->whereIn('o.type', ['sale', 'return'])->whereNotNull('o.confirmed_at')->where('o.business_date', '<=', $until)->selectRaw('l.delivery_line_id, o.type, SUM(l.quantity_milli) as quantity, SUM(l.amount_cents) as amount')->groupBy('l.delivery_line_id', 'o.type')->get()->groupBy('delivery_line_id');

        return $delivered->map(function ($line) use ($used) {
            $rows = ($used[$line->id] ?? collect())->keyBy('type');
            $sold = (int) ($rows['sale']->quantity ?? 0);
            $returned = (int) ($rows['return']->quantity ?? 0);

            return (array) $line + ['received_milli' => $line->quantity_milli, 'sold_milli' => $sold, 'returned_milli' => $returned, 'remaining_milli' => $line->quantity_milli - $sold - $returned,
                'sold_cents' => (int) ($rows['sale']->amount ?? 0), 'returned_cents' => (int) ($rows['return']->amount ?? 0),
                'remaining_cents' => $line->amount_cents === null ? null : $line->amount_cents - (int) ($rows['sale']->amount ?? 0) - (int) ($rows['return']->amount ?? 0),
                'label' => 'COM-'.str_pad((string) $line->delivery_id, 8, '0', STR_PAD_LEFT).' · '.$line->product_name.' · '.($line->unit_price_cents === null ? 'Precio pendiente' : Fixed::money($line->unit_price_cents).' MXN/'.$line->unit)];
        })->all();
    }

    public function statement(int $account, User $actor, array $filters = []): array
    {
        $a = app(CommercialAccess::class)->account($actor, $account);

        return $this->project($account, $a, $filters);
    }

    /** Read-only portal access never grants capture/reconciliation permissions. */
    public function customerStatement(int $account, User $customer, array $filters = []): array
    {
        abort_unless($customer->status === 'active', 403);
        $client = app(\App\Services\Website\WebsitePlatformService::class)->clientId($customer);
        $a = DB::table('commercial_accounts')->where('id', $account)->where('client_id', $client ?? 0)->first();
        abort_unless($a, 404);

        return $this->project($account, $a, $filters);
    }

    private function project(int $account, object $a, array $filters): array
    {
        if (($a->consignment_model ?? 'legacy') === 'hybrid') {
            return app(ConsignmentService::class)->accountProjection($account, $filters);
        }
        if (! empty($filters['season'])) {
            $cuts = DB::table('commercial_cuts')->where('account_id', $account)->where('season', $filters['season'])->get(['from_date', 'to_date']);
            Data::assert($cuts->isNotEmpty(), 'No hay cortes para esa temporada.');
            $filters['from'] = $cuts->min('from_date');
            $filters['to'] = $cuts->max('to_date');
        }
        $from = $filters['from'] ?? '1900-01-01';
        $until = $filters['to'] ?? app(OperationService::class)->today();
        Data::assert($from <= $until, 'Periodo inválido.');
        $all = DB::table('commercial_ledger as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('l.account_id', $account)->where('l.business_date', '<=', $until)->orderBy('l.business_date')->orderBy('l.id')->get(['l.*', 'o.type as operation_type', 'o.status as operation_status']);
        $balance = 0;
        $opening = 0;
        $timeline = [];
        foreach ($all as $row) {
            $balance += $row->amount_cents;
            if ($row->business_date < $from) {
                $opening = $balance;

                continue;
            }
            $folio = 'COM-'.str_pad((string) $row->operation_id, 8, '0', STR_PAD_LEFT);
            if (! empty($filters['type']) && $row->operation_type !== $filters['type']) {
                continue;
            }
            if (! empty($filters['status']) && $row->operation_status !== $filters['status']) {
                continue;
            }
            if (! empty($filters['folio']) && ! str_contains($folio, $filters['folio'])) {
                continue;
            }
            $timeline[] = (array) $row + ['folio' => $folio, 'balance_cents' => $balance];
        }
        $posted = DB::table('commercial_operations')->where('account_id', $account)->whereNotNull('confirmed_at')->where('business_date', '<=', $until)->get();
        $paid = (int) $posted->where('type', 'payment')->sum('amount_cents') - (int) $posted->where('type', 'payment_reversal')->sum('amount_cents');
        $applications = (int) DB::table('commercial_applications')->where('account_id', $account)->where('business_date', '<=', $until)->sum('amount_cents');
        $reversed = (int) $posted->where('type', 'payment_reversal')->sum(fn ($o) => Data::json($o->receipt)['reversed_applied_cents'] ?? 0);
        $applied = $applications - $reversed;
        $seasonPaid = (int) $posted->whereNotNull('season_id')->where('type', 'payment')->sum('amount_cents') - (int) $posted->whereNotNull('season_id')->where('type', 'payment_reversal')->sum('amount_cents');
        $custody = $this->custody($account, $until);
        $pending = DB::table('commercial_operations')->where('account_id', $account)->where('status', 'pending')->get();
        $expected = collect($this->custody($account))->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('remaining_milli'));
        $physical = DB::table('inventory_balances')->where('location_id', $a->location_id)->get()->mapWithKeys(fn ($b) => [$b->product_id => (int) round((float) $b->quantity * 1000)]);
        $differences = [];
        foreach ($expected->keys()->merge($physical->keys())->unique() as $id) {
            $delta = ($physical[$id] ?? 0) - ($expected[$id] ?? 0);
            if ($delta !== 0) {
                $differences[] = ['product_id' => $id, 'expected_milli' => $expected[$id] ?? 0, 'physical_milli' => $physical[$id] ?? 0, 'difference_milli' => $delta];
            }
        }
        $posAllocations = (int) DB::table('commercial_ledger')->where('account_id', $account)->where('business_date', '<=', $until)->where(fn ($q) => $q->where('entry_key', 'like', 'pos-allocation-%')->orWhere('entry_key', 'like', 'pos-return-%')->orWhere('entry_key', 'like', 'pos-shipping-%')->orWhere('entry_key', 'season-close'))->sum('amount_cents');
        $expectedBalance = $posAllocations + (int) collect($custody)->where('mode', 'credit')->sum(fn ($l) => $l['amount_cents'] - $l['returned_cents']) + (int) collect($custody)->where('mode', 'consignment')->sum('sold_cents') + (int) $posted->where('type', 'adjustment')->sum('amount_cents') - $applied - $seasonPaid;
        $page = max(1, (int) ($filters['page'] ?? 1));

        return ['account' => (array) $a, 'currency' => 'MXN', 'from' => $from, 'to' => $until, 'opening_cents' => $opening, 'balance_cents' => $balance,
            'amounts_are_partial' => $posted->where('pricing_status', '!=', 'valued')->isNotEmpty(), 'pending_valuation_count' => $posted->where('pricing_status', '!=', 'valued')->count(), 'due_cents' => max(0, $balance), 'credit_cents' => max(0, -$balance), 'paid_cents' => $paid, 'applied_cents' => $applied, 'unapplied_cents' => $paid - $applied - $seasonPaid, 'season_paid_cents' => $seasonPaid,
            'pending_payments_cents' => (int) $pending->where('type', 'payment')->sum('amount_cents'),
            'received_cents' => (int) collect($custody)->sum('amount_cents'), 'sold_cents' => (int) collect($custody)->sum('sold_cents'), 'returned_cents' => (int) collect($custody)->sum('returned_cents'), 'custody_cents' => (int) collect($custody)->sum('remaining_cents'),
            'custody' => $custody, 'pending_returns' => $pending->where('type', 'return')->count(), 'open_incidents' => DB::table('commercial_operations')->where('account_id', $account)->where('requires_resolution', true)->whereNull('resolved_at')->whereNotIn('status', ['cancelled', 'rejected'])->count(),
            'reconciliation' => ['as_of' => app(OperationService::class)->today(), 'physical_differences' => $differences, 'physical_matches' => count($differences) === 0, 'financial_expected_cents' => $expectedBalance, 'financial_matches' => $balance === $expectedBalance],
            'timeline' => ['data' => ($filters['_all'] ?? false) ? $timeline : array_slice($timeline, ($page - 1) * 50, 50), 'current_page' => $page, 'last_page' => max(1, (int) ceil(count($timeline) / 50)), 'total' => count($timeline)]];
    }

    public function cut(int $account, User $actor, array $input): array
    {
        Data::assert(DB::table('commercial_accounts')->where('id', $account)->value('consignment_model') !== 'hybrid', 'Usa los cortes de consignación del POS.');
        app(CommercialAccess::class)->authorize($actor, $account, 'finance');
        $data = \Illuminate\Support\Facades\Validator::make($input, ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.app(OperationService::class)->today()], 'season' => ['nullable', 'string', 'max:255']])->validate();

        return DB::transaction(function () use ($account, $actor, $data) {
            app(CommercialAccess::class)->account($actor, $account, true);
            $existing = DB::table('commercial_cuts')->where('account_id', $account)->where('from_date', $data['from'])->where('to_date', $data['to'])->first();
            if ($existing) {
                return (array) $existing;
            }
            app(OperationService::class)->openDate($account, $data['from']);
            Data::assert(! DB::table('commercial_operations')->where('account_id', $account)->where('business_date', '<=', $data['to'])->where('status', 'pending')->exists(), 'Hay reportes pendientes de validar en el periodo.');
            Data::assert(! DB::table('commercial_operations')->where('account_id', $account)->where('business_date', '<=', $data['to'])->whereNotNull('confirmed_at')->where('pricing_status', '!=', 'valued')->exists(), 'Hay consignaciones pendientes de valoración.');
            // Season labels select existing cuts only when reading, never while creating one.
            $snapshot = $this->statement($account, $actor, ['from' => $data['from'], 'to' => $data['to'], '_all' => true]);
            $snapshot['operation_ids'] = DB::table('commercial_operations')->where('account_id', $account)->whereNotNull('confirmed_at')->whereBetween('business_date', [$data['from'], $data['to']])->orderBy('id')->pluck('id')->all();
            Data::assert($snapshot['reconciliation']['physical_matches'] && $snapshot['reconciliation']['financial_matches'] && $snapshot['open_incidents'] === 0, 'Existen diferencias físicas o incidencias sin resolver.');
            $id = Data::insert('commercial_cuts', ['account_id' => $account, 'from_date' => $data['from'], 'to_date' => $data['to'], 'season' => $data['season'] ?? null, 'snapshot' => $snapshot, 'created_by' => $actor->id]);
            app(AuditService::class)->record($actor->id, 'commercial_period_closed', 'commercial_account', $account, ['cut_id' => $id, 'from' => $data['from'], 'to' => $data['to']]);

            return (array) Data::get('commercial_cuts', $id);
        }, 3);
    }
}
