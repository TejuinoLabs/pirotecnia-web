<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class Inventory extends Model
{
    const MAX_STOCK = 1000;

    const MIN_STOCK = 10;

    use HasFactory;

    public function products(): MorphToMany
    {
        return $this->morphToMany(Product::class, 'productable')->withPivot(['quantity', 'price', 'check_employee', 'check_almacen'])->withTimestamps();
    }

    public static function updateQuantityProducts($event)
    {
        // Compatibility adapter: assigning or queueing an event is never a physical delivery.
        // Existing pivots remain untouched; the confirmed dispatch is the only stock exit.

    }

    public static function reservedQuantityForProduct(int $productId): float
    {
        return (float) (self::stockForProduct($productId)['reserved_stock'] ?? 0);
    }

    public static function availableQuantityForProduct(int $productId): float
    {
        return (float) (self::stockForProduct($productId)['available_stock'] ?? 0);
    }

    private static function stockForProduct(int $productId): array
    {
        $product = Product::find($productId);

        return $product ? app(\App\Services\Inventory\InventoryAvailabilityService::class)->stock($product, demandProjection: []) : [];
    }
}
