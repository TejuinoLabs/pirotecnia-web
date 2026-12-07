<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class InventoryNeedsService
{
    public function range(array $input): array
    {
        $f = Validator::make($input, ['days' => ['nullable', 'integer', 'in:7,15,30,60,90'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'location_id' => ['nullable', 'integer', 'exists:inventory_locations,id']])->validate();
        $from = $f['from'] ?? now(config('mobile.event_timezone'))->toDateString();
        $to = $f['to'] ?? \Carbon\CarbonImmutable::parse($from)->addDays(($f['days'] ?? 30) - 1)->toDateString();
        InventoryData::assert(\Carbon\CarbonImmutable::parse($from)->diffInDays($to) <= 366, 'Consulta como máximo un año por rango.');

        return [$from, $to, isset($f['location_id']) ? (int) $f['location_id'] : null];
    }

    public function report(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.view');
        [$from,$to,$location] = $this->range($input);
        $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
        $location = $scope->location($actor, $location);
        $events = DB::table('events')->whereBetween('event_date', [$from.' 00:00:00', $to.' 23:59:59'])->whereNotIn('status', ['cancelled', 'closed', 'draft', 'quote', 'quotation'])->where('logistics_status', '!=', 'closed')->when($location, fn ($q) => $q->where(fn ($q) => $q->whereNull('inventory_location_id')->orWhere('inventory_location_id', $location)))->orderBy('event_date')->orderBy('created_at')->get();
        $supplies = app(InventorySupplyService::class)->events($events->pluck('id')->all(), false);
        $totals = [];
        $unresolved = [];
        $defaultRestock = (int) DB::table('inventory_locations')->where('active', true)->where('type', 'warehouse')->min('id');
        foreach ($events as $event) {
            foreach ($supplies[$event->id]['requirements'] as $r) {
                $missing = $r['missing'];
                $pending = max(0, $r['required'] - $r['delivered']);
                if ($location && ! $event->inventory_location_id) {
                    $held = collect($r['allocations'])->where('warehouse_location_id', $location)->sum('quantity');
                    $missing = $location === $defaultRestock ? $missing : 0;
                    $pending = $held + $missing;
                    if ($pending <= 0) {
                        continue;
                    }
                }
                if (! $r['product_id']) {
                    if ($missing > 0) {
                        $unresolved[] = ['event_id' => $event->id, 'event_date' => $event->event_date, 'name' => $r['name'], 'requirement_id' => $r['requirement_id'], 'missing' => $missing];
                    }

                    continue;
                }
                $id = $r['product_id'];
                $totals[$id] ??= ['pending_demand' => 0, 'missing' => 0, 'events' => [], 'next_event_date' => null];
                $totals[$id]['pending_demand'] += $pending;
                $totals[$id]['missing'] += $missing;
                if ($missing > 0) {
                    $totals[$id]['next_event_date'] ??= $event->event_date;
                }
                $totals[$id]['events'][] = ['event_id' => $event->id, 'client_name' => app(InventoryAccess::class)->allows($actor, 'events.view') ? $event->client_name : null, 'event_date' => $event->event_date, 'required' => $r['required'], 'reserved' => $r['reserved'], 'delivered' => $r['delivered'], 'missing' => $missing];
            }
        }
        $products = Product::where('active', true)->where('tracks_inventory', true)->orderBy('name')->get();
        app(ProductMatcherService::class)->loadAttributes($products);
        $context = app(InventoryAvailabilityService::class)->context($location, null, null, $products->pluck('id'));
        $rows = [];
        foreach ($products as $p) {
            $stock = app(InventoryAvailabilityService::class)->stock($p, $location, demandProjection: [], context: $context);
            $demand = $totals[$p->id] ?? ['pending_demand' => 0, 'missing' => 0, 'events' => [], 'next_event_date' => null];
            // Reserved units are already backed by physical stock. Add the deficit once,
            // Free units can cover missing demand; subtract them once from the target.
            $suggested = round(max(0, $demand['missing'] + $stock['minimum_stock'] - $stock['available_stock']), 3);
            if ($suggested <= 0 && $demand['pending_demand'] <= 0) {
                continue;
            }
            $rows[] = ['product_id' => $p->id, 'name' => $p->display_name, 'unit' => $p->unit, 'location_id' => $location, 'stock_registration' => $stock['stock_registration'], 'physical_stock_known' => $stock['physical_stock_known'], 'physical_stock' => $stock['physical_stock'], 'available_stock' => $stock['available_stock'], 'reserved_stock' => $stock['reserved_stock'], 'minimum_stock' => $stock['minimum_stock'], 'incoming_stock' => $stock['incoming_stock'], 'in_transit_stock' => $stock['in_transit_stock'], 'suggested_restock' => $suggested] + $demand;
        }

        return ['from' => $from, 'to' => $to, 'location_id' => $location, 'products' => $rows, 'unresolved_requirements' => $unresolved, 'policy' => (array) app(InventorySupplyService::class)->policy()];
    }

    public function reconcile(User $actor, ?int $location): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.view');
        $location = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->location($actor, $location);
        $rows = [];
        $touch = function ($product, $at) use (&$rows, $location) {
            if ($at === null || ($location && (int) $at !== $location)) {
                return null;
            }$key = $product.':'.$at;
            $rows[$key] ??= ['product_id' => (int) $product, 'location_id' => (int) $at, 'physical' => 0.0, 'ledger' => 0.0, 'reserved' => 0.0];

            return $key;
        };
        foreach (DB::table('inventory_balances')->when($location, fn ($q) => $q->where('location_id', $location))->get() as $b) {
            $key = $touch($b->product_id, $b->location_id);
            $rows[$key]['physical'] = (float) $b->quantity;
        }
        foreach (DB::table('inventory_movements')->when($location, fn ($q) => $q->where(fn ($q) => $q->where('from_location_id', $location)->orWhere('to_location_id', $location)))->get() as $m) {
            foreach (['from_location_id' => -1, 'to_location_id' => 1] as $field => $sign) {
                $key = $touch($m->product_id, $m->$field);
                if ($key !== null) {
                    $rows[$key]['ledger'] += $sign * (float) $m->quantity;
                }
            }
        }
        foreach (DB::table('requirement_allocations')->whereIn('status', ['reserved', 'picked'])->when($location, fn ($q) => $q->where('warehouse_location_id', $location))->get() as $a) {
            $key = $touch($a->product_id, $a->warehouse_location_id);
            $rows[$key]['reserved'] += (float) $a->quantity;
        }
        $issues = array_values(array_filter($rows, fn ($r) => abs($r['ledger'] - $r['physical']) > .0001 || $r['reserved'] > $r['physical'] + .0001 || $r['physical'] < 0));

        return ['consistent' => count($issues) === 0, 'checked_balances' => count($rows), 'issues' => $issues, 'read_only' => true];
    }
}
