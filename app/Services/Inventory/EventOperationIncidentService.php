<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;

/** Extends the existing incident file; detection never determines employee liability. */
class EventOperationIncidentService
{
    public function report(User $actor, array $data): array
    {
        abort_unless(app(InventoryAccess::class)->allows($actor, 'mobile.incident') || app(InventoryAccess::class)->allows($actor, 'inventory.return'), 403);
        $departure = InventoryData::get('event_departures', $data['departure_id']);
        app(EventDepartureService::class)->authorize($actor, $departure);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-operation:incident', $data, function () use ($actor, $data, $departure) {
            $event = DB::table('event_departure_events')->where('departure_id', $departure->id)->orderBy('event_id')->value('event_id');
            if (! empty($data['dispatch_item_id'])) {
                $source = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('i.id', $data['dispatch_item_id'])->where('d.departure_id', $departure->id)->first(['d.event_id']);
                abort_unless($source, 404);
                $event = $source->event_id;
            }
            $id = $this->detect($event, 'departure', $departure->id, 'manual:'.$actor->id.':'.$data['request_id'], $data['category'], $data['description'], $actor->id, $actor->id, $data['dispatch_item_id'] ?? null);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    public function detect(int $event, string $origin, int $originId, string $key, string $category, string $description, int $actor, ?int $subject = null, ?int $item = null): int
    {
        $existing = DB::table('mobile_incidents')->where('deduplication_key', $key)->value('id');
        if ($existing) {
            return (int) $existing;
        }
        $id = InventoryData::insert('mobile_incidents', ['event_id' => $event, 'dispatch_item_id' => $item, 'origin_type' => $origin, 'origin_id' => $originId, 'deduplication_key' => $key, 'category' => $category, 'severity' => 'medium', 'description' => $description, 'created_by' => $actor, 'subject_user_id' => $subject, 'occurred_at' => now(), 'recorded_at' => now(), 'attachment_ids' => []]);
        app(AuditService::class)->record($actor, 'operation_incident_detected', 'mobile_incident', $id, ['origin_type' => $origin, 'origin_id' => $originId, 'responsibility' => 'undetermined']);

        return $id;
    }

    public function authorize(User $actor, object $incident): void
    {
        abort_unless($actor->status === 'active', 403);
        if (((int) $incident->subject_user_id === $actor->id || (int) $incident->created_by === $actor->id) && (app(InventoryAccess::class)->allows($actor, 'mobile.incident') || app(InventoryAccess::class)->allows($actor, 'inventory.return'))) {
            return;
        }
        abort_unless(app(InventoryAccess::class)->allowsEvent($actor, 'inventory.return', (int) $incident->event_id) || app(InventoryAccess::class)->allowsEvent($actor, 'events.supervise', (int) $incident->event_id), 403);
        app(WarehouseScope::class)->event($actor, $incident->event_id);
    }

    public function show(User $actor, int $id): array
    {
        $row = InventoryData::get('mobile_incidents', $id);
        $this->authorize($actor, $row);
        $result = MobileContract::dates((array) $row);
        $result['attachment_ids'] = InventoryData::json($row->attachment_ids);
        if ((int) $row->subject_user_id !== $actor->id && ! app(InventoryAccess::class)->allows($actor, 'inventory.adjust')) {
            unset($result['confirmed_cost_cents']);
        }
        $attachments = DB::table('mobile_attachments')->whereIn('id', InventoryData::json($row->attachment_ids))->where('entity_type', 'operation_incident')->where('entity_id', $id)->orderBy('id')->get(['id', 'mime_type', 'size', 'expires_at'])->map(fn ($a) => MobileContract::dates((array) $a) + ['download_path' => 'event-operation-control/incidents/'.$id.'/attachments/'.$a->id]);

        return ['incident' => $result, 'attachments' => $attachments, 'allowed_actions' => ['upload' => $row->workflow_stage !== 'closed' && (app(InventoryAccess::class)->allows($actor, 'mobile.attach') || app(InventoryAccess::class)->allows($actor, 'inventory.return')), 'review' => $row->workflow_stage !== 'closed' && (app(InventoryAccess::class)->allowsEvent($actor, 'inventory.adjust', (int) $row->event_id) || app(InventoryAccess::class)->allowsEvent($actor, 'events.supervise', (int) $row->event_id))], 'warning' => 'Un reporte o atraso no confirma responsabilidad. No genera descuentos de nómina.'];
    }

    private function query(User $actor, array $filters)
    {
        $warehouse = app(\App\Services\Authorization\EventAccess::class)->any($actor, 'inventory.return') || app(\App\Services\Authorization\EventAccess::class)->any($actor, 'events.supervise');
        abort_unless($warehouse || app(\App\Services\Authorization\EventAccess::class)->any($actor, 'mobile.incident'), 403);
        $q = DB::table('mobile_incidents as i')->whereNotNull('i.origin_type');
        if (! $warehouse || ! empty($filters['mine'])) {
            $q->where(fn ($q) => $q->where('i.subject_user_id', $actor->id)->orWhere('i.created_by', $actor->id));
        }
        if (! empty($filters['subject_user_id'])) {
            abort_unless($warehouse || (int) $filters['subject_user_id'] === $actor->id, 403);
            $q->where('i.subject_user_id', $filters['subject_user_id']);
        }
        if (! empty($filters['responsibility'])) {
            $q->where('i.responsibility', $filters['responsibility']);
        }
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            $a = app(\App\Services\Authorization\EventAccess::class);
            $q->where(fn ($q) => $q->whereIn('i.event_id', $a->ids($actor, 'inventory.return'))->orWhereIn('i.event_id', $a->ids($actor, 'events.supervise'))->orWhere(fn ($q) => $q->whereIn('i.event_id', $a->ids($actor, 'mobile.incident'))->where(fn ($q) => $q->where('i.created_by', $actor->id)->orWhere('i.subject_user_id', $actor->id))));
        } elseif (app(WarehouseScope::class)->restricted($actor)) {
            $q->whereIn('i.event_id', DB::table('events')->whereIn('inventory_location_id', app(WarehouseScope::class)->ids($actor))->select('id'));
        }
        if (! empty($filters['from'])) {
            $q->where('i.recorded_at', '>=', \Carbon\CarbonImmutable::parse($filters['from'], config('event_operations.timezone'))->setTimezone(config('app.timezone'))->toDateTimeString());
        }
        if (! empty($filters['to'])) {
            $q->where('i.recorded_at', '<=', \Carbon\CarbonImmutable::parse($filters['to'], config('event_operations.timezone'))->endOfDay()->setTimezone(config('app.timezone'))->toDateTimeString());
        }

        return $q;
    }

    public function page(User $actor, array $filters): array
    {
        $q = $this->query($actor, $filters);
        if (empty($filters['history'])) {
            $q->where('i.workflow_stage', '!=', 'closed');
        }
        $amounts = app(InventoryAccess::class)->allows($actor, 'inventory.adjust');

        return MobileContract::page($q->orderByDesc('i.id')->paginate(25), function ($i) use ($actor, $amounts) {
            $row = MobileContract::dates((array) $i);
            if (! $amounts && (int) $i->subject_user_id !== $actor->id) {
                unset($row['confirmed_cost_cents']);
            }

            return $row;
        });
    }

    public function file(User $actor, int $person, array $filters): array
    {
        User::findOrFail($person);
        abort_unless($actor->id === $person || app(InventoryAccess::class)->allows($actor, 'inventory.adjust'), 403);
        $q = $this->query($actor, array_replace($filters, ['subject_user_id' => $person]));
        $base = '/api/event-operation-control/incidents?'.http_build_query(array_replace($filters, ['subject_user_id' => $person, 'history' => 1]));
        $metrics = [];
        foreach (['reports' => null, 'pending' => 'undetermined', 'confirmed' => 'confirmed', 'dismissed' => 'none', 'record_errors' => 'record_error'] as $name => $decision) {
            $query = clone $q;
            if ($decision) {
                $query->where('responsibility', $decision);
            }
            $metrics[$name] = ['count' => $query->count(), 'detail_url' => $base.($decision ? '&responsibility='.$decision : '')];
        }
        $metrics['confirmed_value'] = ['cents' => (int) (clone $q)->where('responsibility', 'confirmed')->sum('confirmed_cost_cents'), 'detail_url' => $base.'&responsibility=confirmed'];
        $from = $filters['from'] ?? now(config('event_operations.timezone'))->startOfMonth()->toDateString();
        $to = $filters['to'] ?? now(config('event_operations.timezone'))->toDateString();
        $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
        $events = DB::table('events as e')->whereExists(fn ($q) => $q->selectRaw('1')->from('employee_event as a')->join('employees as p', 'p.id', '=', 'a.employee_id')->whereColumn('a.event_id', 'e.id')->where('p.user_id', $person))->whereBetween('e.event_date', [$from.' 00:00:00', $to.' 23:59:59'])->when($scope->restricted($actor), fn ($q) => $q->whereIn('e.inventory_location_id', $scope->ids($actor)))->orderByDesc('e.event_date')->get(['e.id', 'e.event_date', 'e.client_name', 'e.active_departure_id']);
        $departures = DB::table('event_departures as d')->where('d.technician_id', $person)->whereBetween('d.created_at', [\Carbon\CarbonImmutable::parse($from, config('event_operations.timezone'))->setTimezone(config('app.timezone')), \Carbon\CarbonImmutable::parse($to, config('event_operations.timezone'))->endOfDay()->setTimezone(config('app.timezone'))])->whereNotExists(fn ($q) => $q->selectRaw('1')->from('event_departure_events as j')->join('events as e', 'e.id', '=', 'j.event_id')->whereColumn('j.departure_id', 'd.id')->when($scope->restricted($actor), fn ($q) => $q->whereNotIn('e.inventory_location_id', $scope->ids($actor)), fn ($q) => $q->whereRaw('1 = 0')))->orderByDesc('d.id')->get(['d.id', 'd.folio', 'd.status', 'd.departed_at', 'd.return_due_at']);
        $returns = DB::table('event_collections as c')->where(fn ($q) => $q->where('c.custodian_id', $person)->orWhere('c.collector_id', $person))->whereBetween('c.collected_at', [\Carbon\CarbonImmutable::parse($from, config('event_operations.timezone'))->setTimezone(config('app.timezone')), \Carbon\CarbonImmutable::parse($to, config('event_operations.timezone'))->endOfDay()->setTimezone(config('app.timezone'))])->when($scope->restricted($actor), fn ($q) => $q->whereNotExists(fn ($q) => $q->selectRaw('1')->from('event_collection_items as ci')->join('event_dispatch_items as di', 'di.id', '=', 'ci.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'di.event_dispatch_id')->whereColumn('ci.collection_id', 'c.id')->whereNotIn('d.warehouse_location_id', $scope->ids($actor))))->orderByDesc('c.id')->get(['c.id', 'c.folio', 'c.status', 'c.collected_at', 'c.custodian_id', 'c.collector_id']);
        $custody = app(EventCustodyService::class)->show($actor, $person);
        $details = ['events' => $events, 'departures' => $departures, 'completed_returns' => $returns->where('status', 'received')->values(), 'pending_returns' => $returns->where('status', 'pending_intake')->values(), 'custody' => $custody['lines']];
        foreach ($details as $name => $rows) {
            $metrics[$name] = ['count' => count($rows), 'detail_key' => $name];
        }

        return ['person_id' => $person, 'period' => $filters, 'metrics' => $metrics, 'details' => $details, 'incidents' => $this->page($actor, array_replace($filters, ['subject_user_id' => $person, 'history' => 1])), 'warning' => 'Los reportes pendientes no se suman al valor confirmado ni generan cargos.'];
    }

    public function review(User $actor, int $id, array $data): array
    {
        $incident = InventoryData::get('mobile_incidents', $id);
        $adjust = app(InventoryAccess::class)->allowsEvent($actor, 'inventory.adjust', (int) $incident->event_id);
        $supervise = app(InventoryAccess::class)->allowsEvent($actor, 'events.supervise', (int) $incident->event_id);
        abort_unless($adjust || $supervise, 403);
        if (! $adjust) {
            abort_if(array_intersect(array_keys($data), ['confirmed_cost_cents', 'responsibility', 'subject_user_id', 'assigned_to']) || ! in_array($data['stage'], ['pending_review', 'investigation']), 403, 'La supervisión revisa; la determinación económica requiere otra facultad.');
        }
        $this->authorize($actor, $incident);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-incident:'.$id.':review', $data, function () use ($actor, $id, $data) {
            $row = InventoryData::get('mobile_incidents', $id, true);
            MobileContract::conflict((int) $row->version === (int) $data['expected_version'], 'Cambió la incidencia. Actualiza su expediente.', 'INCIDENT_VERSION_CONFLICT');
            $transitions = ['detected' => ['pending_review'], 'pending_review' => ['investigation'], 'investigation' => ['decision'], 'decision' => ['closed']];
            InventoryData::assert(in_array($data['stage'], $transitions[$row->workflow_stage] ?? [], true), 'Conserva el orden de revisión, investigación, decisión y cierre.');
            $values = ['workflow_stage' => $data['stage'], 'status' => $data['stage'] === 'closed' ? 'resolved' : 'in_review', 'review_notes' => $data['notes'], 'reviewed_by' => $actor->id, 'version' => $row->version + 1];
            if ($data['stage'] === 'decision') {
                InventoryData::assert(in_array($data['responsibility'] ?? '', ['confirmed', 'none', 'record_error'], true) && filled($data['corrective_action'] ?? null), 'Registra la determinación y la acción correctiva.');
                InventoryData::assert(($data['responsibility'] ?? '') !== 'confirmed' || $row->subject_user_id, 'Identifica a la persona relacionada mediante una revisión con evidencia antes de confirmar responsabilidad.');
                InventoryData::assert($data['responsibility'] !== 'confirmed' || count(InventoryData::json($row->attachment_ids)) > 0, 'Adjunta la evidencia privada que sustenta la determinación.');
                $values += ['responsibility' => $data['responsibility'], 'confirmed_cost_cents' => $data['responsibility'] === 'confirmed' ? ($data['confirmed_cost_cents'] ?? 0) : 0, 'corrective_action' => $data['corrective_action'], 'decision_at' => now()];
            }
            if ($data['stage'] === 'closed') {
                $values['closed_at'] = now();
            }
            if (! empty($data['assigned_to'])) {
                $values['assigned_to'] = $data['assigned_to'];
            }
            if ($data['stage'] === 'investigation' && array_key_exists('subject_user_id', $data)) {
                $values['subject_user_id'] = $data['subject_user_id'];
            }
            InventoryData::update('mobile_incidents', $id, $values);
            app(AuditService::class)->record($actor->id, 'operation_incident_reviewed', 'mobile_incident', $id, $data, (array) $row);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }
}
