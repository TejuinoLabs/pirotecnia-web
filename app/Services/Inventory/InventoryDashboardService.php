<?php

namespace App\Services\Inventory;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

class InventoryDashboardService
{
    public function summary(?int $location = null): array
    {
        $catalog = Product::where('active', true)->where('tracks_inventory', true)->orderBy('id')->get();
        app(ProductMatcherService::class)->loadAttributes($catalog);
        $context = app(InventoryAvailabilityService::class)->context($location, null, null, $catalog->pluck('id'));
        $products = $catalog->map(fn ($p) => array_merge($p->attributesToArray(), app(InventoryAvailabilityService::class)->stock($p, $location, demandProjection: [], context: $context)));
        $events = DB::table('events')->where('event_date', '>=', now(config('mobile.event_timezone'))->startOfDay()->toDateTimeString())->whereNotIn('status', ['closed', 'cancelled', 'draft', 'quote', 'quotation'])->where('logistics_status', '!=', 'closed')->when($location, fn ($q) => $q->where(fn ($q) => $q->whereNull('inventory_location_id')->orWhere('inventory_location_id', $location)))->orderBy('event_date')->get();
        $supplies = app(InventorySupplyService::class)->events($events->pluck('id')->all(), false, false);
        $risks = collect($supplies)->filter(fn ($s) => $s['missing'] > 0)->map(fn ($s) => array_merge($s, ['supply_status' => $s['status'], 'status' => 'critical']));
        $outside = DB::table('inventory_balances')->join('inventory_locations', 'inventory_locations.id', '=', 'location_id')->join('products', 'products.id', '=', 'product_id')->where('inventory_locations.type', '!=', 'warehouse')->where('products.is_returnable', true)->sum('quantity');
        $stands = DB::table('inventory_balances')->join('inventory_locations', 'inventory_locations.id', '=', 'location_id')->where('inventory_locations.type', 'stand')->when($location, fn ($q) => $q->where('location_id', $location))->sum('quantity');

        return ['inventory_value' => round($products->sum(fn ($p) => $p['physical_stock'] * (float) ($p['purchase_cost'] ?? 0)), 2), 'active_products' => $catalog->count(), 'available_products' => $products->where('available_stock', '>', 0)->count(), 'unknown_stock_products' => $products->where('stock_registration', 'unknown')->count(), 'partial_stock_products' => $products->where('stock_registration', 'partial')->count(), 'pending_reconciliation_products' => $products->where('needs_reconciliation', true)->count(), 'exhausted_products' => $products->filter(fn ($p) => $p['physical_stock_known'] && $p['available_stock'] <= 0)->count(), 'reserved_products' => $products->where('reserved_stock', '>', 0)->count(),
            'low_stock_products' => $products->filter(fn ($p) => $p['physical_stock_known'] && $p['available_stock'] <= $p['minimum_stock'])->count(), 'upcoming_events' => $events->count(), 'deficit_events' => $risks->count(), 'covered_events' => collect($supplies)->whereIn('status', ['reserved', 'delivered'])->count(), 'partial_events' => collect($supplies)->where('status', 'partial')->count(),
            'pending_purchases' => DB::table('purchases')->whereIn('status', ['ordered', 'partial'])->when($location, fn ($q) => $q->where('destination_location_id', $location))->count(), 'equipment_outside' => (float) $outside, 'stand_stock' => (float) $stands, 'consigned_stock' => $products->sum('consigned_stock'), 'in_transit_stock' => $products->sum('in_transit_stock'),
            'protected_low_products' => $products->filter(fn ($p) => $p['protected_stock'] > 0 && $p['available_stock'] <= $p['minimum_stock'])->count(), 'event_risks' => $risks->values()->all(), 'event_supplies' => array_values($supplies), 'critical_products' => $products->filter(fn ($p) => ! $p['physical_stock_known'] || $p['needs_reconciliation'] || $p['available_stock'] <= $p['minimum_stock'] || $p['shortage_stock'] > 0)->values()->all(),
            'recent_movements' => DB::table('inventory_movements')->when($location, fn ($q) => $q->where(fn ($q) => $q->where('from_location_id', $location)->orWhere('to_location_id', $location)))->orderByDesc('id')->limit(10)->get(), 'recent_adjustments' => DB::table('inventory_movements')->whereIn('movement_type', ['adjustment_in', 'adjustment_out', 'correction'])->when($location, fn ($q) => $q->where(fn ($q) => $q->where('from_location_id', $location)->orWhere('to_location_id', $location)))->orderByDesc('id')->limit(10)->get()];
    }
}
