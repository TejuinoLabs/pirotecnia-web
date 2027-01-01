<?php

namespace App\Services\Inventory;

use App\Services\Mobile\MobileContract;

/** Split a verified allocation, preserving its original picking as immutable evidence. */
class EventDepartureAllocation
{
    public function take(object $line, int $quantity, int $actor): array
    {
        $allocation = InventoryData::get('requirement_allocations', $line->allocation_id, true);
        $source = InventoryData::get('event_picking_items', $line->picking_item_id, true);
        $picking = InventoryData::get('event_pickings', $source->event_picking_id, true);
        $available = MobileContract::milli($allocation->quantity);
        InventoryData::assert($quantity > 0 && $quantity <= $available && $allocation->status === 'picked' && $picking->status === 'completed' && $source->status === 'confirmed', 'El surtido cambió o no está verificado. Actualiza la orden antes de entregar.');
        InventoryData::assert((int) $source->requirement_allocation_id === (int) $allocation->id && (int) $source->product_id === (int) $line->product_id && (int) $allocation->event_requirement_id === (int) $line->requirement_id, 'La asignación no corresponde a la partida de la salida.');
        InventoryData::update('requirement_allocations', $allocation->id, ['status' => 'replaced']);
        $create = function (int $amount, ?int $coverage = null) use ($allocation, $source, $picking, $actor) {
            $values = collect((array) $allocation)->except(['id', 'created_at', 'updated_at'])->all();
            if (app(EventRealPreparation::class)->available()) {
                $values['parent_allocation_id'] = $allocation->id;
            }
            if ($coverage !== null) {
                $values['requirement_quantity'] = MobileContract::quantity($coverage);
            }
            $id = InventoryData::insert('requirement_allocations', array_replace($values, ['quantity' => MobileContract::quantity($amount), 'status' => 'picked']));
            $derived = InventoryData::insert('event_pickings', ['event_id' => $picking->event_id, 'warehouse_location_id' => $picking->warehouse_location_id,
                'status' => 'completed', 'started_by' => $picking->started_by, 'started_at' => $picking->started_at, 'completed_by' => $picking->completed_by,
                'completed_at' => $picking->completed_at, 'source_picking_id' => $picking->id]);
            $item = InventoryData::insert('event_picking_items', ['event_picking_id' => $derived, 'event_requirement_id' => $allocation->event_requirement_id,
                'requirement_allocation_id' => $id, 'product_id' => $allocation->product_id, 'quantity_required' => MobileContract::quantity($amount),
                'quantity_picked' => MobileContract::quantity($amount), 'status' => 'confirmed', 'notes' => 'Separación de surtido verificado #'.$source->id]);
            app(AuditService::class)->record($actor, 'verified_allocation_split', 'requirement_allocation', $id, ['source_allocation_id' => $allocation->id, 'source_picking_id' => $picking->id, 'quantity' => MobileContract::quantity($amount)]);

            return ['allocation_id' => $id, 'picking_id' => $derived, 'picking_item_id' => $item];
        };
        $coverage = isset($allocation->requirement_quantity) ? MobileContract::milli($allocation->requirement_quantity) : null;
        $portion = $coverage === null ? null : MobileContract::portion($coverage, $quantity, $available);
        $taken = $create($quantity, $portion);
        if ($available > $quantity) {
            $remaining = $create($available - $quantity, $coverage === null ? null : $coverage - $portion);
            InventoryData::update('event_departure_lines', $line->id, ['allocation_id' => $remaining['allocation_id'], 'picking_item_id' => $remaining['picking_item_id']]);
        }
        app(InventoryTransaction::class)->stock($allocation->product_id, $allocation->warehouse_location_id, $actor);

        return $taken;
    }
}
