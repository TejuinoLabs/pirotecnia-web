<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Inventory;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    //
    public function index()
    {
        $products = Product::with(['inventories'])
            ->withCount('packages')
            ->where('product_role_id', '!=', 3)
            ->orderBy('name', 'ASC')
            ->get();

        $reservedByProduct = DB::table('productables')
            ->select('product_id', DB::raw('SUM(quantity) as reserved_quantity'))
            ->where('productable_type', Event::class)
            ->where('check_almacen', false)
            ->groupBy('product_id')
            ->pluck('reserved_quantity', 'product_id');

        $productRows = $products
            ->map(function ($product) use ($reservedByProduct) {
                $inventoryPivot = $product->inventories->first()?->pivot;
                $quantity = (float) ($inventoryPivot?->quantity ?? 0);
                $price = (float) ($inventoryPivot?->price ?? 0);
                $reserved = (float) ($reservedByProduct[$product->id] ?? 0);
                $available = max($quantity - $reserved, 0);
                $minimum = Inventory::MIN_STOCK;

                if (! $inventoryPivot) {
                    $status = [
                        'key' => 'untracked',
                        'label' => 'Sin inventario',
                        'tone' => 'warning',
                        'icon' => 'inventory',
                    ];
                } elseif ($available <= 0) {
                    $status = [
                        'key' => 'out',
                        'label' => 'Sin stock',
                        'tone' => 'error',
                        'icon' => 'block',
                    ];
                } elseif ($available <= $minimum) {
                    $status = [
                        'key' => 'critical',
                        'label' => 'Critico',
                        'tone' => 'error',
                        'icon' => 'priority_high',
                    ];
                } elseif ($available <= ($minimum * 3)) {
                    $status = [
                        'key' => 'warning',
                        'label' => 'Seguimiento',
                        'tone' => 'warning',
                        'icon' => 'warning',
                    ];
                } else {
                    $status = [
                        'key' => 'healthy',
                        'label' => 'Disponible',
                        'tone' => 'accent',
                        'icon' => 'check_circle',
                    ];
                }

                $category = match ((int) $product->product_role_id) {
                    2 => ['key' => 'material', 'label' => 'Material', 'tone' => 'accent'],
                    default => ['key' => 'product', 'label' => 'Producto', 'tone' => 'secondary'],
                };

                $detail = collect([
                    $product->description,
                    $product->caliber ? 'Calibre '.$product->caliber : null,
                    $product->shots ? $product->shots.' disparos' : null,
                    $product->duration ? $product->duration.' s' : null,
                    $product->shape ?: null,
                ])->filter()->implode(' · ');

                return [
                    'id' => $product->id,
                    'sku' => 'PROD-'.str_pad((string) $product->id, 4, '0', STR_PAD_LEFT),
                    'name' => $product->name,
                    'detail' => $detail !== '' ? Str::limit($detail, 110) : 'Sin detalle operativo adicional.',
                    'category_key' => $category['key'],
                    'category_label' => $category['label'],
                    'category_tone' => $category['tone'],
                    'quantity' => $quantity,
                    'reserved' => $reserved,
                    'available' => $available,
                    'unit' => $product->unit ?: 'Pza',
                    'price' => $price,
                    'inventory_value' => $quantity * $price,
                    'package_count' => (int) $product->packages_count,
                    'status_key' => $status['key'],
                    'status_label' => $status['label'],
                    'status_tone' => $status['tone'],
                    'status_icon' => $status['icon'],
                ];
            })
            ->values();

        $productStats = [
            'productCount' => $productRows->count(),
            'trackedCount' => $productRows->filter(fn ($product) => $product['status_key'] !== 'untracked')->count(),
            'materialCount' => $productRows->where('category_key', 'material')->count(),
            'linkedPackageCount' => $productRows->filter(fn ($product) => $product['package_count'] > 0)->count(),
            'inventoryValue' => $productRows->sum('inventory_value'),
            'availableUnits' => $productRows->sum('available'),
            'reservedUnits' => $productRows->sum('reserved'),
            'lowStockCount' => $productRows->whereIn('status_key', ['out', 'critical', 'warning'])->count(),
        ];

        $roleSummary = $productRows
            ->groupBy('category_label')
            ->map(function ($items, $label) {
                $first = $items->first();

                return [
                    'label' => $label,
                    'tone' => $first['category_tone'],
                    'count' => $items->count(),
                    'units' => $items->sum('quantity'),
                ];
            })
            ->values()
            ->sortByDesc('count')
            ->values();

        $spotlightProduct = $productRows
            ->sortByDesc(fn ($product) => ($product['package_count'] * 1000000) + $product['inventory_value'])
            ->first();

        $lowStockProducts = $productRows
            ->filter(fn ($product) => in_array($product['status_key'], ['untracked', 'out', 'critical', 'warning'], true))
            ->sortBy([
                ['available', 'asc'],
                ['quantity', 'asc'],
            ])
            ->take(4)
            ->values();

        $parentItemActive = 8;
        $itemActive = 1;

        return view('panel.settings.products.index', compact(
            'products',
            'productRows',
            'productStats',
            'roleSummary',
            'spotlightProduct',
            'lowStockProducts',
            'itemActive',
            'parentItemActive'
        ));
    }

    public function create()
    {
        return view('panel.settings.products.create');
    }

    public function store(Request $request)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'products.manage');
        $input = $request->only(['name', 'description', 'unit', 'caliber', 'product_role_id']);
        $input['attributes'] = array_merge($input['attributes'] ?? [], $request->only(['duration', 'shots', 'shape']));
        // Existing HTML clients used role 1. Preserve that contract without creating a role.
        if (! isset($input['product_role_id']) && DB::table('product_roles')->where('id', 1)->exists()) {
            $input['product_role_id'] = 1;
        }
        $product = app(\App\Services\Inventory\ProductCatalogService::class)->save($input, $request->user()->id);

        return redirect()->route('products.edit', ['id' => $product['id']]);
    }

    public function edit($id)
    {
        $product = Product::find($id);

        return view('panel.settings.products.edit', compact('product'));
    }

    public function update(Request $request, $id)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'products.manage');
        $input = $request->only(['name', 'description', 'unit', 'caliber']);
        $input['attributes'] = array_merge($input['attributes'] ?? [], $request->only(['duration', 'shots', 'shape']));
        app(\App\Services\Inventory\ProductCatalogService::class)->save($input, $request->user()->id, (int) $id);

        return redirect()->route('products.edit', ['id' => $id]);
    }

    public function show($id)
    {
        $product = Product::findOrFail($id);
        $selection = request()->validate(['presentation_id' => 'nullable|integer|min:1']);
        $content = app(\App\Services\Products\ProductContentService::class)->available()
            ? app(\App\Services\Products\ProductContentService::class)->detail(auth()->user(), $product->id, isset($selection['presentation_id']) ? (int) $selection['presentation_id'] : null) : [];

        return view('panel.settings.products.show', compact('product', 'content'));
    }

    public function destroy($id)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize(auth()->user(), 'products.manage');
        app(\App\Services\Inventory\ProductCatalogService::class)->save(['active' => false], auth()->id(), (int) $id);

        return redirect()->route('settings.products.index');
    }

    public function import()
    {
        return app(\App\Http\Controllers\API\ProductCsvController::class)->page(request());
    }

    public function importSubmit(Request $request)
    {
        return app(\App\Http\Controllers\API\ProductCsvController::class)->preview($request);
    }

    public function catalogo()
    {
        return view('panel.products.catalog');
    }
}
