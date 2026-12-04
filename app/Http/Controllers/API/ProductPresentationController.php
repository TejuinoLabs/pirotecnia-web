<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Products\ProductPresentationCatalog;
use Illuminate\Http\Request;

class ProductPresentationController extends Controller
{
    public function index(Request $r)
    {
        return app(ProductPresentationCatalog::class)->index($r->user(), $r->all());
    }

    public function show(Request $r, int $product)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'products.view');
        $p = Product::findOrFail($product);
        $data = app(ProductCatalogService::class)->show($product);

        return array_merge($data, ['name' => $p->catalog_name ?: $p->name, 'display_name' => $p->catalog_name ?: $p->display_name]);
    }

    public function save(Request $r, ?int $product = null)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'products.manage');
        $data = $r->all();
        if ($product && Product::findOrFail($product)->catalog_handle && isset($data['name'])) {
            $data['catalog_name'] = $data['name'];
            unset($data['name']);
        }

        return response()->json(app(ProductCatalogService::class)->save($data, $r->user()->id, $product), $product ? 200 : 201);
    }

    public function presentations(Request $r, int $product)
    {
        if (! app(\App\Services\Products\ProductCatalogGrouping::class)->ready()) {
            app(InventoryAccess::class)->authorize($r->user(), 'products.manage');

            return ['product_id' => $product, 'presentations' => [], 'setup_required' => true];
        }

        return app(ProductPresentationCatalog::class)->rows($r->user(), $product);
    }

    public function savePresentation(Request $r, int $product, ?int $presentation = null)
    {
        return app(ProductPresentationCatalog::class)->save($r->user(), $product, $r->all(), $presentation);
    }

    public function history(Request $r, int $product, int $presentation)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'products.manage');
        $p = \Illuminate\Support\Facades\DB::table('product_presentations')->where('id', $presentation)->where('product_id', $product)->first();
        abort_unless($p, 404);
        app(InventoryAccess::class)->authorize($r->user(), 'inventory.view');
        $ledger = app(\App\Services\Inventory\InventoryLedgerService::class);

        return $ledger->query($r->user(), ['product_id' => $p->inventory_product_id] + $r->all())->orderByDesc('inventory_movements.id')->paginate(15)->through(fn ($m) => $ledger->present($m));
    }
}
