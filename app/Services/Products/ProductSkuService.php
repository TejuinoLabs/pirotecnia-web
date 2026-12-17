<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Assign missing identifiers without replacing a physical or historical reference. */
class ProductSkuService
{
    public function assign(User $actor, int $id, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        $data = Validator::make($input, ['request_id' => ['required', 'uuid']])
            ->setCustomMessages(\App\Support\SpanishValidation::messages())->validate();

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'catalog:product-sku:'.$id, ['product_id' => $id], function () use ($actor, $id) {
            $product = Product::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($product->catalog_parent_id !== null, 422, 'Genera el SKU desde el producto principal del catálogo.');
            if (filled(trim((string) $product->sku))) {
                return ['id' => $id, 'sku' => $product->sku, 'assigned' => false];
            }
            $presentation = DB::table('product_presentations')->where('inventory_product_id', $id)->lockForUpdate()->first();
            abort_if($presentation && (int) $presentation->product_id !== $id, 409, 'La referencia física pertenece a otro producto principal. Revisa las presentaciones.');
            $variant = DB::table('product_csv_variants')->where('product_id', $id)->lockForUpdate()->first();
            $mapping = DB::table('product_catalog_mappings')->where('legacy_product_id', $id)->lockForUpdate()->first();
            abort_if($mapping && ((int) $mapping->catalog_product_id !== $id || ! $presentation || (int) $mapping->presentation_id !== (int) $presentation->id), 409, 'El mapeo histórico necesita revisión antes de asignar el SKU.');
            abort_if($variant?->presentation_id !== null && (! $presentation || (int) $variant->presentation_id !== (int) $presentation->id), 409, 'La referencia de importación apunta a otra presentación. Revisa su identificación.');
            $references = collect([$presentation?->sku, $variant?->reference, $mapping?->reference])
                ->filter(fn ($value) => filled(trim((string) $value)))->uniqueStrict()->values();
            abort_if($references->count() > 1, 409, 'Las referencias existentes no coinciden. Revisa las presentaciones antes de generar un SKU.');
            $sku = $references->first();
            $recovered = $sku !== null;
            if ($recovered) {
                abort_if($this->usedByAnotherIdentity((string) $sku, $id), 409, 'La referencia existente está en uso por otro artículo. Revisa su identificación.');
            } else {
                do {
                    $sku = app(ProductCatalogService::class)->generateSku();
                } while ($this->usedByAnotherIdentity($sku, $id));
            }
            Data::update('products', $id, ['sku' => (string) $sku]);
            foreach (['product_presentations' => [$presentation, 'sku'], 'product_csv_variants' => [$variant, 'reference'], 'product_catalog_mappings' => [$mapping, 'reference']] as $table => [$row, $column]) {
                if ($row && blank(trim((string) $row->$column))) {
                    Data::update($table, $row->id, [$column => (string) $sku]);
                }
            }
            app(AuditService::class)->record($actor->id, 'product_sku_assigned', 'product', $id,
                ['sku' => (string) $sku, 'source' => $recovered ? 'existing_reference' : 'generated', 'presentation_id' => $presentation?->id], ['sku' => $product->sku]);

            return ['id' => $id, 'sku' => (string) $sku, 'assigned' => true];
        });
    }

    private function usedByAnotherIdentity(string $sku, int $id): bool
    {
        return DB::table('products')->where('id', '!=', $id)->where('sku', $sku)->exists()
            || DB::table('product_presentations')->where('inventory_product_id', '!=', $id)
                ->where(fn ($q) => $q->where('sku', $sku)->orWhere('barcode', $sku)->orWhere('qr_code', $sku))->exists()
            || DB::table('product_csv_variants')->where('product_id', '!=', $id)
                ->where(fn ($q) => $q->where('reference', $sku)->orWhere('barcode', $sku))->exists()
            || DB::table('product_catalog_mappings')->where('legacy_product_id', '!=', $id)->where('reference', $sku)->exists();
    }
}
