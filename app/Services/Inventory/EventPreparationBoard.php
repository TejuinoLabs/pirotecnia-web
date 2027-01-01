<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\EventResourceAccess;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Date, scope and pagination are shared by web, warehouse mobile and printable consolidation. */
class EventPreparationBoard
{
    private function query(User $actor, array $input): array
    {
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($actor, 'events.preparation.view'), 403);
        $f = Validator::make($input, ['period' => ['sometimes', 'in:yesterday,today,tomorrow,week,custom,backlog'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'q' => ['nullable', 'string', 'max:150'], 'state' => ['nullable', 'in:pending,preparing,ready,dispatched,in_operation,awaiting_return,closed,shortages,delivery_pending,differences'], 'technician_id' => ['nullable', 'integer', 'exists:users,id'], 'unassigned' => ['sometimes', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'in:15,25,50']])->validate();
        $tz = config('event_operations.timezone');
        $day = CarbonImmutable::now($tz)->startOfDay();
        [$from, $to] = match ($f['period'] ?? (isset($f['from']) ? 'custom' : 'today')) {
            'backlog' => [CarbonImmutable::parse('1900-01-01', $tz), $day->subDay()],
            'yesterday' => [$day->subDay(), $day->subDay()], 'tomorrow' => [$day->addDay(), $day->addDay()],
            'week' => [$day->startOfWeek(), $day->endOfWeek()],
            'custom' => [CarbonImmutable::parse($f['from'] ?? $day->toDateString(), $tz), CarbonImmutable::parse($f['to'] ?? $f['from'] ?? $day->toDateString(), $tz)],
            default => [$day, $day],
        };
        abort_unless($to >= $from && (($f['period'] ?? '') === 'backlog' || $from->diffInDays($to) <= 31), 422, 'Consulta un rango de hasta 31 días.');
        $f['from'] = $from->toDateString();
        $f['to'] = $to->toDateString();
        $query = DB::table('events')->whereNotIn('status', ['draft', 'quote', 'quotation', 'cancelled'])
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('event_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
                    ->orWhere(fn ($legacy) => $legacy->whereNull('event_date')->whereBetween('date', [$from->toDateString(), $to->toDateString()]));
            });
        if (($f['state'] ?? '') !== 'closed') {
            $query->where('logistics_status', '!=', 'closed');
        }
        $scope = app(WarehouseScope::class);
        app(\App\Services\Authorization\EventAccess::class)->filter($actor, $query, 'events.preparation.view');
        if (! app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) && $scope->restricted($actor)) {
            $ids = $scope->ids($actor);
            $default = (int) DB::table('inventory_locations')->where('active', true)->where('type', 'warehouse')->min('id');
            $query->where(fn ($q) => $q->whereIn('inventory_location_id', $ids)->when(in_array($default, $ids, true), fn ($q) => $q->orWhereNull('inventory_location_id'))->orWhere(fn ($q) => $q->whereNull('inventory_location_id')->whereIn('id', DB::table('requirement_allocations as a')->join('event_requirements as r', 'r.id', '=', 'a.event_requirement_id')->whereIn('a.warehouse_location_id', $ids)->select('r.event_id'))));
        }
        if (! empty($f['unassigned'])) {
            $query->whereNull('responsible_technician_id');
        }
        if (! empty($f['technician_id'])) {
            $query->where('responsible_technician_id', $f['technician_id']);
        }
        if (filled($f['q'] ?? null)) {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']).'%';
            $query->where(fn ($q) => $q->where('client_name', 'like', $term)->orWhere('event_address', 'like', $term)->orWhere('id', $f['q'])->orWhereIn('responsible_technician_id', DB::table('users')->where('name', 'like', $term)->select('id')));
        }

        return [$query, $f];
    }

    private function shortages($query): void
    {
        $quantity = app(EventRealPreparation::class)->available() ? 'COALESCE(a.requirement_quantity,a.quantity)' : 'a.quantity';
        $query->whereExists(fn ($q) => $q->selectRaw('1')->from('event_requirements as r')->whereColumn('r.event_id', 'events.id')->whereNotIn('r.status', ['cancelled', 'closed'])->whereRaw("r.quantity_required > COALESCE((SELECT SUM({$quantity}) FROM requirement_allocations a WHERE a.event_requirement_id = r.id AND a.status IN ('reserved','picked','dispatched','returned','consumed')),0)"));
    }

    public function page(User $actor, array $input): array
    {
        [$query, $filters] = $this->query($actor, $input);
        $summary = ['events' => (clone $query)->count(), 'pending' => (clone $query)->whereIn('logistics_status', ['pending', 'reserved'])->count(),
            'preparing' => (clone $query)->where('logistics_status', 'preparing')->count(), 'ready' => (clone $query)->where('logistics_status', 'ready')->count(),
            'unassigned' => (clone $query)->whereNull('responsible_technician_id')->count()];
        $missing = clone $query;
        $this->shortages($missing);
        $summary['shortages'] = $missing->count();
        $differenceIds = DB::table('event_departure_handoff_items as hi')->join('event_departure_lines as dl', 'dl.id', '=', 'hi.line_id')->join('event_departure_handoffs as hh', 'hh.id', '=', 'hi.handoff_id')->where('hh.status', '!=', 'cancelled')->whereNotNull('hi.quantity_received')->where(fn ($q) => $q->whereColumn('hi.quantity_received', '!=', 'hi.quantity_delivered')->orWhereColumn('hi.condition', '!=', 'hi.delivered_condition'))->select('dl.event_id');
        $summary['delivery_pending'] = (clone $query)->where('logistics_status', 'ready')->count();
        $summary['differences'] = (clone $query)->whereIn('events.id', clone $differenceIds)->count();
        if (($filters['state'] ?? '') === 'differences') {
            $query->whereIn('events.id', $differenceIds);
        } elseif (($filters['state'] ?? '') === 'delivery_pending') {
            $query->where('logistics_status', 'ready');
        } elseif (($filters['state'] ?? '') === 'shortages') {
            $this->shortages($query);
        } elseif (($filters['state'] ?? '') === 'pending') {
            $query->whereIn('logistics_status', ['pending', 'reserved']);
        } elseif (! empty($filters['state'])) {
            $query->where('logistics_status', $filters['state']);
        }
        $page = $query->orderByRaw('CASE WHEN planned_departure_at IS NULL THEN 1 ELSE 0 END')->orderBy('planned_departure_at')->orderBy('event_date')->orderBy('id')->paginate((int) ($filters['per_page'] ?? 25))->withQueryString();
        $ids = $page->pluck('id')->all();
        $physical = app(EventPhysicalPreparation::class)->summaries($ids);
        $actual = app(EventRealPreparation::class)->summaries($ids);
        $supplies = app(InventorySupplyService::class)->events($ids, false, false);
        $names = DB::table('users')->whereIn('id', $page->pluck('responsible_technician_id')->filter())->pluck('name', 'id');
        $types = DB::table('event_types')->whereIn('id', $page->pluck('event_type_id')->filter())->pluck('name', 'id');
        $page->through(function ($event) use ($physical, $actual, $supplies, $names, $types) {
            $row = app(EventResourceAccess::class)->operational($event);
            $row['physical_preparation'] = $actual[$event->id] ?? $physical[$event->id];
            $row['actual_preparation'] = $actual[$event->id] ?? null;
            $row['inventory_supply'] = $supplies[$event->id];
            $row['event_type'] = $types[$event->event_type_id] ?? 'Sin tipo';
            $row['version'] = (int) $event->preparation_version;
            $row['active_departure_id'] = $event->active_departure_id;
            $row['responsible_id'] = $event->responsible_technician_id;
            $row['responsible_name'] = $names[$event->responsible_technician_id] ?? 'Sin responsable';
            $row['planned_departure_at'] = MobileContract::utc($event->planned_departure_at);
            $row['starts_at'] = MobileContract::utc($event->event_date, config('mobile.event_timezone'));
            $row['next_action'] = $physical[$event->id]['ready'] ? 'Continuar' : 'Preparar';
            if ($event->logistics_status === 'ready') {
                $row['next_action'] = 'Entregar';
            }
            $row['preparation_url'] = route('events.preparation', $event->id);
            $row['warnings'] = array_values(array_filter([$event->responsible_technician_id ? null : 'Sin responsable', $event->planned_departure_at ? null : 'Sin hora de salida']));

            return $row;
        });

        return $page->toArray() + ['summary' => $summary, 'filters' => $filters, 'allowed_actions' => ['create_departure' => app(\App\Services\Authorization\EventAccess::class)->any($actor, 'events.prepare')], 'timezone' => config('event_operations.timezone'), 'summary_note' => 'Los indicadores cuentan eventos del rango. Los faltantes pueden coincidir con cualquier estado.'];
    }

    public function consolidated(User $actor, array $input): array
    {
        [$query, $filters] = $this->query($actor, $input);
        abort_if((clone $query)->count() > 500, 422, 'Reduce el rango para imprimir hasta 500 eventos.');
        $events = $query->orderBy('id')->get();
        $supplies = app(InventorySupplyService::class)->events($events->pluck('id')->all(), false, false);
        $rows = [];
        foreach ($supplies as $event) {
            foreach ($event['requirements'] as $line) {
                if ($line['requires_validation'] ?? false) {
                    continue;
                }
                $key = ($line['product_id'] ?? 'requirement-'.$line['requirement_id']).':'.$line['unit'];
                $rows[$key] ??= ['product_id' => $line['product_id'], 'name' => $line['name'], 'unit' => $line['unit'], 'required' => 0, 'reserved' => 0, 'missing' => 0, 'events' => []];
                foreach (['required', 'reserved', 'missing'] as $field) {
                    $rows[$key][$field] += MobileContract::milli($line[$field]);
                }
                $rows[$key]['events'][$event['event_id']] = ['id' => $event['event_id'], 'url' => route('events.preparation', $event['event_id'])];
            }
        }
        $products = \App\Models\Product::whereIn('id', array_filter(array_column($rows, 'product_id')))->get()->keyBy('id');
        $context = app(InventoryAvailabilityService::class)->context(productIds: $products->keys());
        foreach ($rows as &$row) {
            foreach (['required', 'reserved', 'missing'] as $field) {
                $row[$field] = MobileContract::quantity($row[$field]);
            }
            $row['events'] = array_values($row['events']);
            $p = $products[$row['product_id']] ?? null;
            $row['availability'] = $p ? app(InventoryAvailabilityService::class)->stock($p, demandProjection: [], context: $context) : null;
        }

        return ['commercial_requirements' => app(EventRealPreparationReport::class)->commercial($events->pluck('id')->all()), 'actual_products' => app(EventRealPreparationReport::class)->rows($events->pluck('id')->all()), 'data' => array_values($rows), 'filters' => $filters, 'timezone' => config('event_operations.timezone'), 'warning' => 'Disponibilidad actual. Los regresos previstos no liberan inventario; revisa los intervalos antes de compartir equipo.'];
    }
}
