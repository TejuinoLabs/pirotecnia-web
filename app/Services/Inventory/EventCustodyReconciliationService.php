<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use App\Services\Mobile\MobileReturnService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class EventCustodyReconciliationService
{
    public function showReport(User $actor, int $id): array
    {
        $row = InventoryData::get('mobile_return_declarations', $id);
        abort_unless($row->custody_report && $actor->status === 'active', 404);
        app(InventoryAccess::class)->authorizeEvent($actor, (int) $row->created_by === $actor->id ? 'mobile.return' : 'inventory.return', (int) $row->event_id);
        app(WarehouseScope::class)->event($actor, $row->event_id);

        return ['return_report' => MobileContract::dates((array) $row), 'items' => app(MobileReturnService::class)->show($id)['items'], 'attachments' => app(\App\Services\Mobile\MobileAttachmentService::class)->operationFiles('return_report', $id, 'event-custody/return-reports/'.$id), 'allowed_actions' => ['upload' => app(InventoryAccess::class)->allows($actor, 'inventory.return') || app(InventoryAccess::class)->allows($actor, 'mobile.attach')]];
    }

    public function report(User $actor, array $data): array
    {
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->items($actor, 'mobile.return', array_column($data['items'], 'dispatch_item_id')), 403);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-custody:return-report', $data, function () use ($actor, $data) {
            app(EventCustodyService::class)->assertVersion($actor, $actor->id, $data['expected_version']);
            $balances = collect(app(EventCustodyService::class)->lines($actor, $actor->id))->where('stage', 'field')->keyBy('dispatch_item_id');
            $groups = [];
            foreach ($data['items'] as $entry) {
                $item = InventoryData::get('event_dispatch_items', $entry['dispatch_item_id'], true);
                $available = MobileContract::milli($balances[$item->id]['quantity_available'] ?? 0);
                $total = 0;
                foreach (['consumed', 'returned', 'damaged', 'lost'] as $kind) {
                    $amount = MobileContract::milli($entry['quantity_'.$kind]);
                    if (isset($balances[$item->id])) {
                        app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity((object) $balances[$item->id], $amount);
                    }
                    $total += $amount;
                }
                InventoryData::assert($total > 0 && $total <= $available, 'La declaración excede la custodia libre actual.', 'CUSTODY_INSUFFICIENT');
                InventoryData::assert(! $item->is_returnable || MobileContract::milli($entry['quantity_consumed']) === 0, 'El equipo reutilizable no se declara consumido.');
                InventoryData::assert((MobileContract::milli($entry['quantity_damaged']) + MobileContract::milli($entry['quantity_lost']) === 0) || filled($entry['notes'] ?? null), 'Explica el daño o extravío que reportas.');
                InventoryData::assert(! $item->serial_number || $total === 1000, 'Declara la unidad identificada completa.');
                $groups[$item->event_dispatch_id][] = $entry + ['quantity_pending' => MobileContract::quantity($available - $total)];
            }
            $ids = [];
            foreach ($groups as $dispatchId => $items) {
                $dispatch = InventoryData::get('event_dispatches', $dispatchId, true);
                $old = DB::table('mobile_return_declarations')->where('dispatch_id', $dispatchId)->where('created_by', $actor->id)->where('custody_report', true)->whereNull('superseded_by')->pluck('id');
                $id = InventoryData::insert('mobile_return_declarations', ['event_id' => $dispatch->event_id, 'dispatch_id' => $dispatchId, 'custody_report' => true, 'custodian_id' => $actor->id, 'created_by' => $actor->id, 'client_operation_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, $data['request_id'].':'.$dispatchId)->toString(), 'revision' => $dispatch->mobile_return_revision + 1, 'occurred_at' => now(), 'recorded_at' => now(), 'notes' => $data['notes'] ?? null]);
                foreach ($items as $item) {
                    InventoryData::insert('mobile_return_declaration_items', ['declaration_id' => $id, ...$item]);
                }
                foreach ($items as $entry) {
                    foreach (['damaged' => 'damaged_item', 'lost' => 'missing_item'] as $kind => $category) {
                        if (MobileContract::milli($entry['quantity_'.$kind]) > 0) {
                            app(EventOperationIncidentService::class)->detect($dispatch->event_id, 'custody_report', $id, 'custody-report:'.$actor->id.':'.$entry['dispatch_item_id'].':'.$kind, $category, 'El custodio reportó una anomalía. Requiere revisión; no determina responsabilidad ni altera existencias. '.($entry['notes'] ?? ''), $actor->id, $actor->id, $entry['dispatch_item_id']);
                        }
                    }
                }
                DB::table('mobile_return_declarations')->whereIn('id', $old)->update(['superseded_by' => $id, 'updated_at' => now()]);
                InventoryData::update('event_dispatches', $dispatchId, ['mobile_return_revision' => $dispatch->mobile_return_revision + 1]);
                app(AuditService::class)->record($actor->id, 'custody_return_reported', 'mobile_return_declaration', $id, $data);
                $ids[] = $id;
            }

            return ['custodian_id' => $actor->id, 'stage' => 'reported', 'declarations' => array_map(fn ($id) => app(MobileReturnService::class)->show($id), $ids), 'message' => 'Reportado. La custodia y existencias solo cambian con la verificación física o conciliación autorizada.'];
        }, conflictStatus: 409);
    }

    public function adjust(User $actor, array $data): array
    {
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->items($actor, $data['kind'] === 'loss' ? 'inventory.loss.record' : 'inventory.return', array_column($data['items'], 'dispatch_item_id')) || (! app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) && app(InventoryAccess::class)->allows($actor, $data['kind'] === 'loss' ? 'inventory.adjust' : 'inventory.return')), 403);
        app(EventCustodyService::class)->authorize($actor, $data['custodian_id']);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-custody:adjust', $data, function () use ($actor, $data) {
            app(EventCustodyService::class)->assertVersion($actor, $data['custodian_id'], $data['expected_version']);
            $balances = collect(app(EventCustodyService::class)->lines($actor, $data['custodian_id']))->where('stage', $data['stage'])->keyBy('dispatch_item_id');
            $id = InventoryData::insert('event_custody_adjustments', ['folio' => 'CON-'.Str::upper(Str::random(12)), 'custodian_id' => $data['custodian_id'], 'confirmed_by' => $actor->id, 'kind' => $data['kind'], 'notes' => $data['notes']]);
            foreach ($data['items'] as $entry) {
                $item = InventoryData::get('event_dispatch_items', $entry['dispatch_item_id'], true);
                $dispatch = InventoryData::get('event_dispatches', $item->event_dispatch_id);
                app(WarehouseScope::class)->assert($actor, (int) $dispatch->warehouse_location_id);
                $amount = MobileContract::milli($entry['quantity']);
                if (isset($balances[$item->id])) {
                    app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity((object) $balances[$item->id], $amount);
                }
                InventoryData::assert($amount > 0 && $amount <= MobileContract::milli($balances[$item->id]['quantity_available'] ?? 0), 'La conciliación excede la custodia libre pendiente.', 'CUSTODY_INSUFFICIENT');
                InventoryData::assert($data['kind'] !== 'consumption' || ! $item->is_returnable, 'El equipo reutilizable no puede consumirse.');
                InventoryData::assert(! $item->serial_number || $amount === 1000, 'Concilia la unidad identificada completa.');
                $incident = $data['kind'] === 'loss' ? app(EventOperationIncidentService::class)->detect($dispatch->event_id, 'custody_adjustment', $id, 'adjustment:'.$id.':'.$item->id, 'missing_item', 'Ajuste de inventario autorizado por extravío. La responsabilidad y cualquier valor siguen pendientes de revisión. '.$data['notes'], $actor->id, $data['custodian_id'], $item->id) : null;
                InventoryData::insert('event_custody_adjustment_items', ['adjustment_id' => $id, 'dispatch_item_id' => $item->id, 'product_id' => $item->product_id, 'quantity' => MobileContract::quantity($amount), 'serial_number' => $item->serial_number, 'incident_id' => $incident]);
                $assetId = $item->serial_number ? DB::table('inventory_assets')->where('product_id', $item->product_id)->where(fn ($q) => $q->where('serial_number', $item->serial_number)->orWhere('code', $item->serial_number))->value('id') : null;
                $movement = app(EventRealPreparation::class)->tracksDispatch($item) ? app(InventoryMovementService::class)->record($item->product_id, $amount / 1000, $dispatch->destination_location_id, null, $data['kind'], $actor->id, $data['notes'], 'event_custody_adjustment', $id, assetId: $assetId) : null;
                app(EventCustodyService::class)->move($item->id, 'adjustment_'.$data['kind'], $data['custodian_id'], null, $data['stage'], $data['kind'], $amount, 'event_custody_adjustment', $id, $actor, stock: $movement, notes: $data['notes']);
                if ($assetId) {
                    InventoryData::update('inventory_assets', $assetId, ['location_id' => null, 'condition' => $data['kind'] === 'loss' ? 'lost' : 'consumed']);
                }
            }
            app(AuditService::class)->record($actor->id, 'custody_adjustment_confirmed', 'event_custody_adjustment', $id, $data);

            return ['adjustment' => MobileContract::dates((array) InventoryData::get('event_custody_adjustments', $id)), 'message' => 'Conciliación autorizada registrada. No se generaron cargos ni descuentos.'];
        }, conflictStatus: 409);
    }
}
