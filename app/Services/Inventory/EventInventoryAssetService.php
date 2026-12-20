<?php

namespace App\Services\Inventory;

use Illuminate\Support\Facades\DB;

/** Identified event goods retain their existing asset record throughout custody and return. */
class EventInventoryAssetService
{
    private function asset(object $item): object
    {
        InventoryData::assert((float) $item->quantity === 1.0 && filled($item->serial_number), 'Identifica cada activo con su serie o código, una unidad por línea.');
        $matches = DB::table('inventory_assets')->where('product_id', $item->product_id)->where(fn ($q) => $q->where('serial_number', $item->serial_number)->orWhere('code', $item->serial_number))->lockForUpdate()->get();
        InventoryData::assert($matches->count() === 1, 'La serie o código debe identificar exactamente una unidad registrada; revisa códigos ambiguos.');
        $asset = $matches->first();

        return $asset;
    }

    public function dispatch(object $item, object $dispatch, int $actor): ?int
    {
        $product = InventoryData::get('products', $item->product_id);
        if (! $product->tracks_individual_assets && ! ($product->hybrid_asset_tracking && $item->serial_number)) {
            return null;
        }
        $asset = $this->asset($item);
        if ($asset->handoff_item_hold_id) {
            InventoryData::assert($dispatch->handoff_id && DB::table('event_departure_handoff_items')->where('id', $asset->handoff_item_hold_id)->where('handoff_id', $dispatch->handoff_id)->exists(), 'La unidad está reservada por otra entrega pendiente.');
        }
        InventoryData::assert($asset->location_id === $dispatch->warehouse_location_id && $asset->responsible_id === null && $asset->condition === 'good', 'El activo no está disponible en este almacén.');
        InventoryData::update('inventory_assets', $asset->id, ['location_id' => $dispatch->destination_location_id, 'responsible_id' => $dispatch->technician_id, 'handoff_item_hold_id' => null, 'version' => $asset->version + 1]);
        app(AuditService::class)->record($actor, 'event_asset_delivered', 'inventory_asset', $asset->id, ['dispatch_id' => $dispatch->id, 'responsible_id' => $dispatch->technician_id], (array) $asset);

        return $asset->id;
    }

    public function receive(object $item, object $return, object $dispatch, int $actor): void
    {
        $product = InventoryData::get('products', $item->product_id);
        if (! $product->tracks_individual_assets && ! $product->hybrid_asset_tracking) {
            return;
        }
        $line = InventoryData::get('event_dispatch_items', $item->dispatch_item_id);
        if (! $line->serial_number && ! $product->tracks_individual_assets) {
            return;
        }
        $asset = $this->asset($line);
        InventoryData::assert($asset->location_id === $dispatch->destination_location_id && $asset->responsible_id === $dispatch->technician_id, 'El activo no está bajo la custodia de este despacho.');
        $outcome = collect(['returned', 'damaged', 'lost', 'consumed'])->first(fn ($f) => (float) $item->{'quantity_'.$f} > 0);
        InventoryData::assert($outcome !== null && (float) $item->{'quantity_'.$outcome} === 1.0, 'Concilia la unidad completa del activo.');
        $location = match ($outcome) {
            'returned' => $return->warehouse_location_id,'damaged' => $return->damaged_location_id,default => null
        };
        $condition = match ($outcome) {
            'returned' => $asset->condition,'damaged' => 'inspection','lost' => 'lost',default => 'consumed'
        };
        InventoryData::update('inventory_assets', $asset->id, ['location_id' => $location, 'responsible_id' => $location ? null : $dispatch->technician_id, 'condition' => $condition]);
        app(AuditService::class)->record($actor, 'event_asset_reconciled', 'inventory_asset', $asset->id, ['return_id' => $return->id, 'outcome' => $outcome], (array) $asset);
    }
}
