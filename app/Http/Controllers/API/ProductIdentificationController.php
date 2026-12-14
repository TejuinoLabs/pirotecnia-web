<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\ProductIdentifierLookup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductIdentificationController extends Controller
{
    public function page(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'products.view');

        return view('panel.inventory.identify');
    }

    public function identify(Request $request, ProductIdentifierLookup $lookup)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'products.view');
        $data = $request->validate([
            'scan_code' => ['required', 'string', 'max:255'],
            'scan_format' => ['sometimes', 'in:exact,ean_13,upc_a,upc_e'],
        ], [
            'scan_code.required' => 'Escribe o escanea un código.',
            'scan_code.string' => 'El código debe conservarse como texto.',
            'scan_code.max' => 'El código admite hasta 255 caracteres.',
            'scan_format.in' => 'El formato de lectura no es válido.',
        ]);
        $result = $lookup->resolve($data['scan_code'], $data['scan_format'] ?? 'exact');
        if ($result['status'] === 'recognized') {
            $product = Product::find($result['identity']['product_id']);
            $presentation = $result['identity']['presentation_id'] ? DB::table('product_presentations')->find($result['identity']['presentation_id']) : null;
            if (! $product) {
                return response()->json(['data' => ['status' => 'unknown', 'message' => 'El producto ya no está disponible.']]);
            }
            $result['product'] = [
                'name' => $product->display_name,
                'presentation' => $presentation?->name ?? $product->unit,
                'sku' => (string) ($presentation && $presentation->sku !== null && $presentation->sku !== '' ? $presentation->sku : $product->sku),
                'cart_eligible' => app(\App\Services\Inventory\ScannerCartEligibility::class)->allows($product),
                'active' => (bool) $product->active && (! $presentation || (bool) $presentation->is_active),
                'requires_review' => true,
                // All classifications require physical operator review. A catalog group is not legal clearance.
                'review_reason' => $product->requires_document_review ? 'Producto sujeto a revisión documental y física.' : 'Verifica físicamente el producto y su presentación. La clasificación del catálogo no sustituye la revisión del operador.',
            ];
        }

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }
}
