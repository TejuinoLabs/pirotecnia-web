<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;

class ProductPresentationService
{
    public const LABELS = ['unit' => 'Unidad', 'package' => 'Paquete', 'wholesale_package' => 'Paquete mayoreo', 'distributor' => 'Distribuidor'];

    public function offers(Product $p): array
    {
        $offers = [];
        $size = max(1, (int) $p->inventory_pack_size);
        foreach (self::LABELS as $key => $label) {
            $price = $key === 'unit' ? $p->sale_price : $p->{'price_'.$key};
            $units = $key === 'unit' ? 1 : (int) ($p->{'units_'.$key} ?: $size);
            $offers[] = ['key' => $key, 'price_tier' => $key, 'label' => $label, 'unit_price' => number_format((float) $price, 2, '.', ''), 'requires_price' => (float) $price <= 0, 'units' => $units, 'presentation' => $size > 1 ? $label.' · '.$units.' '.$p->open_unit_name : $label.' · '.$p->unit, 'unit_name' => $size > 1 && $units % $size !== 0 ? $p->open_unit_name : $p->unit];
        }

        return $offers;
    }

    public function offer(Product $p, string $tier): array
    {
        $offer = collect($this->offers($p))->firstWhere('key', $tier);
        InventoryData::assert($offer !== null, 'La presentación no tiene un precio configurado. Actualiza el catálogo.', 'PRICE_CHANGED');

        return $offer;
    }

    /** Called under the inventory transaction/product lock. Closed packs and loose units stay separate. */
    public function fulfill(Product $p, int $location, int $sale, int $item, float $count, array $offer, float $available, int $actor): void
    {
        if (! $p->tracks_inventory) {
            return;
        }
        $size = max(1, (int) $p->inventory_pack_size);
        $needed = round($count * $offer['units'], 3);
        $split = $size > 1 && ($offer['units'] % $size !== 0);
        $pool = DB::table('pos_open_stock')->where('product_id', $p->id)->where('location_id', $location)->lockForUpdate()->first();
        $before = (float) ($pool->quantity ?? 0);
        if ($split) {
            $packages = (int) ceil(max(0, $needed - $before) / $size);
            $after = round($before + $packages * $size - $needed, 3);
        } else {
            $packages = $needed / $size;
            $after = $before;
        }
        $deduct = round(min($packages, max(0, $available)), 3);
        if ($size > 1) {
            $deduct = floor($deduct);
        }
        if ($deduct > 0) {
            app(InventoryMovementService::class)->record($p->id, $deduct, $location, null, 'sale', $actor, 'Venta #'.$sale.($split ? ' · apertura de paquete' : ''), $split ? 'sale_open_package' : 'sale', $sale);
        }
        $pending = round($packages - $deduct, 3);
        if ($pending > 0) {
            $id = InventoryData::insert('sale_stock_reconciliations', ['sale_item_id' => $item, 'product_id' => $p->id, 'location_id' => $location, 'quantity' => $pending, 'status' => 'pending']);
            app(\App\Services\Inventory\InventoryAlertService::class)->stock($p->id, $location, $actor);
            app(AuditService::class)->record($actor, 'sale_stock_pending', 'sale_stock_reconciliation', $id, ['sale_id' => $sale, 'quantity' => $pending]);
        }
        if ($split) {
            DB::table('pos_open_stock')->updateOrInsert(['product_id' => $p->id, 'location_id' => $location], ['quantity' => $after, 'updated_at' => now(), 'created_at' => now()]);
            app(AuditService::class)->record($actor, 'pos_open_package_sale', 'sale_item', $item, ['sale_id' => $sale, 'packages_opened' => $packages, 'loose_units_sold' => $needed, 'loose_before' => $before, 'loose_after' => $after, 'unrecorded_packages' => $pending]);
        }
    }

    public function returnLoose(object $item, int $location, int $actor): void
    {
        $q = DB::table('pos_open_stock')->where('product_id', $item->product_id)->where('location_id', $location)->lockForUpdate()->first();
        $before = (float) ($q->quantity ?? 0);
        $amount = round((float) $item->quantity * $item->presentation_units, 3);
        DB::table('pos_open_stock')->updateOrInsert(['product_id' => $item->product_id, 'location_id' => $location], ['quantity' => round($before + $amount, 3), 'created_at' => now(), 'updated_at' => now()]);
        app(AuditService::class)->record($actor, 'pos_loose_return', 'sale_item', $item->id, ['quantity' => $amount, 'loose_before' => $before, 'loose_after' => $before + $amount]);
    }
}
