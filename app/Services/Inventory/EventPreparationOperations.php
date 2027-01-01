<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;

/** Coordinates the existing preparation/reservation services; owns no separate stock balance. */
class EventPreparationOperations
{
    public function version(object $event): string
    {
        $records = DB::table('event_physical_preparation_items as p')->join('event_requirements as r', 'r.id', '=', 'p.event_requirement_id')->where('r.event_id', $event->id)->orderBy('p.id')->get(['p.id', 'p.revision', 'p.requirement_fingerprint']);

        return hash('sha256', json_encode([$event->preparation_version, $event->responsible_technician_id, $event->planned_departure_at, $event->expected_return_at, $event->status, $event->logistics_status, $records], JSON_THROW_ON_ERROR));
    }

    public function context(object $event, ?User $actor): array
    {
        $mutable = ! in_array($event->status, ['closed', 'cancelled'], true);
        $can = fn ($permission) => $actor && app(InventoryAccess::class)->allowsEvent($actor, $permission, (int) $event->id);

        $lastReview = DB::table('inventory_audits')->where('entity_type', 'event')->where('entity_id', $event->id)->where('action', 'event_preparation_complete')->orderByDesc('id')->value('new_values');
        $inventoryWarnings = InventoryData::json($lastReview)['inventory_warnings'] ?? [];
        $assignedTechnicians = DB::table('employee_event as assignment')->join('employees as employee', 'employee.id', '=', 'assignment.employee_id')->join('users as user', 'user.id', '=', 'employee.user_id')->where('assignment.event_id', $event->id)->where('employee.status', 'active')->where('user.status', 'active')->select('user.id', 'user.name')->distinct()->get()->filter(fn ($person) => app(InventoryAccess::class)->allowsEvent(User::findOrFail($person->id), 'mobile.receive', (int) $event->id))->values()->all();

        return ['actual_products_enabled' => app(EventRealPreparation::class)->available(), 'preparation_revision' => $event->preparation_version, 'version' => $this->version($event), 'timezone' => config('event_operations.timezone'),
            'material_scopes' => $event->active_departure_id ? ['event', 'departure'] : ['event'], 'assigned_technicians' => $assignedTechnicians, 'responsible_id' => $event->responsible_technician_id, 'responsible_name' => $event->responsible_technician_id ? DB::table('users')->where('id', $event->responsible_technician_id)->value('name') : null,
            'planned_departure_at' => MobileContract::utc($event->planned_departure_at), 'expected_return_at' => MobileContract::utc($event->expected_return_at),
            'allowed_actions' => ['assign' => $mutable && $can('events.assign_staff'), 'add_material' => $mutable && $can('events.preparation.extras'), 'capture' => $mutable && $can('events.preparation.edit'), 'complete' => $mutable && $can('events.preparation.finalize'), 'start' => $mutable && $event->logistics_status !== 'ready' && $can('events.preparation.start'), 'upload' => $mutable && $can('events.preparation.edit')],
            'capture_permissions' => ['quantities' => $can('events.preparation.quantities'), 'notes' => $can('events.preparation.notes'), 'shortages' => $can('events.preparation.shortages'), 'equipment' => $can('events.preparation.equipment'), 'availability' => $can('events.preparation.availability')],
            'warnings' => array_merge($inventoryWarnings, array_values(array_filter([$event->responsible_technician_id ? null : 'Sin técnico responsable. Puedes preparar, pero no confirmar una salida.', $event->planned_departure_at ? null : 'Sin hora de salida registrada.'])))];
    }

    public function mutate(User $actor, int $id, string $action, array $data): array
    {
        app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.view', $id);
        app(WarehouseScope::class)->event($actor, $id);
        if ($action === 'assign') {
            app(InventoryAccess::class)->authorizeEvent($actor, 'events.assign_staff', $id);
        }

        $permission = ['capture' => 'edit', 'extra' => 'extras', 'complete' => 'finalize', 'start' => 'start'][$action] ?? null;
        if ($permission) {
            app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.'.$permission, $id);
        }
        if ($action === 'capture') {
            foreach ($data['items'] as $entry) {
                app(EventPhysicalPreparation::class)->authorizeCapture($actor, $entry, $entry['requirement_id']);
            }
        }

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event:'.$id.':operations:'.$action, $data, function () use ($actor, $id, $action, $data) {
            $event = InventoryData::activeEvent($id);
            MobileContract::conflict(hash_equals($this->version($event), $data['expected_version']), 'La preparación cambió. Actualiza para comparar antes de guardar.', 'EVENT_PREPARATION_CONFLICT');
            if ($action === 'start') {
                app(EventPreparationService::class)->transition($id, false, $actor->id);
            } elseif ($action === 'assign') {
                InventoryData::assert(! DB::table('event_dispatches')->where('event_id', $id)->whereIn('status', ['confirmed', 'received'])->exists(), 'Hay material bajo custodia. Recupera la salida antes de reasignar al responsable.');
                $technician = $data['technician_id'] ?? null;
                if ($technician) {
                    $assigned = DB::table('employee_event as a')->join('employees as e', 'e.id', '=', 'a.employee_id')->join('users as u', 'u.id', '=', 'e.user_id')->where('a.event_id', $id)->where('u.id', $technician)->where('e.status', 'active')->where('u.status', 'active')->exists();
                    InventoryData::assert($assigned && app(InventoryAccess::class)->allowsEvent(User::findOrFail($technician), 'mobile.receive', $id), 'Selecciona un técnico activo asignado al evento. Los ayudantes no adquieren responsabilidad automáticamente.');
                }
                $changes = ['responsible_technician_id' => $technician];
                foreach (['planned_departure_at', 'expected_return_at'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $changes[$field] = $data[$field];
                    }
                }
                InventoryData::update('events', $id, $changes);
            } elseif ($action === 'capture') {
                foreach ($data['items'] as $entry) {
                    app(EventPhysicalPreparation::class)->save($id, $entry['requirement_id'], $entry, $actor);
                }
            } elseif ($action === 'extra') {
                if (($data['scope'] ?? 'event') === 'departure') {
                    InventoryData::assert($event->active_departure_id, 'Vincula primero el evento a una salida activa.');
                    $departure = InventoryData::get('event_departures', $event->active_departure_id, true);
                    app(EventDepartureService::class)->authorize($actor, $departure);
                    InventoryData::assert(! in_array($departure->status, ['closed', 'cancelled'], true), 'La salida ya está cerrada.');
                }
                $result = app(EventRequirementService::class)->addOperational($id, $data, $actor->id);
                if (($data['scope'] ?? 'event') === 'departure') {
                    $requirement = InventoryData::get('event_requirements', $result['added_requirement_id']);
                    InventoryData::update('event_requirements', $requirement->id, ['snapshot' => InventoryData::json($requirement->snapshot) + ['shared_departure_id' => $event->active_departure_id]]);
                }
            } elseif ($action === 'complete') {
                $physical = app(EventPhysicalPreparation::class)->show($id);
                InventoryData::assert($physical['summary']['total'] > 0 && $physical['summary']['pending'] === 0, 'Completa la revisión física de cada partida; un evento sin requerimientos no está listo.');
                foreach ($physical['requirements'] as $row) {
                    InventoryData::assert(MobileContract::milli($row['prepared_quantity']) >= MobileContract::milli($row['quantity']) && ! $row['replacement'], 'Revisa cantidades o sustituciones en «'.$row['name'].'» antes de finalizar.');
                }
                $current = app(EventPreparationService::class)->show($id);
                $data['inventory_warnings'] = [];
                if (! $current['overview']['prerequisites_met']) {
                    // The physical checklist may already mark the event ready; evaluate inventory separately.
                    $confirmation = app(EventPreparationConfirmation::class)->options($event, array_replace($current['overview'], ['mutable' => true]));
                    $pendingRows = collect($current['overview']['requirements'])->reject(fn ($row) => $row['status'] === 'confirmed');
                    $blockedRows = $pendingRows->filter(fn ($row) => ! $confirmation['requirements'][$row['id']]['eligible']);
                    if ($blockedRows->isNotEmpty()) {
                        // Seal the physical declaration without inventing stock, reservations or picking.
                        $data['inventory_warnings'] = $blockedRows->map(fn ($row) => 'Preparación registrada. Falta actualizar o revisar inventario de «'.$row['name'].'» (requerimiento #'.$row['id'].'). '.$confirmation['requirements'][$row['id']]['reason'].' La salida física requiere resolver este pendiente.')->values()->all();
                    } else {
                        // Preserve the existing reservation/picking flow when inventory is ready.
                        if ($event->logistics_status === 'ready') {
                            InventoryData::update('events', $id, ['logistics_status' => 'preparing']);
                            DB::table('event_preparations')->where('event_id', $id)->update(['status' => 'in_progress', 'completed_at' => null, 'updated_at' => now()]);
                            $current = app(EventPreparationService::class)->show($id);
                        }
                        $pendingIds = $pendingRows->pluck('id')->all();
                        InventoryData::assert($pendingIds !== [], 'Hay prerrequisitos pendientes. Revisa la preparación y las reservas antes de finalizar.');
                        app(EventPreparationConfirmation::class)->confirm($id, $pendingIds, $current['confirmation']['fingerprint'], $actor);
                    }
                }
            } else {
                abort(404);
            }
            if ($action === 'complete') {
                $review = app(EventPhysicalPreparation::class)->show($id);
                InventoryData::update('event_preparations', DB::table('event_preparations')->where('event_id', $id)->value('id'), ['sealed_revision' => app(\App\Services\Events\EventTechnicianSheet::class)->physicalRevision($review['requirements']), 'sealed_by' => $actor->id, 'sealed_at' => now()]);
                $data['review_snapshot'] = collect($review['requirements'])->map(fn ($r) => collect($r)->only(['id', 'quantity', 'prepared_quantity', 'notes', 'record_revision', 'selected_asset_ids', 'captured_by', 'captured_at'])->all())->all();
            }
            if (in_array($action, ['assign', 'complete'])) {
                app(\App\Services\Events\EventTechnicianSheet::class)->notify($id, $action === 'assign' ? 'assigned' : 'finalized', $event->preparation_version + 1);
            }
            DB::table('events')->where('id', $id)->increment('preparation_version');
            app(AuditService::class)->record($actor->id, 'event_preparation_'.$action, 'event', $id, collect($data)->except(['request_id', 'expected_version'])->all(), ['responsible_technician_id' => $event->responsible_technician_id, 'planned_departure_at' => $event->planned_departure_at]);

            return app(EventPhysicalPreparation::class)->show($id);
        }, conflictStatus: 409);
    }
}
