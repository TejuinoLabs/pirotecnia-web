<?php

namespace App\Services\Events;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\EventDepartureService;
use App\Services\Inventory\EventPhysicalPreparation;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Mobile\MobileAttachmentService;
use App\Services\Mobile\MobileContract;
use App\Services\Mobile\MobileNotificationService;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** One read model of preparation and independent handoffs; no second checklist or stock balance. */
class EventTechnicianSheet
{
    public function authorize(User $actor, int $eventId): object
    {
        $event = InventoryData::get('events', $eventId);
        abort_unless($actor->status === 'active', 403);
        $warehouse = app(InventoryAccess::class)->allowsEvent($actor, 'events.preparation.view', $eventId) || (app(InventoryAccess::class)->allowsEvent($actor, 'events.view', $eventId) && ! app(InventoryAccess::class)->allowsEvent($actor, 'events.prepare', $eventId));
        $assigned = app(InventoryAccess::class)->allowsEvent($actor, 'events.view_assigned', $eventId) && DB::query()->fromSub(app(\App\Services\Mobile\TechnicianEventService::class)->assignedIds($actor->id), 'a')->where('event_id', $eventId)->exists();
        abort_unless($warehouse || $assigned || app(InventoryAccess::class)->allowsEvent($actor, 'events.supervise', $eventId), 403);
        app(WarehouseScope::class)->event($actor, $eventId);

        return $event;
    }

    public function physicalRevision(array $rows): string
    {
        return hash('sha256', json_encode(collect($rows)->map(fn ($r) => collect($r)->only(['id', 'record_revision', 'expected_fingerprint', 'prepared_quantity', 'notes', 'selected_asset_ids'])->all())->values()->all(), JSON_THROW_ON_ERROR));
    }

    public function show(User $actor, int $eventId): array
    {
        $event = $this->authorize($actor, $eventId);
        $physical = app(EventPhysicalPreparation::class)->show($eventId);
        $preparationFiles = app(MobileAttachmentService::class)->operationFilesFor('preparation', array_filter(array_column($physical['requirements'], 'record_id')), fn ($id) => 'events/'.$eventId.'/technician-sheet/preparation/'.$id);
        foreach ($physical['requirements'] as &$row) {
            $row['attachments'] = $preparationFiles[$row['record_id']] ?? [];
        }unset($row);
        $preparation = DB::table('event_preparations')->where('event_id', $eventId)->first();
        $sealed = $preparation?->sealed_revision && hash_equals($preparation->sealed_revision, $this->physicalRevision($physical['requirements']));
        $can = fn ($permission) => app(InventoryAccess::class)->allowsEvent($actor, $permission, $eventId);
        $warehouse = $can('events.preparation.view') || $can('events.view');
        $parent = $event->active_departure_id && ($warehouse || (int) $event->responsible_technician_id === $actor->id) ? app(EventDepartureService::class)->show($actor, $event->active_departure_id) : null;
        $lines = collect($parent['lines'] ?? [])->keyBy('id');
        $handoffFiles = app(MobileAttachmentService::class)->operationFilesFor('handoff_item', collect($parent['handoffs'] ?? [])->flatMap(fn ($h) => array_column($h['items'], 'id'))->all(), fn ($id) => 'events/'.$eventId.'/technician-sheet/handoff-items/'.$id);
        $deliveries = [];
        $rows = collect($physical['requirements'])->keyBy('id');
        $receiptTotal = 0;
        $reviewed = 0;
        $differences = 0;
        $pending = 0;
        $reReview = false;
        foreach ($parent['handoffs'] ?? [] as $handoff) {
            if ($handoff['status'] === 'cancelled') {
                continue;
            }
            $items = [];
            foreach ($handoff['items'] as $item) {
                $line = $lines[$item['line_id']] ?? null;
                if (! $line || ((int) $line['event_id'] !== $eventId && ! $line['shared'])) {
                    continue;
                }
                $receiptTotal++;
                $source = $rows[$line['requirement_id']] ?? null;
                $sourceChanged = $source && ($source['needs_review'] || ($item['preparation_revision'] !== null && (int) $source['record_revision'] !== (int) $item['preparation_revision']));
                $valid = ! $sourceChanged && $item['quantity_received'] !== null && (int) $item['verified_revision'] === (int) $item['delivered_revision'];
                $quantityDifference = $item['quantity_received'] === null ? null : MobileContract::quantity(abs(MobileContract::milli($item['quantity_delivered']) - MobileContract::milli($item['quantity_received'])));
                $mismatch = $valid && ($quantityDifference !== '0.000' || $item['condition'] !== $item['delivered_condition']);
                if ($valid) {
                    $reviewed++;
                } else {
                    $pending++;
                }
                if ($mismatch) {
                    $differences++;
                }
                if ($sourceChanged || (! $valid && (int) $item['delivered_revision'] > 1)) {
                    $reReview = true;
                }
                $items[] = $item + ['requirement_id' => $line['requirement_id'], 'event_id' => $line['event_id'], 'shared' => (bool) $line['shared'], 'difference' => $quantityDifference, 'review_current' => $valid, 'has_difference' => $mismatch, 'can_review' => ! $sourceChanged && (int) $event->responsible_technician_id === $actor->id && $can('events.sheet.review') && (int) ($preparation?->sealed_by ?? 0) !== $actor->id && $item['quantity_released'] === '0.000' && ! in_array($handoff['status'], ['released', 'cancelled']), 'attachments' => $handoffFiles[$item['id']] ?? []];
            }
            if ($items) {
                $deliveries[] = ['id' => $handoff['id'], 'folio' => $handoff['folio'], 'status' => $handoff['status'], 'version' => $handoff['version'], 'delivered_by' => $handoff['delivered_by'], 'delivered_at' => $handoff['delivered_at'], 'received_by' => $handoff['received_by'], 'received_at' => $handoff['received_at'], 'items' => $items];
            }
        }
        $undelivered = 0;
        foreach ($parent['lines'] ?? [] as $line) {
            if (! $line['is_active'] || ((int) $line['event_id'] !== $eventId && ! $line['shared'])) {
                continue;
            }$sent = 0;
            foreach ($parent['handoffs'] as $h) {
                if ($h['status'] === 'cancelled') {
                    continue;
                }foreach ($h['items'] as $i) {
                    if ($i['line_id'] === $line['id']) {
                        $sent += MobileContract::milli($i['quantity_delivered']) - MobileContract::milli($i['quantity_cancelled']);
                    }
                }
            }if ($sent < MobileContract::milli($line['quantity_prepared']) - MobileContract::milli($line['quantity_cancelled'])) {
                $undelivered++;
            }
        }
        $state = match (true) {
            $reReview => 'requires_review',$differences > 0 => 'differences',$receiptTotal > 0 && $reviewed === $receiptTotal && $sealed && $undelivered === 0 => 'validated',$reviewed > 0 => 'reviewing',(bool) $sealed => 'pending_review',$physical['summary']['ready'] === $physical['summary']['total'] && $physical['summary']['total'] > 0 => 'prepared',collect($physical['requirements'])->contains(fn ($r) => $r['record_revision'] > 0) => 'preparing',default => 'pending_preparation'
        };
        $warehouse = $can('events.preparation.view');

        $actual = app(\App\Services\Inventory\EventRealPreparation::class);
        $real = $actual->available() ? $actual->project($eventId) : null;
        if ($real) {
            unset($real['ledger_version']);
            if ($actual->usesManual($eventId)) {
                $physical['summary'] = $real['summary'];
                $sealed = $preparation?->completed_at && $real['summary']['pending'] === 0;
                $state = $differences > 0 ? 'differences' : ($receiptTotal > 0 && $reviewed === $receiptTotal && $sealed && $undelivered === 0 ? 'validated' : ($reviewed > 0 ? 'reviewing' : ($sealed ? 'pending_review' : 'preparing')));
            }
        }

        return ['actual_preparation' => $real, 'event' => collect($physical['event'])->only(['id', 'client_name', 'event_address', 'event_date', 'status', 'logistics_status', 'active_departure_id'])->all(), 'sheet' => ['folio' => 'HT-'.$eventId, 'status' => $state, 'version' => hash('sha256', json_encode([$physical['operations']['version'], $preparation?->sealed_revision, $parent['departure']['version'] ?? null, array_column($physical['requirements'], 'evidence_version'), collect($deliveries)->flatMap(fn ($h) => array_column($h['items'], 'evidence_version'))->all()], JSON_THROW_ON_ERROR)), 'updated_at' => MobileContract::utc($event->updated_at), 'warehouse_review' => ['sealed' => (bool) $sealed, 'captured_by' => $preparation?->sealed_by, 'captured_at' => MobileContract::utc($preparation?->sealed_at), 'revision' => $preparation?->sealed_revision], 'technician_id' => $event->responsible_technician_id, 'technician_name' => $physical['operations']['responsible_name'], 'warehouse_progress' => $physical['summary'], 'technician_progress' => ['total' => $receiptTotal, 'reviewed' => $reviewed, 'pending' => $pending, 'differences' => $differences, 'undelivered_lines' => $undelivered]], 'requirements' => $physical['requirements'], 'handoffs' => $deliveries, 'departure' => $parent['departure'] ?? null, 'kits' => $parent['kits'] ?? [], 'collection_summary' => $can('events.financial.manage') || ((int) $event->responsible_technician_id === $actor->id && $can('events.view_assigned')) ? app(EventCollectionSummary::class)->forEvent(\App\Models\Event::findOrFail($eventId)) : null, 'allowed_actions' => ['upload' => $can('events.preparation.edit') || $can('events.sheet.review'), 'prepare' => $warehouse && $can('events.preparation.edit') && $physical['mutable'], 'review' => collect($deliveries)->contains(fn ($h) => collect($h['items'])->contains('can_review', true)), 'correct' => $can('events.preparation.differences') && $warehouse, 'history' => $can('events.preparation.history') || ((int) $event->responsible_technician_id === $actor->id && $can('events.sheet.view')), 'generate' => $can('events.preparation.documents') || ((int) $event->responsible_technician_id === $actor->id && $can('events.sheet.view'))], 'warnings' => array_values(array_filter([$undelivered ? 'Hay partidas preparadas pendientes de entrega.' : null, ! $receiptTotal ? 'Almacén debe registrar una entrega antes de confirmar cantidades recibidas.' : null, ! $sealed ? 'El primer llenado todavía no tiene una revisión final vigente.' : null]))];
    }

    public function history(User $actor, int $eventId): array
    {
        $this->authorize($actor, $eventId);
        abort_unless(app(InventoryAccess::class)->allowsEvent($actor, 'events.preparation.history', $eventId) || (int) InventoryData::get('events', $eventId)->responsible_technician_id === $actor->id, 403);
        $requirements = DB::table('event_requirements')->where('event_id', $eventId)->pluck('id');
        $items = DB::table('event_departure_handoff_items as i')->join('event_departure_lines as l', 'l.id', '=', 'i.line_id')->where('l.event_id', $eventId)->pluck('i.id');
        $query = DB::table('inventory_audits')->where(fn ($q) => $q->where(fn ($q) => $q->where('entity_type', 'event_requirement')->whereIn('entity_id', $requirements))->orWhere(fn ($q) => $q->where('entity_type', 'handoff_item')->whereIn('entity_id', $items))->orWhere(fn ($q) => $q->where('entity_type', 'event')->where('entity_id', $eventId)->where('action', 'like', 'event_preparation_%')))->orderByDesc('id');

        return MobileContract::page($query->paginate(25, ['id', 'actor_id', 'action', 'entity_type', 'entity_id', 'old_values', 'new_values', 'created_at']), fn ($r) => MobileContract::dates(array_replace((array) $r, ['old_values' => InventoryData::json($r->old_values), 'new_values' => InventoryData::json($r->new_values)])));
    }

    public function notify(int $eventId, string $action, int $version, ?int $recipient = null): void
    {
        $event = InventoryData::get('events', $eventId);
        $recipient ??= $event->responsible_technician_id;
        $user = $recipient ? User::where('status', 'active')->find($recipient) : null;
        if (! $user) {
            return;
        }
        app(MobileNotificationService::class)->eventOperation($user, Uuid::uuid5(Uuid::NAMESPACE_URL, 'sheet:'.$eventId.':'.$action.':'.$version.':'.$recipient)->toString(), ['assigned' => 'Preparación asignada', 'finalized' => 'Primer llenado finalizado', 'receive' => 'Recepción revisada', 'differences' => 'Diferencias por revisar', 'corrected' => 'Se requiere nueva revisión', 'changed' => 'Cambió una partida de la hoja'][$action] ?? 'Actualización de hoja digital', $eventId, 'events/'.$eventId.'/technician-sheet');
    }

    public function invalidate(int $eventId, int $requirementId, User $actor, ?string $reason): void
    {
        $items = DB::table('event_departure_handoff_items as i')->join('event_departure_lines as l', 'l.id', '=', 'i.line_id')->join('event_departure_handoffs as h', 'h.id', '=', 'i.handoff_id')->where('l.requirement_id', $requirementId)->whereNotNull('i.quantity_received')->where('i.quantity_released', 0)->whereNotIn('h.status', ['cancelled', 'released'])->get(['i.*', 'h.departure_id']);
        foreach ($items as $item) {
            InventoryData::assert(filled($reason), 'Explica el motivo del cambio de una partida ya revisada.');
            $changes = ['quantity_received' => null, 'verified_revision' => null, 'delivered_revision' => $item->delivered_revision + 1, 'preparation_revision' => DB::table('event_physical_preparation_items')->where('event_requirement_id', $requirementId)->value('revision')];
            InventoryData::update('event_departure_handoff_items', $item->id, $changes);
            InventoryData::update('event_departure_handoffs', $item->handoff_id, ['status' => 'pending_confirmation', 'pass_id' => null]);
            DB::table('event_departure_passes')->where('handoff_id', $item->handoff_id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by' => $actor->id, 'revocation_reason' => $reason, 'updated_at' => now()]);
            DB::table('event_departures')->where('id', $item->departure_id)->increment('version');
            app(AuditService::class)->record($actor->id, 'sheet_review_invalidated', 'handoff_item', $item->id, $changes + ['reason' => $reason], (array) $item);
            $this->notify($eventId, 'changed', $item->delivered_revision + 1);
        }
    }
}
