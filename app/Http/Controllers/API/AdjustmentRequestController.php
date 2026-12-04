<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Inventory\AdjustmentRequestService;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdjustmentRequestController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1']]);

        return ['data' => app(AdjustmentRequestService::class)->visible($request->user())->orderByDesc('id')->paginate(20)->through(fn ($row) => app(AdjustmentRequestService::class)->present($row)), 'can_approve' => app(InventoryAccess::class)->allows($request->user(), 'inventory.adjustments.approve')];
    }

    public function context(Request $request)
    {
        app(AdjustmentRequestService::class)->visible($request->user());
        $request->validate(['q' => ['nullable', 'string', 'max:255'], 'page' => ['nullable', 'integer', 'min:1']]);

        return ['products' => Product::where('active', true)->where('tracks_inventory', true)->where('tracks_individual_assets', false)->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->input('q').'%'))->orderBy('name')->paginate(50, ['id', 'name', 'unit']), 'locations' => app(\App\Services\AuthorizationScopes\WarehouseScope::class)->locations($request->user(), DB::table('inventory_locations'))->where('active', true)->whereIn('type', ['warehouse', 'stand'])->get(['id', 'name'])];
    }

    public function store(Request $request)
    {
        return response()->json(['data' => app(AdjustmentRequestService::class)->create($request->user(), $request->all())], 201);
    }

    public function decide(Request $request, int $adjustment, string $decision)
    {
        return ['data' => app(AdjustmentRequestService::class)->decide($request->user(), $adjustment, $decision, $request->all())];
    }
}
