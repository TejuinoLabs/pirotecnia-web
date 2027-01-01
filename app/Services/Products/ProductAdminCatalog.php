<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Administrative projection only: operational tables remain authoritative. */
class ProductAdminCatalog
{
    public function options(User $actor): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.view');

        $summary = Product::whereNull('catalog_parent_id')->selectRaw('COUNT(*) as total, COALESCE(SUM(CASE WHEN active = 1 THEN 1 ELSE 0 END), 0) as active_count')->first();

        return ['inventory_locations' => app(\App\Services\Inventory\CatalogStockBatch::class)->locations($actor), 'summary' => ['total' => (int) $summary->total, 'active' => (int) $summary->active_count, 'inactive' => (int) $summary->total - (int) $summary->active_count], 'categories' => DB::table('categories')->orderBy('name')->get(['id', 'name']), 'families' => DB::table('product_families')->orderBy('name')->get(['id', 'name', 'active'])];
    }

    private function priceState()
    {
        // Same eligible prices as the canonical matrix: actual client types, positive MXN.
        return DB::table('product_presentations as v')->join('products as s', 's.id', '=', 'v.inventory_product_id')
            ->crossJoin('client_types as t')->leftJoin('price_list_items as i', fn ($j) => $j->on('i.product_presentetion_id', '=', 'v.id')->on('i.client_type_id', '=', 't.id'))
            ->whereColumn('v.product_id', 'products.id')->where('v.is_active', true)->where('s.is_sellable', true)
            ->selectRaw("CASE WHEN COUNT(*)=0 THEN 'unconfigured' WHEN SUM(CASE WHEN i.price>0 AND i.currency='MXN' THEN 1 ELSE 0 END)=COUNT(*) THEN 'complete' WHEN SUM(CASE WHEN i.price>0 AND i.currency='MXN' THEN 1 ELSE 0 END)=0 THEN 'unconfigured' ELSE 'partial' END");
    }

    public function page(User $actor, array $input)
    {
        app(InventoryAccess::class)->authorize($actor, 'products.view');
        $f = Validator::make($input, ['record_miss' => ['sometimes', 'boolean'], 'q' => ['nullable', 'string', 'max:255'], 'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'sales_group' => ['nullable', 'in:toy,event,unclassified'], 'family_id' => ['nullable', 'integer', 'exists:product_families,id'], 'active' => ['nullable', 'in:0,1'], 'presentation_state' => ['nullable', 'in:missing,registered'], 'price_state' => ['nullable', 'in:complete,partial,unconfigured'], 'stock_state' => ['nullable', 'in:positive'], 'sort' => ['nullable', 'in:name,sku,category,sales_group,active,presentations,prices'], 'direction' => ['nullable', 'in:asc,desc'], 'per_page' => ['nullable', 'integer', 'in:15,30,50'], 'page' => ['nullable', 'integer', 'min:1']])->validate();
        $canPrices = app(InventoryAccess::class)->allows($actor, 'prices.view');
        $canStock = app(InventoryAccess::class)->allows($actor, 'inventory.view');
        abort_if(! $canStock && ! empty($f['stock_state']), 403);
        abort_if(! $canPrices && (! empty($f['price_state']) || ($f['sort'] ?? '') === 'prices'), 403);
        $q = Product::query()->whereNull('catalog_parent_id')
            ->leftJoin('categories as c', 'c.id', '=', 'products.category_id')->select('products.*', 'c.name as category_name')
            ->selectRaw("COALESCE(NULLIF(products.catalog_name,''),products.name) as admin_name")
            ->selectSub(DB::table('product_presentations as v')->whereColumn('v.product_id', 'products.id')->selectRaw('COUNT(*)'), 'presentation_count');
        if ($canPrices) {
            $q->selectSub($this->priceState(), 'price_state');
        }
        if (isset($f['active'])) {
            $q->where('products.active', (bool) $f['active']);
        }
        if (! empty($f['presentation_state'])) {
            $presentations = fn ($s) => $s->selectRaw('1')->from('product_presentations as v')->whereColumn('v.product_id', 'products.id');
            $f['presentation_state'] === 'missing' ? $q->whereNotExists($presentations) : $q->whereExists($presentations);
        }
        if (! empty($f['category_id'])) {
            $q->where('products.category_id', $f['category_id']);
        }
        if (isset($f['sales_group'])) {
            $q->where('products.sales_group', $f['sales_group']);
        }
        if (! empty($f['family_id'])) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('product_family_product as fp')->whereColumn('fp.product_id', 'products.id')->where('fp.family_id', $f['family_id']));
        }
        if (! empty($f['price_state'])) {
            $s = $this->priceState();
            $q->whereRaw('('.$s->toSql().') = ?', [...$s->getBindings(), $f['price_state']]);
        }
        if (($f['stock_state'] ?? '') === 'positive') {
            $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
            $locationIds = $scope->restricted($actor) ? $scope->ids($actor) : null;
            $q->whereExists(function ($stock) use ($locationIds) {
                $stock->selectRaw('1')->from('products as stock_reference')
                    ->join('inventory_balances as stock_balance', 'stock_balance.product_id', '=', 'stock_reference.id')
                    ->join('inventory_locations as stock_location', 'stock_location.id', '=', 'stock_balance.location_id')
                    ->where(fn ($reference) => $reference->whereColumn('stock_reference.id', 'products.id')->orWhereColumn('stock_reference.catalog_parent_id', 'products.id'))
                    ->where('stock_reference.tracks_inventory', true)
                    ->where('stock_location.type', 'warehouse')->where('stock_location.active', true)
                    ->when($locationIds !== null, fn ($query) => $query->whereIn('stock_balance.location_id', $locationIds))
                    ->groupBy('stock_reference.id')->havingRaw('SUM(stock_balance.quantity) > 0');
            });
        }
        $q = app(ProductSearch::class)->apply($q, $f['q'] ?? '', true, ! empty($f['record_miss']));
        $sort = ['name' => 'admin_name', 'sku' => 'products.sku', 'category' => 'c.name', 'sales_group' => 'products.sales_group', 'active' => 'products.active', 'presentations' => 'presentation_count', 'prices' => 'price_state'][$f['sort'] ?? 'name'];
        $page = $q->reorder()->orderBy($sort, $f['direction'] ?? 'asc')->orderBy('products.id')->paginate((int) ($f['per_page'] ?? 30))->withQueryString();
        $roots = $page->getCollection();
        $ids = $roots->pluck('id');
        $publications = DB::table('public_catalog_entries')->whereIn('product_id', $ids)->get()->keyBy('product_id');
        $publicCatalog = app(\App\Services\PublicCatalog\PublicCatalogService::class);
        $publicVisible = $publicCatalog->settings()['enabled'] ? $publicCatalog->publishedEntries()->whereIn('product_id', $ids)->pluck('product_id')->all() : [];
        $families = $this->families($ids);
        $presentations = DB::table('product_presentations')->whereIn('product_id', $ids)->orderBy('id')->get(['id', 'product_id', 'inventory_product_id', 'name', 'sku', 'is_active'])->groupBy('product_id');
        $members = Product::whereIn('id', $ids)->orWhereIn('catalog_parent_id', $ids)->get()->groupBy(fn ($p) => $p->catalog_parent_id ?: $p->id);
        $photoSources = app(\App\Services\Admin\AdminMediaService::class)->productPhotoSources($roots);
        $photos = app(\App\Services\Admin\AdminMediaService::class)->presentMany($photoSources);
        $priceCounts = $canPrices ? DB::table('product_presentations as v')->join('products as s', 's.id', '=', 'v.inventory_product_id')->crossJoin('client_types as t')->leftJoin('price_list_items as i', fn ($j) => $j->on('i.product_presentetion_id', '=', 'v.id')->on('i.client_type_id', '=', 't.id'))->whereIn('v.product_id', $ids)->where('v.is_active', true)->where('s.is_sellable', true)->groupBy('v.product_id')->selectRaw('v.product_id, COUNT(*) as expected, SUM(CASE WHEN i.price=0 THEN 1 ELSE 0 END) as zeros')->get()->keyBy('product_id') : collect();
        $all = $members->flatten();
        $context = null;
        if ($canStock && $all->isNotEmpty()) {
            app(\App\Services\Inventory\ProductMatcherService::class)->loadAttributes($all);
            $context = app(InventoryAvailabilityService::class)->context(productIds: $all->pluck('id'));
        }

        return $page->through(function ($p) use ($families, $presentations, $members, $canStock, $context, $photos, $photoSources, $priceCounts, $publications, $publicVisible) {
            $fs = $families[$p->id] ?? collect();

            return ['id' => $p->id, 'name' => $p->admin_name, 'sku' => $p->sku, 'image_url' => $photos[$photoSources[$p->id] ?? ''] ?? null, 'sales_group' => $p->sales_group, 'category_id' => $p->category_id, 'category_name' => $p->category_name, 'families' => $fs->values(), 'presentations' => ($presentations[$p->id] ?? collect())->values(), 'presentation_count' => (int) $p->presentation_count, 'price_state' => $p->price_state ?? 'restricted', 'zero_prices' => (int) ($priceCounts[$p->id]->zeros ?? 0), 'price_applicable' => (bool) $p->is_sellable || isset($priceCounts[$p->id]), 'active' => (bool) $p->active, 'publication_state' => $publications[$p->id]->publication_state ?? 'draft', 'public_visible' => in_array($p->id, $publicVisible), 'version' => $this->version($p, $fs, $publications[$p->id] ?? null),
                'inventory' => $canStock ? ($members[$p->id] ?? collect())->map(function ($s) use ($context) {
                    $stock = app(InventoryAvailabilityService::class)->stock($s, demandProjection: [], context: $context);

                    return ['id' => $s->id, 'sku' => $s->sku, 'unit' => $s->unit, 'registration' => $stock['stock_registration'], 'physical' => $stock['physical_stock'], 'pending' => $stock['needs_reconciliation'], 'initial_balance_pending' => $stock['initial_balance_pending']];
                })->values() : null];
        });
    }

    private function families($ids)
    {
        return DB::table('product_family_product as fp')->join('product_families as f', 'f.id', '=', 'fp.family_id')->whereIn('fp.product_id', $ids)->orderBy('f.id')->get(['fp.product_id', 'f.id', 'f.name'])->groupBy('product_id');
    }

    private function version(Product $p, $families, ?object $publication = null): string
    {
        return hash('sha256', json_encode([$p->getRawOriginal('updated_at'), (int) $p->category_id, (string) $p->sales_group, (bool) $p->active, $families->pluck('id')->map(fn ($id) => (int) $id)->all(), $publication]));
    }

    public function selection(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        $v = Validator::make($input, ['product_ids' => ['required', 'array', 'min:1', 'max:200'], 'product_ids.*' => ['required', 'integer', 'distinct', 'exists:products,id']])->validate();
        $products = Product::whereIn('id', $v['product_ids'])->whereNull('catalog_parent_id')->orderBy('id')->get();
        abort_unless($products->count() === count($v['product_ids']), 422, 'Selecciona productos principales del catálogo.');

        return [$products, $v['product_ids']];
    }

    public function bulk(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        $v = Validator::make($input, ['request_id' => ['required', 'uuid'], 'action' => ['required', 'in:family,family_remove,category,sales_group,activate,deactivate,publish,unpublish'], 'product_ids' => ['required', 'array', 'min:1', 'max:200'], 'product_ids.*' => ['integer', 'distinct', 'exists:products,id'], 'versions' => ['required', 'array'], 'versions.*' => ['required', 'string', 'size:64'], 'family_ids' => ['required_if:action,family,family_remove', 'array', 'min:1', 'max:100'], 'family_ids.*' => ['integer', 'distinct', 'exists:product_families,id'], 'sales_group' => ['required_if:action,sales_group', 'in:toy,event,unclassified'], 'publication_confirmed' => ['required_if:action,publish,unpublish', 'accepted_if:action,publish,unpublish'], 'category_id' => ['present_if:action,category', 'nullable', 'integer', 'exists:categories,id']])->validate();

        if (in_array($v['action'], ['publish', 'unpublish'], true)) {
            app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        }

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'catalog:admin:bulk', $v, function () use ($actor, $v) {
            [$products,$ids] = $this->selection($actor, $v);
            $products = Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $publications = DB::table('public_catalog_entries')->whereIn('product_id', $ids)->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
            $families = $this->families($ids);
            foreach ($products as $p) {
                abort_unless(isset($v['versions'][$p->id]) && hash_equals($this->version($p, $families[$p->id] ?? collect(), $publications[$p->id] ?? null), (string) $v['versions'][$p->id]), 409, 'La selección cambió. Actualiza la tabla y vuelve a seleccionarla.');
            }
            if (in_array($v['action'], ['publish', 'unpublish'], true)) {
                foreach ($products as $product) {
                    app(\App\Services\PublicCatalog\PublicCatalogService::class)->setPublicationState($actor, $product->id, ['publication_state' => $v['action'] === 'publish' ? 'published' : 'unpublished', 'publication_confirmed' => $v['publication_confirmed']]);
                }
            } elseif (in_array($v['action'], ['family', 'family_remove'], true)) {
                foreach ($v['family_ids'] as $family) {
                    app(ProductSearchCatalog::class)->assign($actor, ['product_ids' => $ids, 'family_id' => $family, 'remove' => $v['action'] === 'family_remove']);
                }
            } else {
                foreach ($products as $p) {
                    if ($v['action'] === 'activate') {
                        app(ProductAuthoringService::class)->validateSection($actor, 'general', ['name' => $p->name, 'product_role_id' => $p->product_role_id, 'unit' => $p->unit], $p->id);
                    }
                    app(ProductCatalogService::class)->save(match ($v['action']) {
                        'category' => ['category_id' => $v['category_id']],
                        'sales_group' => ['sales_group' => $v['sales_group']],
                        default => ['active' => $v['action'] === 'activate'],
                    }, $actor->id, $p->id);
                }
            }

            return ['updated' => count($ids), 'action' => $v['action']];
        });
    }
}
