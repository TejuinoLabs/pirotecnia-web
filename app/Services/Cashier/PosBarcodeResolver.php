<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Exact, read-only identifier lookup. Never uses product names or creates identifiers. */
class PosBarcodeResolver
{
    public function resolve(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        app(InventoryAccess::class)->authorize($actor, 'prices.view');
        $data = Validator::make($input, ['identification_cart' => ['sometimes', 'boolean'], 'scan_format' => ['sometimes', 'in:exact,ean_13,upc_a,upc_e'], 'scan_code' => ['required', 'string', 'max:255'], 'location_id' => ['required', 'integer'], 'client_type_id' => ['nullable', 'integer', 'exists:client_types,id']], ['scan_format.in' => 'El formato de lectura no es válido.', 'scan_code.required' => 'Escribe o escanea un código.', 'scan_code.string' => 'El código debe conservarse como texto.', 'scan_code.max' => 'El código admite hasta 255 caracteres.'], ['scan_code' => 'código', 'location_id' => 'punto de venta', 'client_type_id' => 'tipo de cliente'])->validate();
        // Authorize the location before resolving or revealing any identifier.
        abort_unless(app(CashierService::class)->locations($actor)->where('id', $data['location_id'])->exists(), 404);
        $code = $data['scan_code'];
        $lookup = app(\App\Services\Inventory\ProductIdentifierLookup::class)->resolve($data['scan_code'], $data['scan_format'] ?? 'exact');
        if ($lookup['status'] !== 'recognized') {
            return $lookup;
        }
        $identity = $lookup['identity'];
        $product = Product::find($identity['product_id']);
        $presentation = $identity['presentation_id'] ? DB::table('product_presentations')->find($identity['presentation_id']) : null;
        if (! $product || ! $product->active || ($identity['presentation_id'] && (! $presentation || ! $presentation->is_active))) {
            return ['status' => 'blocked', 'message' => 'La operación requiere revisión: el producto o la presentación no está activo.'];
        }
    
        if (($data['identification_cart'] ?? false) && ! app(\App\Services\Inventory\ScannerCartEligibility::class)->allows($product)) {
            return ['status' => 'blocked', 'message' => 'La incorporación desde el escáner solo está habilitada para decoración y accesorios clasificados sin composición pirotécnica y sin requisito de revisión documental.'];
        }
        $root = $product->catalog_parent_id ?: $product->id;
        $context = app(PosPriceService::class)->context(app(CashierService::class)->context($actor, ['location_id' => $data['location_id']], $root), $data['client_type_id'] ?? null);
        $row = $context['products']->getCollection()->firstWhere('id', $root);
        $offer = $row ? collect($row['price_options'])->first(fn ($o) => (int) ($o['product_id'] ?? $row['id']) === $identity['product_id'] && ($o['price_tier'] ?? $o['key']) === 'unit' && ($identity['presentation_id'] === null || (int) ($o['presentation_id'] ?? 0) === $identity['presentation_id'])) : null;
        if (! $offer || ! ($offer['can_sell'] ?? $row['can_sell'])) {
            return ['status' => 'blocked', 'message' => 'La operación requiere revisión. '.implode(' ', $offer['sale_blockers'] ?? ['Revisa la configuración de esta presentación en el catálogo.'])];
        }
        $row['price_options'] = [$offer]; // Same catalog projection and prices; only the exact physical presentation.
        $row['selected_tier'] = $offer['key'];

        return ['status' => 'recognized', 'message' => 'Código reconocido', 'identity' => $identity, 'product' => $row];
    }
}
