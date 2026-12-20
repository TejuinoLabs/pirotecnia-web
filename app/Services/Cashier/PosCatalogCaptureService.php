<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Products\ProductPresentationCatalog;
use App\Services\Products\ProductSearch;
use Illuminate\Support\Facades\Validator;

/** Explicit catalog capture from the POS; never creates inventory or a sale. */
class PosCatalogCaptureService
{
    public function candidates(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $data = Validator::make($input, ['q' => ['required', 'string', 'max:255']])->validate();

        return $this->matches(trim($data['q']));
    }

    private function matches(string $term): array
    {
        $query = Product::query()->whereNull('catalog_parent_id');
        app(ProductSearch::class)->apply($query, $term, true, false);

        return $query->limit(10)->get()->map(fn (Product $p) => [
            'id' => $p->id, 'name' => $p->catalog_name ?: $p->display_name,
            'sku' => $p->sku, 'active' => (bool) $p->active,
        ])->all();
    }

    public function create(User $actor, array $input): array
    {
        $access = app(InventoryAccess::class);
        $access->authorize($actor, 'sales.record_own');
        abort_unless($access->allows($actor, 'products.manage') || $access->allows($actor, 'sales.catalog.capture'), 403);
        $access->authorize($actor, 'prices.view');
        $data = Validator::make($input, [
            'client_type_id' => ['nullable', 'integer', 'exists:client_types,id'],
            'save_price' => ['sometimes', 'boolean'],
            'request_id' => ['required', 'uuid'],
            'location_id' => ['required', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255', 'regex:/\S/u'],
            'sku' => ['nullable', 'string', 'max:255', 'regex:/\S/u'],
            'unit' => ['required', 'string', 'max:100', 'regex:/\S/u'],
            'product_role_id' => ['required_without:product_id', 'nullable', 'integer', 'exists:product_roles,id'],
            'unit_price' => ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D', 'numeric', 'gt:0'],
            'identity_confirmed' => ['required', 'accepted'],
            'duplicate_reviewed' => ['sometimes', 'boolean'],
        ])->validate();
        $persist = $data['save_price'] ?? $access->allows($actor, 'products.manage');
        if ($persist) {
            $access->authorize($actor, 'products.manage');
        }
        // Validate the assigned location even when replaying a previously successful request.
        abort_unless(app(CashierService::class)->locations($actor)->where('id', $data['location_id'])->exists(), 404);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'cashier:catalog-capture', $data, function () use ($actor, $data, $persist) {
            $name = trim($data['name']);
            $sku = trim((string) ($data['sku'] ?? '')) ?: app(ProductCatalogService::class)->generateSku();
            // Uniqueness is checked inside the idempotent callback so a retry returns the same identity.
            Validator::make(['sku' => $sku], ['sku' => ['unique:products,sku', 'unique:product_presentations,sku']])->validate();
            if (! empty($data['product_id'])) {
                $root = Product::whereKey($data['product_id'])->lockForUpdate()->firstOrFail();
                InventoryData::assert($root->active && $root->is_sellable && ! $root->tracks_individual_assets && ! $root->catalog_parent_id, 'Selecciona un producto principal activo y vendible.');
                $result = app(ProductPresentationCatalog::class)->save($actor, $root->id, [
                    'name' => $name, 'sku' => $sku, 'unit' => trim($data['unit']),
                    'price' => $persist && ! isset($data['client_type_id']) ? $data['unit_price'] : null, 'is_active' => true,
                    'tracks_inventory' => true,
                ], null, true);
                $presentation = collect($result['presentations'])->firstWhere('sku', $sku);
                $productId = $presentation['inventory_product_id'];
                $presentationId = $presentation['id'];
            } else {
                $matches = $this->matches($name);
                InventoryData::assert(! $matches || ($data['duplicate_reviewed'] ?? false), 'Hay posibles coincidencias. Revísalas y reutiliza el producto o confirma que se trata de otro artículo.', 'POSSIBLE_DUPLICATE');
                $product = app(ProductCatalogService::class)->save([
                    'name' => $name, 'sku' => $sku, 'unit' => trim($data['unit']),
                    'product_role_id' => $data['product_role_id'], 'sale_price' => $persist && ! isset($data['client_type_id']) ? $data['unit_price'] : null,
                    'active' => true, 'is_sellable' => true, 'tracks_inventory' => true,
                    'requires_document_review' => true,
                ], $actor->id);
                $productId = $product['id'];
                $presentationId = null;
            }
            $presentationId ??= app(PosPriceService::class)->presentation(Product::findOrFail($productId));
            if ($persist && isset($data['client_type_id'])) {
                $price = app(PosPriceService::class)->saveMissing(Product::findOrFail($productId), (int) $data['client_type_id'], ['price_tier' => 'unit', 'presentation_id' => $presentationId, 'expected_price' => '0.00', 'unit_price' => $data['unit_price']]);
                $presentationId = $price['presentation_id'];
            }
            app(AuditService::class)->record($actor->id, 'pos_catalog_captured', 'product', $productId, [
                'location_id' => $data['location_id'], 'request_id' => $data['request_id'],
                'price_saved' => $persist, 'client_type_id' => $data['client_type_id'] ?? null,
                'identity_confirmed' => true, 'duplicate_reviewed' => $data['duplicate_reviewed'] ?? false,
                'catalog_product_id' => $data['product_id'] ?? $productId, 'presentation_id' => $presentationId,
            ]);

            return ['product_id' => (int) $productId, 'presentation_id' => $presentationId,
                'catalog_product_id' => (int) ($data['product_id'] ?? $productId), 'sku' => $sku, 'price_saved' => $persist, 'unit_price' => $data['unit_price']];
        });
    }
}
