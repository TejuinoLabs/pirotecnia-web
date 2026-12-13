<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Exact, read-only identifier lookup. Never uses product names or creates identifiers. */
class PosBarcodeResolver
{
    public function resolve(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        app(InventoryAccess::class)->authorize($actor, 'prices.view');
        $data = Validator::make($input, ['scan_format' => ['sometimes', 'in:exact,ean_13,upc_a,upc_e'], 'scan_code' => ['required', 'string', 'max:255'], 'location_id' => ['required', 'integer'], 'client_type_id' => ['nullable', 'integer', 'exists:client_types,id']], ['scan_format.in' => 'El formato de lectura no es válido.', 'scan_code.required' => 'Escribe o escanea un código.', 'scan_code.string' => 'El código debe conservarse como texto.', 'scan_code.max' => 'El código admite hasta 255 caracteres.'], ['scan_code' => 'código', 'location_id' => 'punto de venta', 'client_type_id' => 'tipo de cliente'])->validate();
        // Authorize the location before resolving or revealing any identifier.
        abort_unless(app(CashierService::class)->locations($actor)->where('id', $data['location_id'])->exists(), 404);
        $code = $data['scan_code'];
        // EAN-13 with a zero prefix and UPC-A encode the same physical bars. Only
        // registered barcode fields participate in this equivalence; SKU/QR/reference stay exact.
        $barcodes = [$code];
        if (($data['scan_format'] ?? '') === 'ean_13' && preg_match('/^0[0-9]{12}$/D', $code)) {
            $barcodes[] = substr($code, 1);
        } elseif (($data['scan_format'] ?? '') === 'upc_a' && preg_match('/^[0-9]{12}$/D', $code)) {
            $barcodes[] = '0'.$code;
        }
        $owners = [];
        $inconsistent = false;
        $add = function ($stock, $presentation = null) use (&$owners) {
            $key = $presentation ? 'presentation:'.$presentation : 'product:'.$stock;
            $owners[$key] = ['product_id' => (int) $stock, 'presentation_id' => $presentation ? (int) $presentation : null];
        };
        foreach (DB::table('product_presentations')->where(fn ($q) => $q->whereIn('barcode', $barcodes)->orWhere('sku', $code)->orWhere('qr_code', $code))->get() as $row) {
            if (in_array((string) $row->barcode, $barcodes, true) || in_array($code, [(string) $row->sku, (string) $row->qr_code], true)) {
                $add($row->inventory_product_id, $row->id);
            }
        }
        $mapStock = function (int $id, ?int $presentation = null) use ($add, &$inconsistent) {
            $rows = DB::table('product_presentations')->when($presentation, fn ($q) => $q->where('id', $presentation), fn ($q) => $q->where('inventory_product_id', $id))->get();
            if ($rows->isEmpty()) {
                if ($presentation) {
                    $inconsistent = true;
                } else {
                    $add($id);
                }
            }
            foreach ($rows as $row) {
                if ((int) $row->inventory_product_id !== $id) {
                    $inconsistent = true;

                    continue;
                }
                $add($row->inventory_product_id, $row->id);
            }
        };
        foreach (DB::table('product_csv_variants')->where(fn ($q) => $q->whereIn('barcode', $barcodes)->orWhere('reference', $code))->get() as $row) {
            if (in_array((string) $row->barcode, $barcodes, true) || (string) $row->reference === $code) {
                $mapStock((int) $row->product_id, $row->presentation_id ? (int) $row->presentation_id : null);
            }
        }
        foreach (Product::where('sku', $code)->get(['id', 'sku']) as $row) {
            if ((string) $row->sku === $code) {
                $mapStock($row->id);
            }
        }
        if ($inconsistent) {
            return ['status' => 'blocked', 'message' => 'La operación requiere revisión: las referencias de esta presentación no coinciden.'];
        }
        if (count($owners) !== 1) {
            return ['status' => $owners ? 'ambiguous' : 'unknown', 'message' => $owners ? 'Este código está asociado a varios registros. Solicita su revisión; no se agregó ningún producto.' : 'Código no registrado. Busca el producto manualmente; no se creará ningún registro.'];
        }
        $identity = array_values($owners)[0];
        $product = Product::find($identity['product_id']);
        $presentation = $identity['presentation_id'] ? DB::table('product_presentations')->find($identity['presentation_id']) : null;
        if (! $product || ! $product->active || ($identity['presentation_id'] && (! $presentation || ! $presentation->is_active))) {
            return ['status' => 'blocked', 'message' => 'La operación requiere revisión: el producto o la presentación no está activo.'];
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
