<?php

namespace App\Services\Inventory;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

/** Read model for the existing physical-count operation; never changes a balance. */
final class PhysicalCountContext
{
    public function version(Product $product, ?object $balance, int $location): string
    {
        $loose = DB::table('pos_open_stock')->where('product_id', $product->id)->where('location_id', $location)->first();
        $movement = DB::table('inventory_movements')->where('product_id', $product->id)->where(fn ($q) => $q->where('from_location_id', $location)->orWhere('to_location_id', $location))->max('id');
        // A same-quantity count or a loose-unit recount must invalidate a pending review too.
        $audit = DB::table('inventory_audits')->where('entity_type', 'product')->where('entity_id', $product->id)->whereIn('action', ['inventory_count', 'pos_loose_count'])->max('id');

        return hash('sha256', json_encode([$product->id, $product->unit, $product->inventory_pack_size, $product->tracks_inventory, $product->tracks_individual_assets, $product->getRawOriginal('updated_at'), $balance, $loose, $movement, $audit], JSON_THROW_ON_ERROR));
    }

    public function present(Product $product, ?object $balance, int $location): array
    {
        $place = InventoryData::get('inventory_locations', $location);
        $presentations = DB::table('product_presentations')->where('inventory_product_id', $product->id)->where('is_active', true)->orderBy('id')->get(['id', 'name', 'sku', 'inventory_mode', 'multiplier_to_base']);

        return [
            'version' => $this->version($product, $balance, $location),
            'product' => ['id' => $product->id, 'name' => $product->display_name, 'sku' => $product->sku, 'unit' => $product->unit, 'open_unit_name' => $product->open_unit_name, 'tracks_inventory' => (bool) $product->tracks_inventory, 'tracks_individual_assets' => (bool) $product->tracks_individual_assets],
            'location' => ['id' => $place->id, 'name' => $place->name, 'area' => app(InventoryLocationService::class)->area($place)],
            'presentations' => $presentations,
            'loose_quantity' => (float) (DB::table('pos_open_stock')->where('product_id', $product->id)->where('location_id', $location)->value('quantity') ?? 0),
            'initial_balance_pending' => (bool) ($balance->initial_balance_pending ?? false),
            'can_initial' => ! DB::table('inventory_movements')->where('product_id', $product->id)->where(fn ($q) => $q->where('from_location_id', $location)->orWhere('to_location_id', $location))->exists(),
        ];
    }
}
