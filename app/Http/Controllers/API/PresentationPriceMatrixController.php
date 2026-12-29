<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Products\PresentationPriceMatrix;
use App\Services\Products\PriceWorkbookImport;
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

    public function workbookPage(Request $r, PriceWorkbookImport $import)
    {
        $import->permit($r->user());

        return response()->view('panel.products.price-workbook')->header('Cache-Control', 'private, no-store');
    }

    public function workbookPreview(Request $r, PriceWorkbookImport $import)
    {
        $import->permit($r->user());
        $r->validate(['file' => ['required', 'file', 'extensions:xlsx', 'max:2048'], 'cost_column' => ['nullable', 'in:B,C']]);

        return response()->json(['data' => $import->preview($r->user(), $r->file('file')->getRealPath(), $r->input('cost_column'))])->header('Cache-Control', 'private, no-store');
    }

    public function workbookReview(Request $r, PriceWorkbookImport $import)
    {
        return response()->json(['data' => $import->review($r->user(), $r->all())])->header('Cache-Control', 'private, no-store');
    }

    public function workbookProgress(Request $r, PriceWorkbookImport $import)
    {
        return response()->json(['data' => $import->saveProgress($r->user(), $r->all())])->header('Cache-Control', 'private, no-store');
    }

    public function workbookConfirm(Request $r, PriceWorkbookImport $import)
    {
        $import->permit($r->user());
        // A bounded bulk operation includes inventory reallocation and audited tariffs.
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < 180) {
            set_time_limit(180);
        }

        return response()->json(['data' => $import->confirm($r->user(), $r->all())])->header('Cache-Control', 'private, no-store');
    }
}
