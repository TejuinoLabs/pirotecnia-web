<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Products\ProductAdminCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Operational stock capture from the existing catalog selection, on the actual stock references. */
final class CatalogStockBatch
{
    public function locations(User $actor): array
    {
        if (! app(InventoryAccess::class)->allows($actor, 'inventory.view')) {
            return [];
        }

        return app(\App\Services\AuthorizationScopes\WarehouseScope::class)->locations($actor, DB::table('inventory_locations')->whereIn('id', app(InventoryAccess::class)->warehouseIds($actor))->where('active', true)->whereIn('type', ['warehouse', 'stand']))->orderBy('name')->get(['id', 'name', 'type'])->all();
    }

    private function authorize(User $actor, int $location, string $mode): void
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        app(InventoryAccess::class)->authorize($actor, 'inventory.view');
        abort_unless(in_array($location, app(InventoryAccess::class)->warehouseIds($actor)), 403, 'No tienes acceso a esa ubicación.');
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, $location);
        app(InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $location));
        if ($mode === 'receipt') {
            app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.entries.record', 'inventory.adjust', $location);
        }
        if ($mode === 'count') {
            app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.quantities.change', 'inventory.adjust', $location);
        }
    }

    private function references(User $actor, array $input): array
    {
        [$roots,$ids] = app(ProductAdminCatalog::class)->selection($actor, $input);
        $presentations = DB::table('product_presentations')->whereIn('product_id', $ids)->orderBy('id')->get();
        $references = [];
        foreach ($roots as $root) {
            $variants = $presentations->where('product_id', $root->id);
            if ($variants->isEmpty()) {
                $references[$root->id] = ['root_id' => $root->id, 'presentation' => $root->unit];
            }
            foreach ($variants->where('is_active', true) as $variant) {
                if ($variant->inventory_product_id) {
                    $references[$variant->inventory_product_id] ??= ['root_id' => $root->id, 'presentation' => $variant->name];
                }
            }
        }
        InventoryData::assert(count($references) <= 500, 'Selecciona menos productos; hay más de 500 referencias de inventario.');

        return $references;
    }

    private function version(Product $product, ?object $balance): string
    {
        return hash('sha256', json_encode([$product->id, $product->tracks_inventory, $product->active, $product->getRawOriginal('updated_at'), $balance?->id, $balance?->quantity, (bool) ($balance->initial_balance_pending ?? false), $balance?->updated_at], JSON_THROW_ON_ERROR));
    }

    public function preview(User $actor, array $input): array
    {
        $v = Validator::make($input, ['location_id' => 'required|integer|exists:inventory_locations,id', 'mode' => 'required|in:enable,receipt,count'])->validate();
        $this->authorize($actor, (int) $v['location_id'], $v['mode']);
        $refs = $this->references($actor, $input);
        $balances = DB::table('inventory_balances')->where('location_id', $v['location_id'])->whereIn('product_id', array_keys($refs))->get()->keyBy('product_id');
        $rows = Product::whereIn('id', array_keys($refs))->orderBy('name')->get()->map(function ($p) use ($refs, $balances) {
            $b = $balances[$p->id] ?? null;

            return ['product_id' => $p->id, 'root_id' => $refs[$p->id]['root_id'], 'name' => $p->display_name, 'sku' => $p->sku, 'presentation' => $refs[$p->id]['presentation'], 'unit' => $p->unit, 'tracks_inventory' => (bool) $p->tracks_inventory, 'quantity' => $b ? (string) $b->quantity : null, 'initial_balance_pending' => ! $b || (bool) $b->initial_balance_pending, 'version' => $this->version($p, $b), 'eligible' => (bool) $p->active && ! $p->tracks_individual_assets && ! $p->hybrid_asset_tracking];
        })->all();

        return ['rows' => $rows, 'location_id' => (int) $v['location_id'], 'mode' => $v['mode']];
    }

    public function confirm(User $actor, array $input): array
    {
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'location_id' => 'required|integer|exists:inventory_locations,id', 'mode' => 'required|in:enable,receipt,count', 'notes' => 'required|string|min:3|max:1000', 'rows' => 'required|array|list|min:1|max:500', 'rows.*.product_id' => 'required|integer|distinct|exists:products,id', 'rows.*.version' => 'required|string|size:64', 'rows.*.quantity' => 'required_unless:mode,enable|nullable|numeric|min:0|decimal:0,3'])->validate();
        $this->authorize($actor, (int) $v['location_id'], $v['mode']);
        // Include the selection in the idempotent payload; never replace a lost response with a new operation.
        $v['product_ids'] = Validator::make($input, ['product_ids' => 'required|array|min:1|max:200', 'product_ids.*' => 'required|integer|distinct'])->validate()['product_ids'];

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'catalog:stock-batch', $v, function () use ($actor, $v) {
            $refs = $this->references($actor, $v);
            $ids = array_column($v['rows'], 'product_id');
            InventoryData::assert(! array_diff($ids, array_keys($refs)), 'Una referencia no pertenece a los productos seleccionados.');
            $products = Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $balances = DB::table('inventory_balances')->where('location_id', $v['location_id'])->whereIn('product_id', $ids)->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
            $result = [];
            foreach (collect($v['rows'])->sortBy('product_id') as $row) {
                $p = $products[$row['product_id']];
                $b = $balances[$p->id] ?? null;
                abort_unless(hash_equals($this->version($p, $b), $row['version']), 409, $p->display_name.': las existencias o el producto cambiaron. Vuelve a revisar las cantidades.');
                InventoryData::assert($p->active && ! $p->tracks_individual_assets && ! $p->hybrid_asset_tracking, 'Este artículo requiere identificación individual o revisión de su modalidad de inventario.');
                $before = (string) ($b->quantity ?? '0');
                $pending = ! $b || (bool) $b->initial_balance_pending;
                $wasTracked = (bool) $p->tracks_inventory;
                $p->forceFill(['tracks_inventory' => true])->save();
                if ($v['mode'] === 'receipt') {
                    $milli = Fixed::parse((string) $row['quantity'], 3);
                    InventoryData::assert($milli > 0, 'La cantidad recibida debe ser mayor que cero.');
                    app(InventoryMovementService::class)->record($p->id, $milli / 1000, null, (int) $v['location_id'], 'adjustment_in', $actor->id, $v['notes'], 'catalog_receipt', null, 'Recepción de mercancía');
                    if ($pending) {
                        DB::table('inventory_balances')->where('product_id', $p->id)->where('location_id', $v['location_id'])->update(['initial_balance_pending' => true]);
                    }
                } elseif ($v['mode'] === 'count') {
                    app(InventoryMovementService::class)->count(['product_id' => $p->id, 'location_id' => $v['location_id'], 'quantity' => (string) $row['quantity'], 'expected_quantity' => $before, 'purpose' => 'correction', 'notes' => $v['notes']], $actor->id);
                    $pending = false;
                }
                $after = DB::table('inventory_balances')->where('product_id', $p->id)->where('location_id', $v['location_id'])->value('quantity');
                $result[] = ['product_id' => $p->id, 'before' => $b ? $before : null, 'after' => $after, 'initial_balance_pending' => $pending, 'tracking_enabled' => ! $wasTracked];
                app(AuditService::class)->record($actor->id, 'catalog_stock_batch', 'product', $p->id, ['request_id' => $v['request_id'], 'mode' => $v['mode'], 'location_id' => $v['location_id'], 'before' => $b ? $before : null, 'after' => $after, 'initial_balance_pending' => $pending, 'tracking_enabled' => ! $wasTracked]);
            }

            return ['updated' => count($result), 'mode' => $v['mode'], 'rows' => $result];
        });
    }
}
