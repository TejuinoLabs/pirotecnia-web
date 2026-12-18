<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Immutable cuts reference recorded movements, never today's status as yesterday's balance. */
class EventOperationCutService
{
    private function scope(User $actor, ?int $location): string
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.view');
        if ($location) {
            app(WarehouseScope::class)->assert($actor, $location);
        }
        if (app(WarehouseScope::class)->restricted($actor)) {
            abort_unless($location, 422, 'Selecciona un almacén autorizado para consultar su corte.');
        }

        return $location ? 'warehouse:'.$location : 'all';
    }

    public function show(User $actor, string $day, ?int $location = null): array
    {
        $scope = $this->scope($actor, $location);
        $timezone = config('event_operations.timezone');
        $date = CarbonImmutable::parse($day, $timezone)->startOfDay();
        abort_if($date->gt(CarbonImmutable::now($timezone)->startOfDay()), 422, 'El corte no admite fechas futuras.');
        $saved = DB::table('event_operation_cuts')->where('day', $day)->where('timezone', $timezone)->where('scope_key', $scope)->first();
        if ($saved) {
            return ['cut' => MobileContract::dates(collect((array) $saved)->except('snapshot')->all()), 'snapshot' => InventoryData::json($saved->snapshot), 'immutable' => true];
        }
        $cutoff = min($date->endOfDay(), CarbonImmutable::now($timezone))->utc();

        return ['cut' => null, 'snapshot' => $this->project($day, $cutoff, $location), 'immutable' => false, 'allowed_actions' => ['freeze' => app(InventoryAccess::class)->allows($actor, 'inventory.return')]];
    }

    private function project(string $day, CarbonImmutable $cutoff, ?int $location): array
    {
        $timezone = config('event_operations.timezone');
        $date = CarbonImmutable::parse($day, $timezone)->startOfDay();
        $start = $date->setTimezone(config('app.timezone'))->toDateTimeString();
        $end = $cutoff->setTimezone(config('app.timezone'))->toDateTimeString();
        $query = DB::table('event_custody_movements as m')->join('event_dispatch_items as i', 'i.id', '=', 'm.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->join('products as p', 'p.id', '=', 'm.product_id')->where('m.occurred_at', '<=', $end)->where('m.created_at', '<=', $end)->when($location, fn ($q) => $q->where('d.warehouse_location_id', $location));
        $movements = $query->orderBy('m.id')->get(['m.*', 'd.event_id', 'p.name', 'p.unit']);
        $balances = [];
        $daily = [];
        $dayDetails = [];
        foreach (app(EventCustodyService::class)->legacyBalances(cutoff: $end, warehouse: $location) as $legacy) {
            $balances[$legacy['custodian_id'].':field:'.$legacy['dispatch_item_id']] = $legacy;
        }
        foreach ($movements as $move) {
            $amount = MobileContract::milli($move->quantity);
            foreach ([[$move->from_user_id, $move->from_stage, -1], [$move->to_user_id, $move->to_stage, 1]] as [$person, $stage, $direction]) {
                if (! $person || ! in_array($stage, ['field', 'transit'], true)) {
                    continue;
                }
                $key = $person.':'.$stage.':'.$move->dispatch_item_id;
                $balances[$key] ??= ['custodian_id' => (int) $person, 'stage' => $stage, 'dispatch_item_id' => $move->dispatch_item_id, 'product_id' => $move->product_id, 'name' => $move->name, 'unit' => $move->unit, 'event_id' => $move->event_id, 'departure_id' => $move->departure_id, 'amount' => 0];
                $balances[$key]['amount'] += $amount * $direction;
            }
            if ($move->occurred_at >= $start) {
                $key = $move->kind.':'.$move->product_id;
                $daily[$key] ??= ['kind' => $move->kind, 'product_id' => $move->product_id, 'name' => $move->name, 'unit' => $move->unit, 'amount' => 0, 'movement_ids' => []];
                $daily[$key]['amount'] += $amount;
                $daily[$key]['movement_ids'][] = $move->id;
                $dayDetails[] = MobileContract::dates(collect((array) $move)->except('snapshot')->all());
            }
        }
        $format = function ($row) {
            $row['quantity'] = MobileContract::quantity($row['amount']);
            unset($row['amount']);

            return $row;
        };
        $balances = collect($balances)->filter(fn ($r) => $r['amount'] > 0)->map($format)->values();
        $events = DB::table('events')->whereBetween('event_date', [$date->toDateTimeString(), $date->endOfDay()->toDateTimeString()])->where('created_at', '<=', $end)->when($location, fn ($q) => $q->where('inventory_location_id', $location))->orderBy('id')->get(['id', 'client_name', 'event_date']);
        $departures = DB::table('event_departures as d')->where('d.departed_at', '>=', $start)->where('d.departed_at', '<=', $end)->where('d.created_at', '<=', $end)->when($location, fn ($q) => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('event_departure_events as e')->join('events as v', 'v.id', '=', 'e.event_id')->whereColumn('e.departure_id', 'd.id')->where('v.inventory_location_id', $location)))->orderBy('d.id')->get(['d.id', 'd.folio', 'd.technician_id', 'd.departed_at']);
        $lastStates = DB::table('inventory_audits')->where('entity_type', 'event')->whereNotNull('new_values->_event_operation_state')->where('created_at', '<=', $end)->selectRaw('MAX(id) as id')->groupBy('entity_id');
        $states = DB::table('inventory_audits')->whereIn('id', $lastStates)->get(['entity_id', 'new_values'])->map(fn ($a) => InventoryData::json($a->new_values)['_event_operation_state'])->filter(fn ($s) => (! $location || (int) ($s['inventory_location_id'] ?? 0) === $location) && ($s['event_date'] ?? '') >= $date->toDateTimeString() && ($s['event_date'] ?? '') <= $date->endOfDay()->toDateTimeString())->keyBy('id');
        $completed = $states->filter(fn ($s) => ! empty($s['preparation_completed_at']) || (! array_key_exists('preparation_completed_at', $s) && $s['logistics_status'] === 'ready'))->keys();
        $unknown = $events->pluck('id')->diff($states->keys())->values();
        $events = $states->values();
        $incidents = DB::table('mobile_incidents')->whereNotNull('origin_type')->where('recorded_at', '<=', $end)->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>', $end))->when($location, fn ($q) => $q->whereIn('event_id', DB::table('events')->where('inventory_location_id', $location)->select('id')))->orderBy('id')->get(['id', 'event_id', 'origin_type', 'origin_id', 'category']);
        $tomorrow = DB::table('events')->whereBetween('event_date', [$date->addDay()->toDateTimeString(), $date->addDay()->endOfDay()->toDateTimeString()])->where('created_at', '<=', $end)->when($location, fn ($q) => $q->where('inventory_location_id', $location))->get(['id', 'client_name', 'event_date']);
        $kits = DB::table('event_kit_loans as l')->where('l.created_at', '<=', $end)->where(fn ($q) => $q->whereNull('l.closed_at')->orWhere('l.closed_at', '>', $end))->when($location, fn ($q) => $q->whereIn('l.kit_id', DB::table('event_kits')->where('warehouse_location_id', $location)->select('id')))->orderBy('l.id')->get(['l.id', 'l.kit_id', 'l.departure_id', 'l.snapshot', 'l.created_at'])->map(fn ($r) => MobileContract::dates(array_replace((array) $r, ['snapshot' => InventoryData::json($r->snapshot)])));
        $transfers = DB::table('event_custody_transfers as t')->where('t.created_at', '<=', $end)->where('t.expires_at', '>', $end)->where(fn ($q) => $q->whereNull('t.resolved_at')->orWhere('t.resolved_at', '>', $end))->when($location, fn ($q) => $q->whereIn('t.id', DB::table('event_custody_transfer_items as ti')->join('event_dispatch_items as di', 'di.id', '=', 'ti.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'di.event_dispatch_id')->where('d.warehouse_location_id', $location)->select('ti.transfer_id')))->orderBy('t.id')->get(['t.id', 't.folio', 't.sender_id', 't.recipient_id', 't.expires_at']);

        return ['day' => $day, 'timezone' => $timezone, 'cutoff_at' => MobileContract::utc($end), 'warehouse_location_id' => $location, 'kits_pending' => $kits, 'transfers_pending' => $transfers, 'metrics' => ['kits_pending' => $kits->count(), 'transfers_pending' => $transfers->count(), 'events' => $events->count(), 'prepared' => $completed->count(), 'events_without_state_history' => $unknown->count(), 'departures' => $departures->count(), 'technicians' => $departures->pluck('technician_id')->unique()->count(), 'field_lines' => $balances->where('stage', 'field')->count(), 'pending_intake_lines' => $balances->where('stage', 'transit')->count(), 'open_incidents' => $incidents->count(), 'tomorrow_events' => $tomorrow->count()], 'events' => $events, 'prepared_event_ids' => $completed, 'events_without_state_history' => $unknown, 'departures' => $departures, 'closing_balances' => $balances, 'daily_movements' => array_values(array_map($format, $daily)), 'movement_details' => $dayDetails, 'incidents' => $incidents, 'tomorrow_events' => $tomorrow, 'warnings' => ['Las cantidades se agrupan por artículo y unidad; no se suman unidades incompatibles.', 'Los históricos anteriores sin recibo explícito no se convierten en custodia ni en pérdidas. Los eventos sin copia histórica de estado se señalan para revisión; no se les atribuye el estado actual.']];
    }

    public function freeze(User $actor, array $data): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.return');
        $scope = $this->scope($actor, $data['warehouse_location_id'] ?? null);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-operations:cut', $data, function () use ($actor, $data, $scope) {
            $projection = $this->show($actor, $data['day'], $data['warehouse_location_id'] ?? null);
            if ($projection['immutable']) {
                return $projection;
            }
            $snapshot = $projection['snapshot'];
            $id = InventoryData::insert('event_operation_cuts', ['day' => $data['day'], 'timezone' => $snapshot['timezone'], 'scope_key' => $scope, 'warehouse_location_id' => $data['warehouse_location_id'] ?? null, 'created_by' => $actor->id, 'cutoff_at' => CarbonImmutable::parse($snapshot['cutoff_at'])->setTimezone(config('app.timezone'))->toDateTimeString(), 'fingerprint' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)), 'snapshot' => $snapshot]);
            app(AuditService::class)->record($actor->id, 'event_cut_frozen', 'event_operation_cut', $id, ['day' => $data['day'], 'scope' => $scope]);

            return $this->show($actor, $data['day'], $data['warehouse_location_id'] ?? null);
        }, conflictStatus: 409);
    }
}
