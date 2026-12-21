<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\PublicCatalog\PublicCatalogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PublicRequestController extends Controller
{
    public function page(Request $r)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'sales.record_own');

        return response()->view('panel.public-requests.index')->header('Cache-Control', 'private, no-store');
    }

    public function products(Request $r, PublicCatalogService $s)
    {
        return response()->json(['data' => $s->staffProducts($r->user(), $r->only(['q', 'page']))])->header('Cache-Control', 'private, no-store');
    }

    public function items(Request $r, int $id, PublicCatalogService $s)
    {
        return response()->json(['data' => $s->updateItems($r->user(), $id, $r->all())])->header('Cache-Control', 'private, no-store');
    }

    public function catalogFamilies(Request $request, int $id, \App\Services\PublicCatalog\RequestCatalogAccess $access)
    {
        $data = $request->isMethod('PUT')
            ? $access->save($request->user(), $id, $request->all())
            : $access->configuration($request->user(), $id);

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function employees(Request $r, \App\Services\PublicCatalog\PublicRequestWorkspace $workspace)
    {
        return response()->json(['data' => $workspace->employees($r->user(), $r->all())])->header('Cache-Control', 'private, no-store');
    }

    public function read(Request $r, int $id, \App\Services\PublicCatalog\PublicRequestWorkspace $workspace)
    {
        $workspace->markRead($r->user(), $id);

        return response()->json(['data' => ['read' => true]]);
    }

    public function inbox(Request $r, PublicCatalogService $s)
    {
        return response()->json(['data' => $s->inbox($r->user(), $r->all())])->header('Cache-Control', 'private, no-store');
    }

    public function detail(Request $r, int $id, PublicCatalogService $s)
    {
        return response()->json(['data' => $s->detail($r->user(), $id)])->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $r, int $id, PublicCatalogService $s)
    {
        return ['data' => $s->review($r->user(), $id, $r->all())];
    }

    public function assign(Request $r, int $id, PublicCatalogService $s)
    {
        return ['data' => $s->assign($r->user(), $id, $r->all())];
    }

    public function delivery(Request $r, int $id, PublicCatalogService $s)
    {
        return ['data' => $s->reviewDelivery($r->user(), $id, $r->all())];
    }

    public function convert(Request $r, int $id, PublicCatalogService $s)
    {
        return ['data' => $s->convert($r->user(), $id, $r->all())];
    }

    public function approveTransfer(Request $r, int $id): array
    {
        return ['data' => app(\App\Services\PublicCatalog\RequestTransferPayment::class)->approve($r->user(), $id, $r->all())];
    }

    public function configuration(Request $r, PublicCatalogService $s)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'settings.manage');

        return response()->json(['data' => ['configuration' => $s->settings(), 'revision' => (int) DB::table('public_catalog_settings')->where('id', 1)->value('revision')]])->header('Cache-Control', 'private, no-store');
    }

    public function configure(Request $r, PublicCatalogService $s)
    {
        return ['data' => $s->configure($r->user(), $r->all())];
    }

    public function approveProduct(Request $r, int $product, PublicCatalogService $s)
    {
        return ['data' => $s->approveProduct($r->user(), $product, $r->all())];
    }
}
