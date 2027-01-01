<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Panel\InventoryPanelView;
use Illuminate\Http\Request;

class SaleController extends Controller
{
    public function index(Request $request, InventoryPanelView $panel)
    {
        return $panel->render($request, 'sales', 'sales');
    }

    public function products(Request $request, \App\Services\Sales\ProductSalesReport $report)
    {
        $data = $report->read($request->user(), $request->query());

        return $request->expectsJson()
            ? response()->json($data)->header('Cache-Control', 'private, no-store')
            : response()->view('panel.sales.products', $data)->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, InventoryPanelView $panel)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.manage');

        return $this->index($request, $panel);
    }

    public function show(Request $request, InventoryPanelView $panel, int $id)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.view');
        InventoryData::get('sales', $id);

        return $this->index($request, $panel);
    }

    public function edit(Request $request, InventoryPanelView $panel, int $id)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'sales.manage');
        if (app(\App\Services\Authorization\AuthorizationService::class)->roles($request->user())->whereIn('name', ['root', 'admin'])->isNotEmpty()) {
            $data = app(\App\Services\Cashier\SaleCorrectionService::class)->context($request->user(), $id);

            return response()->view('panel.sales.editor', ['saleId' => $id, 'initial' => $data])->header('Cache-Control', 'private, no-store');
        }

        return $this->index($request, $panel);
    }

    public function store(Request $request)
    {
        $result = app(\App\Http\Controllers\API\SaleController::class)->store($request);

        return $request->expectsJson() ? $result : redirect()->route('sales.index');
    }

    public function update(Request $request, int $id)
    {
        $result = app(\App\Http\Controllers\API\SaleController::class)->update($request, $id);

        return $request->expectsJson() ? $result : redirect()->route('sales.show', $id);
    }

    public function destroy(Request $request, int $id)
    {
        $result = app(\App\Http\Controllers\API\SaleController::class)->destroy($request, $id);

        return $request->expectsJson() ? $result : redirect()->route('sales.index');
    }
}
