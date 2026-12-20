<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A multi-event parent of the existing dispatches, never a second inventory ledger. */
class EventDepartureService
{
    public function authorize(User $actor, object $departure): void
    {
        abort_unless($actor->status === 'active', 403);
        $access = app(\App\Services\Authorization\EventAccess::class);
        if ((int) $departure->technician_id === $actor->id && $access->departure($actor, 'mobile.receive', (int) $departure->id)) {
            return;
        }
        abort_unless($access->departure($actor, 'events.preparation.view', (int) $departure->id) || $access->departure($actor, 'events.view', (int) $departure->id) || $access->departure($actor, 'events.supervise', (int) $departure->id), 403);
        foreach (DB::table('event_departure_events')->where('departure_id', $departure->id)->pluck('event_id') as $event) {
            app(WarehouseScope::class)->event($actor, $event);
        }
    }

    public function page(User $actor, array $filters): array
    {
        $warehouse = app(\App\Services\Authorization\EventAccess::class)->any($actor, 'events.preparation.view') || app(\App\Services\Authorization\EventAccess::class)->any($actor, 'events.supervise');
        abort_unless($warehouse || app(\App\Services\Authorization\EventAccess::class)->any($actor, 'mobile.receive'), 403);
        $query = DB::table('event_departures as d')->join('users as u', 'u.id', '=', 'd.technician_id')->select('d.*', 'u.name as technician_name');
        if (! $warehouse || ! empty($filters['mine'])) {
            $query->where('technician_id', $actor->id);
        }
        if (empty($filters['history'])) {
            $query->whereNotIn('d.status', ['closed', 'cancelled']);
        }
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            $access = app(\App\Services\Authorization\EventAccess::class);
            $allowed = DB::table('events')->where(fn ($q) => $q->whereIn('id', $access->ids($actor, 'events.preparation.view'))->orWhereIn('id', $access->ids($actor, 'events.supervise'))->orWhereIn('id', $access->ids($actor, 'mobile.receive')))->select('id');
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('event_departure_events as de')->whereColumn('de.departure_id', 'd.id')->whereNotIn('de.event_id', $allowed));
        } elseif ($warehouse && app(WarehouseScope::class)->restricted($actor)) {
            $ids = app(WarehouseScope::class)->ids($actor);
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('event_departure_events as de')->join('events as e', 'e.id', '=', 'de.event_id')->whereColumn('de.departure_id', 'd.id')->whereNotIn('e.inventory_location_id', $ids));
        }
        if (filled($filters['q'] ?? null)) {
            $query->where(fn ($q) => $q->where('d.folio', 'like', '%'.$filters['q'].'%')->orWhere('u.name', 'like', '%'.$filters['q'].'%'));
        }

        return $query->orderByDesc('d.id')->paginate(25)->withQueryString()->toArray();
    }

    public function create(User $actor, array $data): array
    {
        foreach ($data['event_ids'] as $eventId) {
            app(InventoryAccess::class)->authorizeEvent($actor, 'events.prepare', (int) $eventId);
        }

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-departure:create', $data, function () use ($actor, $data) {
            $tech = User::findOrFail($data['technician_id']);
            InventoryData::assert($tech->status === 'active' && collect($data['event_ids'])->every(fn ($event) => app(InventoryAccess::class)->allowsEvent($tech, 'mobile.receive', (int) $event)), 'El receptor necesita una cuenta técnica activa con permiso de recepción.');
            InventoryData::assert(count($data['event_ids']) === 1 || ! empty($data['compatibility_reviewed']), 'Revisa expresamente las horas y la compatibilidad antes de agrupar eventos.');
            $dates = DB::table('events')->whereIn('id', $data['event_ids'])->get(['planned_departure_at', 'expected_return_at']);
            $planned = $data['planned_at'] ?? $dates->whereNotNull('planned_departure_at')->min('planned_departure_at');
            $due = $data['return_due_at'] ?? ($dates->every(fn ($e) => $e->expected_return_at !== null) ? $dates->max('expected_return_at') : null);
            InventoryData::assert(! $planned || ! $due || $due >= $planned, 'El regreso previsto debe ser posterior a la salida prevista.');
            $id = InventoryData::insert('event_departures', ['folio' => 'SAL-'.now()->format('ymd').'-'.Str::upper(Str::random(8)), 'technician_id' => $tech->id, 'created_by' => $actor->id, 'planned_at' => $planned, 'return_due_at' => $due, 'notes' => $data['notes'] ?? null]);
            $this->attach($id, $actor, $data);
            $this->refreshLines($id, $actor);
            app(AuditService::class)->record($actor->id, 'departure_created', 'event_departure', $id, ['events' => $data['event_ids'], 'technician_id' => $tech->id, 'compatibility_reviewed' => (bool) ($data['compatibility_reviewed'] ?? false)]);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    private function attach(int $id, User $actor, array $data): void
    {
        $departure = InventoryData::get('event_departures', $id, true);
        foreach (collect($data['event_ids'])->sort()->values() as $eventId) {
            app(InventoryAccess::class)->authorizeEvent($actor, 'events.prepare', (int) $eventId);
            app(WarehouseScope::class)->event($actor, $eventId);
            $event = InventoryData::activeEvent($eventId);
            InventoryData::assert($event->logistics_status !== 'closed', 'La logística del evento ya está conciliada; consulta su historial.');
            MobileContract::conflict(isset($data['expected_versions'][$eventId]) && (int) $data['expected_versions'][$eventId] === (int) $event->preparation_version, 'El evento cambió. Actualiza la selección.', 'DEPARTURE_EVENT_CONFLICT');
            InventoryData::assert((int) $event->responsible_technician_id === (int) $departure->technician_id, 'Todos los eventos deben tener al mismo técnico responsable explícito.');
            InventoryData::assert(! $event->active_departure_id || (int) $event->active_departure_id === $id, 'El evento ya está vinculado a otra salida activa.');
            DB::table('event_departure_events')->updateOrInsert(['departure_id' => $id, 'event_id' => $eventId], ['source_version' => app(EventPreparationOperations::class)->version($event), 'created_at' => now(), 'updated_at' => now()]);
            InventoryData::update('events', $eventId, ['active_departure_id' => $id]);
        }
    }

    private function refreshLines(int $id, User $actor): void
    {
        $events = DB::table('event_departure_events')->where('departure_id', $id)->pluck('event_id');
        $items = DB::table('event_picking_items as i')->join('event_pickings as p', 'p.id', '=', 'i.event_picking_id')->join('requirement_allocations as a', 'a.id', '=', 'i.requirement_allocation_id')->join('event_requirements as r', 'r.id', '=', 'i.event_requirement_id')->join('products as s', 's.id', '=', 'i.product_id')
            ->whereIn('p.event_id', $events)->where('p.status', 'completed')->where('i.status', 'confirmed')->where('a.status', 'picked')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('event_dispatches as d')->whereColumn('d.picking_id', 'p.id')->where('d.status', '!=', 'cancelled'))
            ->get(['i.*', 'r.snapshot as requirement_snapshot', 'p.event_id', 'p.warehouse_location_id', 's.name', 's.sku', 's.unit', 's.is_returnable', 's.requires_document_review', 's.product_role_id', 's.tracks_individual_assets']);
        $existing = DB::table('event_departure_lines')->where('departure_id', $id)->get()->keyBy('allocation_id');
        foreach ($items as $item) {
            app(WarehouseScope::class)->assert($actor, (int) $item->warehouse_location_id);
            if ($existing->has($item->requirement_allocation_id)) {
                continue;
            }
            $source = InventoryData::json($item->requirement_snapshot);
            InventoryData::insert('event_departure_lines', ['departure_id' => $id, 'event_id' => $item->event_id, 'requirement_id' => $item->event_requirement_id, 'allocation_id' => $item->requirement_allocation_id, 'picking_item_id' => $item->id, 'product_id' => $item->product_id, 'quantity_prepared' => $item->quantity_picked, 'shared' => (int) ($source['shared_departure_id'] ?? 0) === $id,
                'snapshot' => ['name' => $item->name, 'sku' => $item->sku, 'unit' => $item->unit, 'is_returnable' => (bool) $item->is_returnable, 'requires_document_review' => (bool) $item->requires_document_review, 'product_role_id' => $item->product_role_id, 'tracks_individual_assets' => (bool) $item->tracks_individual_assets, 'warehouse_location_id' => $item->warehouse_location_id, 'kit_loan_id' => $source['kit_loan_id'] ?? null]]);
        }
        foreach (DB::table('event_departure_lines')->where('departure_id', $id)->where('is_active', true)->get() as $line) {
            $held = DB::table('requirement_allocations')->where('id', $line->allocation_id)->value('status');
            if (MobileContract::milli($line->quantity_released) < MobileContract::milli($line->quantity_prepared) && $held !== 'picked') {
                InventoryData::update('event_departure_lines', $line->id, ['is_active' => false, 'quantity_cancelled' => MobileContract::quantity(max(0, MobileContract::milli($line->quantity_prepared) - MobileContract::milli($line->quantity_released)))]);
                app(AuditService::class)->record($actor->id, 'departure_line_source_changed', 'event_departure_line', $line->id, ['source_status' => $held], (array) $line);
            }
        }
        if (DB::table('event_departures')->where('id', $id)->where('status', 'draft')->exists() && DB::table('event_departure_lines')->where('departure_id', $id)->where('is_active', true)->exists()) {
            InventoryData::update('event_departures', $id, ['status' => 'ready_for_delivery']);
        }
        foreach ($events as $event) {
            DB::table('event_departure_events')->where('departure_id', $id)->where('event_id', $event)->update(['source_version' => app(EventPreparationOperations::class)->version(InventoryData::get('events', $event)), 'updated_at' => now()]);
        }
    }

    public function show(User $actor, int $id): array
    {
        $departure = InventoryData::get('event_departures', $id);
        $this->authorize($actor, $departure);
        $events = DB::table('event_departure_events as de')->join('events as e', 'e.id', '=', 'de.event_id')->where('de.departure_id', $id)->orderBy('e.event_date')->get(['e.id', 'e.client_name', 'e.event_address', 'e.event_date', 'e.responsible_technician_id', 'de.source_version']);
        $lines = DB::table('event_departure_lines')->where('departure_id', $id)->orderBy('id')->get()->map(function ($line) {
            $row = (array) $line;
            $row['snapshot'] = InventoryData::json($line->snapshot);
            foreach (['quantity_prepared', 'quantity_released', 'quantity_cancelled'] as $field) {
                $row[$field] = MobileContract::quantity(MobileContract::milli($line->$field));
            }
            $row['is_active'] = (bool) $line->is_active;
            $row['shared'] = (bool) $line->shared;
            $row['quantity_pending_delivery'] = MobileContract::quantity(max(0, MobileContract::milli($line->quantity_prepared) - MobileContract::milli($line->quantity_released) - MobileContract::milli($line->quantity_cancelled)));

            return MobileContract::dates($row);
        });
        $handoffs = DB::table('event_departure_handoffs')->where('departure_id', $id)->orderBy('id')->get();
        $items = DB::table('event_departure_handoff_items')->whereIn('handoff_id', $handoffs->pluck('id'))->get()->groupBy('handoff_id');
        $handoffs = $handoffs->map(fn ($h) => MobileContract::dates((array) $h) + ['items' => ($items[$h->id] ?? collect())->map(function ($item) {
            $row = (array) $item;
            foreach (['quantity_delivered', 'quantity_received', 'quantity_released', 'quantity_cancelled'] as $field) {
                $row[$field] = $item->$field === null ? null : MobileContract::quantity(MobileContract::milli($item->$field));
            }
            $row['snapshot'] = InventoryData::json($item->snapshot);
            $row['received_asset_ids'] = InventoryData::json($item->received_asset_ids);

            return MobileContract::dates($row);
        })->all()]);
        $warehouse = app(\App\Services\Authorization\EventAccess::class)->departure($actor, 'events.prepare', $id);
        $own = (int) $departure->technician_id === $actor->id;
        $open = ! in_array($departure->status, ['closed', 'cancelled'], true);
        $can = fn ($permission) => app(\App\Services\Authorization\EventAccess::class)->departure($actor, $permission, $id);

        $kits = DB::table('event_kit_loans')->where('departure_id', $id)->orderBy('id')->pluck('id')->map(fn ($loan) => app(EventKitService::class)->loan($actor, $loan));

        return ['departure' => MobileContract::dates((array) $departure), 'events' => $events, 'lines' => $lines, 'handoffs' => $handoffs, 'kits' => $kits, 'timezone' => config('event_operations.timezone'),
            'allowed_actions' => ['report_incident' => $open && ($can('mobile.incident') || $can('inventory.return')), 'refresh' => $open && $warehouse, 'assign_kit' => $open && $warehouse && $can('events.preparation.kits') && ! $departure->departed_at, 'correct_delivery' => $open && $can('events.preparation.differences') && $can('inventory.dispatch') && ! $own, 'cancel_handoff' => $open && $warehouse, 'extend' => $open && $can('inventory.return'), 'close' => $open && $can('inventory.return'), 'release_pending' => $open && $warehouse, 'add_events' => $open && $warehouse, 'deliver' => $open && $can('events.preparation.deliver') && $can('inventory.dispatch') && ! $own, 'receive' => $open && $own && $can('events.sheet.review') && $can('mobile.receive'), 'issue_pass' => $open && $can('inventory.departure.issue'), 'release' => $open && $can('inventory.dispatch') && ! $own, 'cancel' => $warehouse && $departure->status !== 'in_field' && $open],
            'warnings' => array_values(array_filter([$departure->return_due_at ? null : 'Sin plazo de regreso. Regístralo para activar los avisos de recolección.', $lines->isEmpty() ? 'Los eventos aún no tienen surtidos verificados; abre su preparación.' : null, $events->contains(fn ($e) => (int) $e->responsible_technician_id !== (int) $departure->technician_id) ? 'Cambió un responsable. Revisa la salida antes de entregar.' : null]))];
    }

    public function mutate(User $actor, int $id, string $action, array $data): array
    {
        $departure = InventoryData::get('event_departures', $id);
        $this->authorize($actor, $departure);
        $permission = match ($action) {
            'receive' => 'mobile.receive','deliver','correct_delivery','release' => 'inventory.dispatch','issue_pass' => 'inventory.departure.issue', 'extend', 'close' => 'inventory.return', default => 'events.prepare'
        };
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->departure($actor, $permission, $id), 403);

        $cap = ['assign_kit' => 'kits', 'deliver' => 'deliver', 'correct_delivery' => 'differences', 'receive' => null][$action] ?? null;
        if ($cap) {
            abort_unless(app(\App\Services\Authorization\EventAccess::class)->departure($actor, 'events.preparation.'.$cap, $id), 403);
        }
        if ($action === 'receive') {
            abort_unless(app(\App\Services\Authorization\EventAccess::class)->departure($actor, 'events.sheet.review', $id), 403);
        }

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-departure:'.$id.':'.$action, $data, function () use ($actor, $id, $action, $data) {
            $departure = InventoryData::get('event_departures', $id, true);
            MobileContract::conflict((int) $departure->version === (int) $data['expected_version'], 'La salida cambió. Actualiza para comparar; tu captura se conserva.', 'DEPARTURE_VERSION_CONFLICT');
            InventoryData::assert(! in_array($departure->status, ['closed', 'cancelled'], true), 'La salida está cerrada o cancelada.');
            if ($action === 'refresh') {
                $this->refreshLines($id, $actor);
            } elseif ($action === 'add_events') {
                InventoryData::assert(! empty($data['compatibility_reviewed']), 'Confirma la compatibilidad de horarios antes de agregar eventos.');
                $this->attach($id, $actor, $data);
                $this->refreshLines($id, $actor);
            } elseif ($action === 'assign_kit') {
                app(EventKitService::class)->assign($actor, $departure, $data);
                $this->refreshLines($id, $actor);
            } elseif (in_array($action, ['extend', 'release_pending', 'close'], true)) {
                app(EventDepartureResolutionService::class)->apply($actor, $departure, $action, $data);
            } elseif ($action === 'cancel') {
                InventoryData::assert(! DB::table('event_dispatches')->where('departure_id', $id)->whereIn('status', ['confirmed', 'received', 'closed'])->exists(), 'La salida tiene entregas físicas; conserva la custodia y registra su recuperación.');
                InventoryData::assert(filled($data['notes'] ?? null), 'Explica el motivo de cancelación.');
                foreach (DB::table('event_departure_lines')->where('departure_id', $id)->where('is_active', true)->get() as $line) {
                    $allocation = InventoryData::get('requirement_allocations', $line->allocation_id, true);
                    if (in_array($allocation->status, ['reserved', 'picked'], true)) {
                        app(InventorySupplyService::class)->release($allocation, (float) $allocation->quantity, $actor->id, $data['notes']);
                    }
                }
                foreach (DB::table('event_kit_loan_items as i')->join('event_kit_loans as l', 'l.id', '=', 'i.loan_id')->where('l.departure_id', $id)->whereNotNull('i.requirement_id')->get(['i.requirement_id']) as $component) {
                    $requirement = InventoryData::get('event_requirements', $component->requirement_id, true);
                    if (! in_array($requirement->status, ['cancelled', 'closed'], true)) {
                        app(EventRequirementService::class)->changeQuantity($requirement->event_id, $requirement->id, 0, $actor->id, 'Cancelación de salida: '.$data['notes']);
                    }
                }
                DB::table('event_departure_handoffs')->where('departure_id', $id)->where('status', '!=', 'released')->update(['status' => 'cancelled', 'updated_at' => now()]);
                DB::table('inventory_assets')->whereIn('handoff_item_hold_id', DB::table('event_departure_handoff_items as i')->join('event_departure_handoffs as h', 'h.id', '=', 'i.handoff_id')->where('h.departure_id', $id)->select('i.id'))->update(['handoff_item_hold_id' => null, 'updated_at' => now()]);
                DB::table('events')->where('active_departure_id', $id)->update(['active_departure_id' => null, 'updated_at' => now()]);
                InventoryData::update('event_departures', $id, ['status' => 'cancelled']);
                DB::table('event_departure_passes')->where('departure_id', $id)->whereNull('revoked_at')->update(['revoked_by' => $actor->id, 'revoked_at' => now(), 'revocation_reason' => $data['notes'], 'updated_at' => now()]);
            } else {
                app(EventHandoffService::class)->apply($departure, $action, $data, $actor);
            }
            $noticeEvent = (int) DB::table('event_departure_events')->where('departure_id', $id)->orderBy('event_id')->value('event_id');
            if ($noticeEvent && in_array($action, ['deliver', 'correct_delivery', 'release', 'extend'], true)) {
                app(\App\Services\Mobile\MobileNotificationService::class)->eventOperation(\App\Models\User::findOrFail($departure->technician_id), \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'departure:'.$id.':'.$departure->version.':'.$action)->toString(), 'Cambio en tu salida '.$departure->folio, $noticeEvent, in_array($action, ['deliver', 'correct_delivery']) ? 'events/'.$noticeEvent.'/technician-sheet' : 'event-departures/'.$id);
            }
            DB::table('event_departures')->where('id', $id)->increment('version');
            app(AuditService::class)->record($actor->id, 'departure_'.$action, 'event_departure', $id, collect($data)->except(['request_id', 'expected_version'])->all(), ['status' => $departure->status, 'version' => $departure->version]);
            foreach (DB::table('event_departure_events')->where('departure_id', $id)->pluck('event_id') as $eventId) {
                app(AuditService::class)->record($actor->id, 'departure_event_state', 'event', $eventId, ['departure_id' => $id, 'action' => $action]);
            }

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }
}
