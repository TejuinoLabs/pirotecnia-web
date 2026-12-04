<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Services\Inventory\InventoryData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductCatalogGrouping
{
    public function ready(): bool
    {
        return Schema::hasColumn('products', 'catalog_parent_id');
    }

    public function attach(array $items, array $stockIds, ?string $repairId = null): array
    {
        $result = [];
        foreach (collect($items)->groupBy('handle') as $handle => $variants) {
            $ids = $variants->map(fn ($i) => $stockIds[$i['ref']])->all();
            $parent = DB::table('products')->where('catalog_handle', $handle)->value('id') ?? min($ids);
            $parentRow = Product::findOrFail($parent);
            InventoryData::assert(! $parentRow->catalog_parent_id, 'El principal propuesto ya pertenece a otro producto.');
            $this->updateIfChanged('products', $parent, ['catalog_handle' => $handle, 'catalog_name' => $variants->first()['base_name'], 'catalog_parent_id' => null, 'catalog_archived_at' => null]);
            foreach ($variants as $item) {
                $id = $stockIds[$item['ref']];
                $p = Product::findOrFail($id);
                $meta = DB::table('product_csv_variants')->where('product_id', $id)->first();
                InventoryData::assert($meta && $meta->reference === $item['ref'] && $meta->handle === $handle, 'Los metadatos de la presentación no coinciden con su REF y Handle.');
                if ($id !== $parent) {
                    InventoryData::assert(! $p->catalog_parent_id || (int) $p->catalog_parent_id === (int) $parent, 'La referencia pertenece a otro principal.');
                    $this->updateIfChanged('products', $id, ['catalog_parent_id' => $parent, 'catalog_archived_at' => $p->catalog_archived_at ?? now()->toDateTimeString()]);
                }
                $previousMapping = DB::table('product_catalog_mappings')->where('legacy_product_id', $id)->first();
                $existing = DB::table('product_presentations')->where('inventory_product_id', $id)->orWhere('sku', $item['ref'])->first();
                InventoryData::assert(! $existing || ((int) $existing->product_id === (int) $parent && (int) $existing->inventory_product_id === $id), 'REF en conflicto con otra presentación existente.');
                $values = ['product_id' => $parent, 'inventory_product_id' => $id, 'name' => $this->label($item), 'sku' => $item['ref'], 'barcode' => $meta->barcode ?? '', 'multiplier_to_base' => $existing->multiplier_to_base ?? 1, 'inventory_mode' => $existing->inventory_mode ?? 'independent', 'equivalence_verified' => (bool) ($existing->equivalence_verified ?? false), 'price' => $p->sale_price, 'cost' => $p->purchase_cost, 'is_active' => $existing && ! ($previousMapping && ! $previousMapping->active && $meta->presentation_id === null) ? (bool) $existing->is_active : (bool) $p->active];
                $presentation = $existing ? $existing->id : InventoryData::insert('product_presentations', $values);
                if ($existing) {
                    $this->updateIfChanged('product_presentations', $presentation, $values);
                }
                $this->updateIfChanged('product_csv_variants', $meta->id, ['presentation_id' => $presentation]);
                $mapping = DB::table('product_catalog_mappings')->where('legacy_product_id', $id)->first();
                $map = ['legacy_product_id' => $id, 'catalog_product_id' => $parent, 'presentation_id' => $presentation, 'reference' => $item['ref'], 'handle' => $handle, 'active' => true];
                if ($mapping) {
                    if ($repairId && ! $mapping->active) {
                        $map['repair_id'] = $repairId;
                    }
                    $this->updateIfChanged('product_catalog_mappings', $mapping->id, $map);
                } else {
                    InventoryData::insert('product_catalog_mappings', $map + ['repair_id' => $repairId]);
                }
                $result[$item['ref']] = ['product_id' => $parent, 'presentation_id' => $presentation, 'inventory_product_id' => $id];
            }
        }

        return $result;
    }

    public function label(array $item): string
    {
        return implode(' / ', array_values(array_filter(array_column($item['options'], 'value'), fn ($v) => $v !== ''))) ?: 'Presentación estándar';
    }

    private function updateIfChanged(string $table, int $id, array $values): void
    {
        $old = DB::table($table)->where('id', $id)->first();
        $dirty = [];
        foreach ($values as $k => $v) {
            if (is_bool($v) ? (bool) ($old->$k ?? false) !== $v : (string) ($old->$k ?? '') !== (string) ($v ?? '')) {
                $dirty[$k] = $v;
            }
        }if ($dirty) {
            InventoryData::update($table, $id, $dirty);
        }
    }
}
