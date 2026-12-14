<?php

namespace App\Services\Inventory;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

/** Shared exact identity lookup. No prices, stock mutations or commercial services. */
class ProductIdentifierLookup
{
    public function resolve(string $code, string $format = 'exact'): array
    {
        // EAN-13 with a zero prefix and UPC-A encode the same physical bars. Only
        // registered barcode fields participate in this equivalence; SKU/QR/reference stay exact.
        $barcodes = [$code];
        if ($format === 'ean_13' && preg_match('/^0[0-9]{12}$/D', $code)) {
            $barcodes[] = substr($code, 1);
        } elseif ($format === 'upc_a' && preg_match('/^[0-9]{12}$/D', $code)) {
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
            return ['status' => 'blocked', 'message' => 'La identificación requiere revisión: las referencias de esta presentación no coinciden.'];
        }
        if (count($owners) !== 1) {
            return ['status' => $owners ? 'ambiguous' : 'unknown', 'message' => $owners ? 'Este código está asociado a varios registros. Solicita su revisión.' : 'Código no registrado. Busca el producto manualmente; no se creará ningún registro.'];
        }

        return ['status' => 'recognized', 'identity' => array_values($owners)[0]];
    }
}
