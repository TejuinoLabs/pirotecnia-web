<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use Illuminate\Support\Facades\DB;

/** One explicit physical acknowledgement, using the existing reservation and picking rules. */
class EventPreparationConfirmation
{
    public function options(object $event, array $overview): array
    {
        $actor = auth()->user();
        $result = [];
        $contexts = [];
        $requirements = DB::table('event_requirements')->where('event_id', $event->id)->get()->keyBy('id');
        foreach ($overview['requirements'] as $row) {
            $reason = null;
            $reserve = null;
            if (! $overview['mutable']) {
                $reason = 'La preparación no está abierta para confirmar productos.';
            } elseif ($row['status'] === 'confirmed') {
                $reason = 'Este requerimiento ya tiene surtido confirmado.';
            } elseif (collect($row['assignments'])->contains(fn ($a) => ! $a['verified'] || ($actor && app(WarehouseScope::class)->restricted($actor) && ! in_array($a['warehouse_id'], app(WarehouseScope::class)->ids($actor), true)))) {
                $reason = 'Revisa la reserva y las existencias con el responsable del almacén.';
            } elseif ($row['missing'] > 0) {
                $inventory = $row['inventory'];
                if ($row['type'] !== 'specific_product' || ! $row['product_id']) {
                    $reason = 'Primero elige el producto compatible que vas a preparar.';
                } elseif (! $inventory || ! $inventory['verified'] || $inventory['available'] < $row['missing']) {
                    $reason = 'Actualiza o revisa las existencias antes de confirmar este producto.';
                } else {
                    $location = (int) $inventory['warehouse_id'];
                    $requirement = $requirements[$row['id']];
                    $requirement->dashboard_constraints = $row['constraints'];
                    $contexts[$location] ??= app(ProductMatcherService::class)->candidateContext($location);
                    $context = $contexts[$location];
                    $context['products'] = $context['products']->where('id', $row['product_id']);
                    $candidate = collect(app(ProductMatcherService::class)->candidates($event, $requirement, $location, demandProjection: [], context: $context))->firstWhere('product_id', $row['product_id']);
                    if (! $candidate || ! $candidate['compatible'] || ! $candidate['physical_stock_known'] || $candidate['needs_reconciliation'] || $candidate['available_stock'] < $row['missing']) {
                        $reason = 'El producto requiere revisión de compatibilidad o disponibilidad.';
                    } else {
                        $reserve = ['product_id' => $row['product_id'], 'warehouse_location_id' => $location, 'quantity' => $row['missing']];
                    }
                }
            }
            $result[$row['id']] = ['eligible' => $reason === null, 'reason' => $reason, 'reservation' => $reason === null ? $reserve : null];
        }

        return ['requirements' => $result, 'fingerprint' => hash('sha256', json_encode([$event->status, $event->logistics_status, $overview['requirements'], $result], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))];
    }

    public function confirm(int $eventId, array $ids, string $fingerprint, User $actor): array
    {
        app(InventoryAccess::class)->authorize($actor, 'events.preparation.finalize');
        app(WarehouseScope::class)->event($actor, $eventId);

        return app(InventoryTransaction::class)->run(function () use ($eventId, $ids, $fingerprint, $actor) {
            $event = InventoryData::activeEvent($eventId);
            $preparation = app(EventPreparationService::class);
            $overview = app(EventPreparationOverview::class)->build($event, app(EventRequirementService::class)->list($eventId), DB::table('event_preparations')->where('event_id', $eventId)->first());
            $options = $this->options($event, $overview);
            InventoryData::assert(hash_equals($options['fingerprint'], $fingerprint), 'Las cantidades, reservas o existencias cambiaron. Actualiza la preparación y vuelve a marcar lo que verificaste.', 'PREPARATION_REVIEW_CHANGED');
            foreach ($ids as $id) {
                abort_unless(isset($options['requirements'][$id]), 404);
                InventoryData::assert($options['requirements'][$id]['eligible'], 'Requerimiento #'.$id.': '.($options['requirements'][$id]['reason'] ?? 'Revisa este producto.'), 'PREPARATION_ITEM_NOT_READY');
            }
            $preparation->transition($eventId, false, $actor->id);
            foreach ($ids as $id) {
                if ($reserve = $options['requirements'][$id]['reservation']) {
                    app(RequirementAllocationService::class)->allocate($eventId, $id, ['warehouse_location_id' => $reserve['warehouse_location_id'], 'allocations' => [['product_id' => $reserve['product_id'], 'quantity' => $reserve['quantity']]]], $actor);
                }
            }
            app(InventoryTransaction::class)->flushStock();
            $reserved = app(EventPreparationOverview::class)->build(InventoryData::get('events', $eventId), app(EventRequirementService::class)->list($eventId), DB::table('event_preparations')->where('event_id', $eventId)->first());
            foreach ($ids as $id) {
                $row = collect($reserved['requirements'])->firstWhere('id', $id);
                InventoryData::assert($row && $row['missing'] <= 0 && ! collect($row['assignments'])->contains(fn ($a) => ! $a['verified']), 'Requerimiento #'.$id.': la reserva cambió. Revisa las existencias antes de confirmar.', 'PREPARATION_ITEM_NOT_READY');
            }
            $pickingService = app(EventPickingService::class);
            $held = DB::table('requirement_allocations')->whereIn('event_requirement_id', $ids)->whereIn('status', ['reserved', 'picked'])->get();
            foreach ($held->pluck('warehouse_location_id')->unique() as $location) {
                app(WarehouseScope::class)->assert($actor, (int) $location);
                $pending = DB::table('requirement_allocations')->whereIn('id', $held->pluck('id'))->where('warehouse_location_id', $location)->where('status', 'reserved')->whereNotIn('id', DB::table('event_picking_items as i')->join('event_pickings as p', 'p.id', '=', 'i.event_picking_id')->where('p.status', '!=', 'cancelled')->select('i.requirement_allocation_id'))->exists();
                if ($pending) {
                    $pickingService->create($eventId, (int) $location, $actor->id, $held->where('warehouse_location_id', $location)->pluck('id')->all());
                }
            }
            $items = DB::table('event_picking_items as i')->join('event_pickings as p', 'p.id', '=', 'i.event_picking_id')->where('p.event_id', $eventId)->where('p.status', 'in_progress')->whereIn('i.event_requirement_id', $ids)->get(['i.*', 'p.warehouse_location_id']);
            foreach ($items as $item) {
                app(WarehouseScope::class)->assert($actor, (int) $item->warehouse_location_id);
                if ($item->status !== 'confirmed') {
                    $pickingService->confirm($eventId, $item->event_picking_id, $item->id, (float) $item->quantity_required, $actor->id);
                }
            }
            foreach (DB::table('event_pickings')->where('event_id', $eventId)->where('status', 'in_progress')->whereIn('warehouse_location_id', $held->pluck('warehouse_location_id')->unique())->get() as $picking) {
                if (! DB::table('event_picking_items')->where('event_picking_id', $picking->id)->where('status', '!=', 'confirmed')->exists()) {
                    $pickingService->complete($eventId, $picking->id, $actor->id);
                }
            }
            $current = app(EventPreparationOverview::class)->build(InventoryData::get('events', $eventId), app(EventRequirementService::class)->list($eventId), DB::table('event_preparations')->where('event_id', $eventId)->first());
            app(AuditService::class)->record($actor->id, 'preparation_items_acknowledged', 'event', $eventId, ['requirements' => $ids, 'physical_acknowledgement' => true]);
            if ($current['can_complete']) {
                $preparation->transition($eventId, true, $actor->id);
            }

            return $preparation->show($eventId);
        });
    }
}
