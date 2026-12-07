<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Products\PresentationPriceMatrix;
use Illuminate\Http\Request;

class PresentationPriceMatrixController extends Controller
{
    public function index(Request $r, PresentationPriceMatrix $s)
    {
        return ['data' => $s->index($r->user(), $r->all())];
    }

    public function save(Request $r, PresentationPriceMatrix $s)
    {
        return ['data' => $s->save($r->user(), $r->all())];
    }

    public function preview(Request $r, PresentationPriceMatrix $s)
    {
        return ['data' => $s->preview($r->user(), $r->all())];
    }

    public function legacyPreview(Request $r, PresentationPriceMatrix $s)
    {
        return ['data' => $s->legacyPreview($r->user(), $r->all())];
    }

    public function page(Request $r)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($r->user(), 'products.manage');

        return view('panel.products.price-matrix');
    }
}
