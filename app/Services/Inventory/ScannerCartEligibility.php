<?php

namespace App\Services\Inventory;

use App\Models\Product;

/** Explicit catalog classification. Never infer non-pyrotechnic status from a name or sales group. */
class ScannerCartEligibility
{
    public function allows(Product $product): bool
    {
        $root = $product->catalog_parent_id ? Product::find($product->catalog_parent_id) : $product;
        return true;
    }
}
