<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Support\Facades\DB;

class ProductCsvExport
{
    public function rows(User $actor, ?int $location = null): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        if ($location !== null) {
            app(InventoryAccess::class)->authorize($actor, 'inventory.view');
            app(WarehouseScope::class)->assert($actor, $location);
            app(\App\Services\Inventory\InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $location));
        }

        return app(InventoryTransaction::class)->run(function () use ($actor, $location) {
            $products = Product::orderBy('id')->get()->keyBy('id');
            $metadata = DB::table('product_csv_variants')->whereIn('product_id', $products->keys())->get()->keyBy('product_id');
            foreach ($products as $id => $p) {
                if (! isset($metadata[$id]) && (string) $p->sku === '') {
                    // Export identity is durable without changing the catalog's SKU or inventing a product.
                    $ref = app(\App\Services\Inventory\ProductCatalogService::class)->generateSku();
                    DB::table('product_csv_variants')->insert(['product_id' => $id, 'reference' => $ref, 'handle' => 'product-'.$id, 'base_name' => $p->name, 'sold_by_weight' => in_array(mb_strtolower($p->unit), ['kg', 'kilogramo', 'kilogramos'], true), 'options' => '[]', 'barcode' => null, 'position' => $id, 'created_at' => now(), 'updated_at' => now()]);
                    app(AuditService::class)->record($actor->id, 'product_csv_identity_created', 'product', $id, ['reference' => $ref]);
                }
            }
            $metadata = DB::table('product_csv_variants')->whereIn('product_id', $products->keys())->get()->keyBy('product_id');
            foreach ($products as $id => $p) {
                if (! isset($metadata[$id])) {
                    $metadata[$id] = (object) ['reference' => $p->sku, 'handle' => 'product-'.$id, 'base_name' => $p->name, 'sold_by_weight' => in_array(mb_strtolower($p->unit), ['kg', 'kilogramo', 'kilogramos'], true), 'options' => '[]', 'barcode' => null, 'position' => $id];
                }
            }
            $categories = DB::table('categories')->pluck('name', 'id');
            $balances = $location ? DB::table('inventory_balances')->where('location_id', $location)->pluck('quantity', 'product_id') : collect();
            $minimums = $location ? DB::table('inventory_stock_policies')->where('location_id', $location)->pluck('minimum_stock', 'product_id') : collect();
            $recipes = DB::table('productables')->where('productable_type', Product::class)->orderBy('product_id')->get()->groupBy('productable_id');
            $groups = [];
            $rows = [];
            foreach ($products as $id => $p) {
                $m = $metadata[$id];
                $options = InventoryData::json($m->options);
                for ($i = count($options); $i < 3; $i++) {
                    $options[] = ['name' => '', 'value' => ''];
                }
                $base = $p->name === app(ProductCsvFormat::class)->label($m->base_name, $options) ? $m->base_name : $p->name;
                $root = $products[$p->catalog_parent_id ?? null] ?? $p;
                if ($root->catalog_handle && $root->catalog_name) {
                    $base = $root->catalog_name;
                }
                $category = $categories[$root->category_id] ?? '';
                $description = $root->description;
                $signature = json_encode([$base, $category, (string) $description], JSON_THROW_ON_ERROR);
                $handle = $m->handle;
                if (isset($groups[$handle]) && $groups[$handle] !== $signature) {
                    $handle = mb_substr($handle, 0, 190).'-'.$id;
                }
                $parent = ! isset($groups[$handle]);
                $groups[$handle] = $signature;
                $row = [$handle, $p->sku ?: $m->reference, $parent ? $base : '', $parent ? $category : '', $parent ? $description : '', $m->sold_by_weight ? 'Y' : 'N'];
                for ($i = 0; $i < 3; $i++) {
                    $row[] = $options[$i]['name'];
                    $row[] = $options[$i]['value'];
                }
                $row[] = self::decimal($p->purchase_cost, 2);
                $row[] = $m->barcode ?? '';
                $row[] = '';
                $row[] = '';
                $row[] = $p->tracks_inventory ? 'Y' : 'N';
                $row[] = $p->active && $p->is_sellable ? 'Y' : 'N';
                $row[] = self::decimal($p->sale_price, 2);
                $row[] = $location && $p->tracks_inventory ? self::decimal($balances[$id] ?? 0, 3) : '';
                $row[] = $location && $p->tracks_inventory ? self::decimal($minimums[$id] ?? $p->minimum_stock, 3) : '';
                $components = $recipes[$id] ?? collect();
                if ($components->isEmpty()) {
                    $rows[] = $row;

                    continue;
                }
                foreach ($components as $index => $component) {
                    $child = $products[$component->product_id] ?? null;
                    InventoryData::assert($child !== null, 'La composición contiene un producto no disponible.');
                    $componentRow = $index === 0 ? $row : array_fill(0, 21, '');
                    $componentRow[0] = $handle;
                    $componentRow[1] = $p->sku ?: $m->reference;
                    $componentRow[14] = $child->sku ?: $metadata[$child->id]->reference;
                    $componentRow[15] = self::decimal($component->quantity, 3);
                    $rows[] = $componentRow;
                }
            }
            $grouped = [];
            foreach ($rows as $row) {
                $grouped[$row[0]][] = $row;
            }

            return array_merge([], ...array_values($grouped));
        });
    }

    public function response(User $actor, ?int $location = null)
    {
        $rows = $this->rows($actor, $location);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ProductCsvFormat::HEADERS, ',', '"', '', "\r\n");
            foreach ($rows as $row) {
                foreach ($row as $i => $value) {
                    if (in_array($i, [12, 15, 18, 19, 20], true)) {
                        continue;
                    }if (is_string($value) && preg_match('/^[=+@\-\t\r]/', $value)) {
                        $row[$i] = "'".$value;
                    }
                }fputcsv($out, $row, ',', '"', '', "\r\n");
            }fclose($out);
        }, 'export_items.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private static function decimal(mixed $value, int $scale): string
    {
        return $value === null ? '' : number_format((float) $value, $scale, '.', '');
    }
}
