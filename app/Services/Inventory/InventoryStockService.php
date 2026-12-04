<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class InventoryStockService
{
    public const FIELDS = ['id', 'name', 'sku', 'display_name', 'caliber', 'unit', 'category_id', 'active', 'tracks_inventory', 'is_event_usable', 'requires_document_review', 'tracks_individual_assets'];

    public function page(User $actor, array $input): LengthAwarePaginator
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.view');
        $f = Validator::make($input, ['q' => ['nullable', 'string', 'max:255'], 'inventory_area' => ['nullable', 'in:polvorin,stand,raw_material'], 'location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'], 'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'stock_state' => ['nullable', 'in:available,low,exhausted,reserved,shortage'], 'page' => ['nullable', 'integer', 'min:1']])->validate();
        $location = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->location($actor, isset($f['location_id']) ? (int) $f['location_id'] : null);
        $area = $f['inventory_area'] ?? null;
        if ($area && $location) {
            InventoryData::assert(app(InventoryLocationService::class)->area(InventoryData::get('inventory_locations', $location)) === $area, 'La ubicación no pertenece al área seleccionada.');
        }
        $catalog = Product::when($f['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))->when($f['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$term.'%')->orWhere('sku', 'like', '%'.$term.'%')->orWhere('caliber', 'like', '%'.$term.'%')))->orderBy('name')->orderBy('id')->get();
        $demand = $area === 'stand' ? [] : app(InventoryDemandService::class)->project($location);
        if ($area && $area !== 'stand' && ! $location) {
            $demand = [];
            foreach (DB::table('inventory_locations')->where('inventory_area', $area)->where('active', true)->where('type', 'warehouse')->pluck('id') as $id) {
                foreach (app(InventoryDemandService::class)->project($id) as $product => $quantity) {
                    $demand[$product] = ($demand[$product] ?? 0) + $quantity;
                }
            }
        }
        app(ProductMatcherService::class)->loadAttributes($catalog);
        $context = app(InventoryAvailabilityService::class)->context($location, null, $area, $catalog->pluck('id'));
        $pendingSales = DB::table('sale_stock_reconciliations')->where('status', 'pending')->when($location, fn ($q) => $q->where('location_id', $location))->when($area, fn ($q) => $q->whereIn('location_id', DB::table('inventory_locations')->where('inventory_area', $area)->select('id')))->groupBy('product_id')->selectRaw('product_id, SUM(quantity) as quantity')->pluck('quantity', 'product_id');
        $opened = \Illuminate\Support\Facades\Schema::hasTable('pos_open_stock') ? DB::table('pos_open_stock')->when($location, fn ($q) => $q->where('location_id', $location))->when($area, fn ($q) => $q->whereIn('location_id', DB::table('inventory_locations')->where('inventory_area', $area)->select('id')))->groupBy('product_id')->selectRaw('product_id,SUM(quantity) as quantity')->pluck('quantity', 'product_id') : collect();
        $rows = $catalog->map(fn ($p) => array_merge(collect($p->attributesToArray())->only(self::FIELDS)->all(), ['image_url' => $p->image_url, 'open_stock' => (float) ($opened[$p->id] ?? 0), 'open_unit_name' => $p->open_unit_name, 'pending_sale_stock' => (float) ($pendingSales[$p->id] ?? 0)], app(InventoryAvailabilityService::class)->stock($p, $location, null, null, $demand, $area, $context)))->filter(fn ($p) => match ($f['stock_state'] ?? '') {
            'available' => $p['available_stock'] > 0,'low' => $p['available_stock'] <= $p['minimum_stock'],'exhausted' => $p['available_stock'] <= 0,'reserved' => $p['reserved_stock'] > 0,'shortage' => $p['shortage_stock'] > 0,default => true
        })->values();
        $page = (int) ($f['page'] ?? Paginator::resolveCurrentPage());
        $slice = $rows->slice(($page - 1) * 15, 15)->values()->map(function ($p) {
            $p['image_url'] = app(\App\Services\Admin\AdminMediaService::class)->present($p['image_url']);

            return $p;
        });

        return new LengthAwarePaginator($slice, $rows->count(), 15, $page, ['path' => Paginator::resolveCurrentPath(), 'query' => request()->query()]);
    }
}
