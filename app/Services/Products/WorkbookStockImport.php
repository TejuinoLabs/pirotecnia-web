<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryLocationService;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;

class WorkbookStockImport
{
    public function authorize(User $actor, int $location): void
    {
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.quantities.change', 'inventory.adjust', $location);
        app(InventoryAccess::class)->authorize($actor, 'inventory.adjust');
        app(WarehouseScope::class)->assert($actor, $location);
        app(InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $location));
    }

    public function snapshot(?int $productId, int $location): array
    {
        $product = $productId ? Product::findOrFail($productId) : null;
        if ($product) {
            $this->eligible($product);
        }
        $balance = $productId ? DB::table('inventory_balances')->where('product_id', $productId)->where('location_id', $location)->first() : null;

        return ['quantity' => (string) ($balance->quantity ?? '0'), 'version' => $this->version($product, $balance)];
    }

    public function apply(User $actor, int $productId, int $location, array $entry): void
    {
        $product = Product::whereKey($productId)->lockForUpdate()->firstOrFail();
        $this->eligible($product);
        $balance = DB::table('inventory_balances')->where('product_id', $productId)->where('location_id', $location)->lockForUpdate()->first();
        if (empty($entry['new_product'])) {
            abort_unless(hash_equals($entry['stock']['version'], $this->version($product, $balance)), 409, 'Las existencias o su modalidad cambiaron desde la revisión. Revisa nuevamente el archivo.');
        }
        app(InventoryMovementService::class)->count(['product_id' => $productId, 'location_id' => $location,
            'quantity' => $entry['stock']['quantity'], 'expected_quantity' => $entry['stock']['previous_quantity'],
            'purpose' => 'correction', 'notes' => 'Importación control de polvorín · fila '.$entry['row'].' · '.$entry['name']], $actor->id);
    }

    private function eligible(Product $product): void
    {
        InventoryData::assert($product->tracks_inventory && ! $product->tracks_individual_assets && ! $product->hybrid_asset_tracking,
            'El artículo '.$product->name.' debe controlar inventario por cantidad. Los activos identificados requieren su captura individual.');
    }

    private function version(?Product $product, ?object $balance): string
    {
        return hash('sha256', json_encode([$product?->tracks_inventory, $product?->tracks_individual_assets, $product?->hybrid_asset_tracking,
            $balance?->id, (string) ($balance->quantity ?? '0'), $balance?->initial_balance_pending, $balance?->updated_at], JSON_THROW_ON_ERROR));
    }
}
