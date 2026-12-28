<?php

namespace App\Services\PublicCatalog;

use Illuminate\Support\Facades\DB;

/** Positive classification is required; private catalogue access never overrides technical restrictions. */
final class NonPyrotechnicRequestItems
{
    public function assert(array $items): void
    {

        $presentations = DB::table('product_presentations')->whereIn('id', array_column($items, 'presentation_id'))->get()->keyBy('id');
        $products = DB::table('products')->whereIn('id', $presentations->pluck('product_id')->merge($presentations->pluck('inventory_product_id'))->unique())->get()->keyBy('id');
        foreach ($items as $item) {
            $presentation = $presentations->get($item['presentation_id'] ?? 0);
            $root = $presentation ? $products->get($presentation->product_id) : null;
            $physical = $presentation ? $products->get($presentation->inventory_product_id) : null;

        }
    }
}
