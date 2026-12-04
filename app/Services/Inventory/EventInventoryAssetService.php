<?php

namespace App\Services\Inventory;

use Illuminate\Support\Facades\DB;

/** Identified event goods retain their existing asset record throughout custody and return. */
class EventInventoryAssetService
{
    private function asset(object $item): object
    {
        InventoryData::assert((float) $item->quantity === 1.0 && filled($item->serial_number), 'Identifica cada activo con su serie o código, una unidad por línea.');
        $asset = DB::table('inventory_assets')->where('product_id', $item->product_id)->where(fn ($q) => $q->where('serial_number', $item->serial_number)->orWhere('code', $item->serial_number))->lockForUpdate()->first();
        InventoryData::assert($asset !== null, 'La serie o código no corresponde a un activo registrado de este artículo.');

        return $asset;
    }

    public function dispatch(object $item, object $dispatch, int $actor): void
    {
        if (! DB::table('products')->where('id', $item->product_id)->value('tracks_individual_assets')) {
            return;
        }
        $asset = $this->asset($item);
        InventoryData::assert($asset->location_id === $dispatch->warehouse_location_id && $asset->responsible_id === null && $asset->condition === 'good', 'El activo no está disponible en este almacén.');
        InventoryData::update('inventory_assets', $asset->id, ['location_id' => $dispatch->destination_location_id, 'responsible_id' => $dispatch->technician_id]);
        app(AuditService::class)->record($actor, 'event_asset_delivered', 'inventory_asset', $asset->id, ['dispatch_id' => $dispatch->id, 'responsible_id' => $dispatch->technician_id], (array) $asset);
    }

    public function receive(object $item, object $return, object $dispatch, int $actor): void
    {
        if (! DB::table('products')->where('id', $item->product_id)->value('tracks_individual_assets')) {
            return;
        }
        $line = InventoryData::get('event_dispatch_items', $item->dispatch_item_id);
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
