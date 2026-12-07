<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Products\ProductCsvExport;
use App\Services\Products\ProductCsvService;
use Illuminate\Http\Request;

class ProductCsvController extends Controller
{
    public function page(Request $request)
    {
        return view('panel.settings.products.import', ['csvOptions' => app(ProductCsvService::class)->options($request->user())]);
    }

    public function options(Request $request)
    {
        return ['data' => app(ProductCsvService::class)->options($request->user())];
    }

    public function preview(Request $request)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'products.manage');
        $data = $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:csv'], 'product_role_id' => ['required', 'integer', 'exists:product_roles,id'], 'location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'], 'apply_stock' => ['sometimes', 'boolean']]);
        $options = ['product_role_id' => (int) $data['product_role_id'], 'location_id' => isset($data['location_id']) ? (int) $data['location_id'] : null, 'apply_stock' => $request->boolean('apply_stock')];

        return ['data' => app(ProductCsvService::class)->preview($request->user(), $request->file('file')->getRealPath(), $options)];
    }

    public function show(Request $request, string $import)
    {
        return ['data' => app(ProductCsvService::class)->show($request->user(), $import)];
    }

    public function confirm(Request $request, string $import)
    {
        return ['data' => app(ProductCsvService::class)->confirm($request->user(), $import)];
    }

    public function export(Request $request)
    {
        $data = $request->validate(['template' => ['sometimes', 'boolean'], 'location_id' => ['nullable', 'integer', 'exists:inventory_locations,id']]);

        if ($request->boolean('template')) {
            app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'products.manage');

            return response()->streamDownload(function () {
                $file = fopen('php://output', 'w');
                fwrite($file, "\xEF\xBB\xBF");
                fputcsv($file, \App\Services\Products\ProductCsvFormat::HEADERS, ',', '"', '');
                fclose($file);
            }, 'plantilla-productos.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return app(ProductCsvExport::class)->response($request->user(), isset($data['location_id']) ? (int) $data['location_id'] : null);
    }
}
