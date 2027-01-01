<?php

namespace App\Services\Inventory;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

class InventoryAvailabilityService
{
    /** A calculation-local snapshot; callers must rebuild it after inventory writes. */
    public function context(?int $locationId = null, ?int $ignoreAllocation = null, ?string $inventoryArea = null, ?iterable $productIds = null, bool $applyUserScope = true): array
    {
        $balances = DB::table('inventory_balances')->join('inventory_locations', 'inventory_locations.id', '=', 'inventory_balances.location_id');
        if ($inventoryArea) {
            $balances->where('inventory_locations.inventory_area', $inventoryArea)->whereIn('inventory_locations.type', ['warehouse', 'stand'])->where('inventory_locations.active', true);
        }
        if ($locationId) {
            $balances->where('location_id', $locationId);
        } elseif (! $inventoryArea) {
            $balances->where('inventory_locations.type', 'warehouse')->where('inventory_locations.active', true);
        }
        $reserved = DB::table('requirement_allocations')->whereIn('status', ['reserved', 'picked']);
        if (app(EventRealPreparation::class)->available()) {
            $reserved->where('stock_tracked', true);
        }
        if ($locationId) {
            $reserved->where('warehouse_location_id', $locationId);
        }
        if ($inventoryArea) {
            $reserved->whereIn('warehouse_location_id', DB::table('inventory_locations')->where('inventory_area', $inventoryArea)->select('id'));
        }
        if ($ignoreAllocation) {
            $reserved->where('id', '!=', $ignoreAllocation);
        }
        $incoming = DB::table('operational_purchase_items')->join('purchases', 'purchases.id', '=', 'purchase_id')->whereIn('purchases.status', ['ordered', 'partial']);
        if ($locationId) {
            $incoming->where('purchases.destination_location_id', $locationId);
        }
        if ($inventoryArea) {
            $incoming->whereIn('purchases.destination_location_id', DB::table('inventory_locations')->where('inventory_area', $inventoryArea)->select('id'));
        }
        if ($applyUserScope && auth()->user() && app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted(auth()->user())) {
            $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
            if ($locationId) {
                $scope->assert(auth()->user(), $locationId);
            }
            $ids = $scope->ids(auth()->user());
            $balances->whereIn('location_id', $ids);
            $reserved->whereIn('warehouse_location_id', $ids);
            $incoming->whereIn('purchases.destination_location_id', $ids);
        }
        if ($productIds !== null) {
            $balances->whereIn('product_id', $productIds);
            $reserved->whereIn('product_id', $productIds);
            $incoming->whereIn('product_id', $productIds);
        }

        $storageLocations = DB::table('inventory_locations')->where('active', true)->whereIn('type', ['warehouse', 'stand']);
        if ($locationId) {
            $storageLocations->where('id', $locationId);
        } elseif ($inventoryArea) {
            $storageLocations->where('inventory_area', $inventoryArea);
        } else {
            $storageLocations->where('type', 'warehouse');
        }
        if ($applyUserScope && auth()->user() && app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted(auth()->user())) {
            $storageLocations->whereIn('id', app(\App\Services\AuthorizationScopes\WarehouseScope::class)->ids(auth()->user()));
        }
        $storageIds = $storageLocations->pluck('id');
        $reserved->whereIn('warehouse_location_id', $storageIds);
        $incoming->whereIn('purchases.destination_location_id', $storageIds);
        $minimumRows = DB::table('inventory_stock_policies')->whereIn('location_id', $storageIds)->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))->get()->groupBy('product_id');
        $minimums = $minimumRows->map(fn ($rows) => $rows->sum('minimum_stock'));
        $minimumCounts = $minimumRows->map(fn ($rows) => $rows->count());
        $defaultRestock = (int) DB::table('inventory_locations')->where('active', true)->where('type', 'warehouse')->min('id');
        $shortage = DB::table('event_requirements as r')->join('events as e', 'e.id', '=', 'r.event_id')->whereNotNull('r.product_id')->whereNotIn('r.status', ['cancelled', 'closed', 'dispatched'])->whereNotIn('e.status', ['draft', 'quote', 'quotation', 'cancelled', 'closed'])->where('e.logistics_status', '!=', 'closed');
        if ($locationId) {
            $shortage->where(fn ($q) => $q->where('e.inventory_location_id', $locationId)->when($locationId === $defaultRestock, fn ($q) => $q->orWhereNull('e.inventory_location_id')));
        }
        if ($productIds !== null) {
            $shortage->whereIn('r.product_id', $productIds);
        }
        $shortage = $shortage->selectRaw('r.product_id, SUM(CASE WHEN r.quantity_required > r.quantity_allocated THEN r.quantity_required - r.quantity_allocated ELSE 0 END) as total')->groupBy('r.product_id')->pluck('total', 'product_id');
        $consigned = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->join('inventory_movements as m', 'm.id', '=', 'l.inventory_movement_id')->where('o.type', 'delivery')->where('o.status', 'confirmed')->where('o.mode', 'consignment')->whereIn('m.from_location_id', $storageIds);
        if ($productIds !== null) {
            $consigned->whereIn('l.product_id', $productIds);
        }
        // Aggregate usage per delivery before grouping products so each query
        // groups explicitly by its own key, without a correlated l.id lookup.
        $usedConsignments = DB::table('commercial_lines as used')
            ->join('commercial_operations as operation', 'operation.id', '=', 'used.operation_id')
            ->whereNotNull('used.delivery_line_id')
            ->where('operation.status', 'confirmed')
            ->whereIn('operation.type', ['sale', 'return'])
            ->selectRaw('used.delivery_line_id, SUM(used.quantity_milli) as quantity_milli')
            ->groupBy('used.delivery_line_id');
        $consigned = $consigned
            ->leftJoinSub($usedConsignments, 'consignment_usage', 'consignment_usage.delivery_line_id', '=', 'l.id')
            ->selectRaw('l.product_id, SUM(l.quantity_milli - COALESCE(consignment_usage.quantity_milli, 0))/1000.0 as total')
            ->groupBy('l.product_id')->pluck('total', 'product_id');
        $transit = DB::table('inventory_transfer_items as i')->join('inventory_transfers as t', 't.id', '=', 'i.transfer_id')->where('t.status', 'in_transit');
        if ($locationId) {
            $transit->where('t.to_location_id', $locationId);
        }
        if ($productIds !== null) {
            $transit->whereIn('i.product_id', $productIds);
        }
        if ($inventoryArea) {
            $transit->whereIn('t.to_location_id', DB::table('inventory_locations')->where('inventory_area', $inventoryArea)->select('id'));
        }
        if ($applyUserScope && auth()->user() && app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted(auth()->user())) {
            $ids = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->ids(auth()->user());
            $transit->whereIn('t.to_location_id', $ids);
        }
        $transit = $transit->selectRaw('i.product_id, SUM(i.quantity) as total')->groupBy('i.product_id')->pluck('total', 'i.product_id');

        $pendingSales = DB::table('sale_stock_reconciliations')->where('status', 'pending')->whereIn('location_id', $storageIds);
        $pendingCommercial = DB::table('commercial_stock_reconciliations')->where('status', 'pending')->whereIn('source_location_id', $storageIds);
        if ($productIds !== null) {
            $pendingSales->whereIn('product_id', $productIds);
            $pendingCommercial->whereIn('product_id', $productIds);
        }
        $physicalRows = $balances->selectRaw('product_id, SUM(quantity) as total, COUNT(DISTINCT location_id) as registered, SUM(CASE WHEN initial_balance_pending = 1 THEN 1 ELSE 0 END) as initial_pending')->groupBy('product_id')->get()->keyBy('product_id');

        return [
            'initial_pending_counts' => $physicalRows->map(fn ($row) => $row->initial_pending),
            'registered_counts' => $physicalRows->map(fn ($row) => $row->registered),
            'pending_sales' => $pendingSales->selectRaw('product_id, SUM(quantity) as total')->groupBy('product_id')->pluck('total', 'product_id'),
            'pending_commercial' => $pendingCommercial->selectRaw('product_id, SUM(quantity_milli)/1000.0 as total')->groupBy('product_id')->pluck('total', 'product_id'),
            'minimums' => $minimums, 'minimum_counts' => $minimumCounts, 'storage_count' => $storageIds->count(), 'transit' => $transit, 'shortages' => $shortage, 'consigned' => $consigned,
            'physical' => $physicalRows->map(fn ($row) => $row->total),
            'reserved' => $reserved->selectRaw('product_id, SUM(quantity) as total')->groupBy('product_id')->pluck('total', 'product_id'),
            'incoming' => $incoming->selectRaw('product_id, SUM(quantity - received_quantity) as total')->groupBy('product_id')->pluck('total', 'product_id'),
            'protection_rules' => DB::table('inventory_protection_rules')->where('active', true)->orderByDesc('priority')->get(),
        ];
    }

    public function stock(Product $product, ?int $locationId = null, ?object $event = null, ?int $ignoreAllocation = null, ?array $demandProjection = null, ?string $inventoryArea = null, ?array $context = null): array
    {
        $context ??= $this->context($locationId, $ignoreAllocation, $inventoryArea, [$product->id]);
        $physical = (float) ($context['physical'][$product->id] ?? 0);
        $reservedStock = (float) ($context['reserved'][$product->id] ?? 0);
        $incomingStock = (float) ($context['incoming'][$product->id] ?? 0);
        $protection = app(InventoryProtectionService::class)->evaluate($product, $physical, $event, $context['protection_rules']);
        $demandProjection ??= app(InventoryDemandService::class)->project($locationId);
        $demand = (float) ($demandProjection[$product->id] ?? 0);
        $available = max(0, $physical - $reservedStock - $protection['protected_stock']);
        $minimum = (float) ($context['minimums'][$product->id] ?? 0) + max(0, ($context['storage_count'] ?? 1) - ($context['minimum_counts'][$product->id] ?? 0)) * (float) $product->minimum_stock;
        $transit = (float) ($context['transit'][$product->id] ?? 0);

        $registered = (int) ($context['registered_counts'][$product->id] ?? 0);
        $expected = (int) ($context['storage_count'] ?? 0);
        $initialPending = (int) ($context['initial_pending_counts'][$product->id] ?? 0) > 0;
        $registration = ! $product->tracks_inventory ? 'not_tracked' : ($registered === 0 ? 'unknown' : ($initialPending || $registered < $expected ? 'partial' : 'registered'));
        $pendingSales = (float) ($context['pending_sales'][$product->id] ?? 0);
        $pendingCommercial = (float) ($context['pending_commercial'][$product->id] ?? 0);

        return ['stock_registration' => $registration, 'registered_locations' => $registered, 'expected_locations' => $expected,
            'physical_stock_known' => $registration === 'registered', 'pending_sale_stock' => $pendingSales, 'pending_commercial_stock' => $pendingCommercial,
            'initial_balance_pending' => $initialPending, 'needs_reconciliation' => $initialPending || $pendingSales > 0 || $pendingCommercial > 0,
            'product_id' => $product->id, 'physical_stock' => $physical, 'reserved_stock' => $reservedStock,
            'protected_stock' => $protection['protected_stock'], 'available_stock' => $available,
            'future_demand' => $demand, 'incoming_stock' => $incomingStock, 'in_transit_stock' => $transit, 'minimum_stock' => $minimum,
            'uncommitted_stock' => max(0, $physical - $reservedStock), 'shortage_stock' => (float) ($context['shortages'][$product->id] ?? max(0, $reservedStock - $physical)), 'consigned_stock' => (float) ($context['consigned'][$product->id] ?? 0),
            'projected_stock' => $physical - $protection['protected_stock'] - $demand + $incomingStock,
            'protection' => $protection];
    }
}
