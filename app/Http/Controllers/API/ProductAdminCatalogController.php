<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Products\ProductAdminCatalog;
use App\Services\Products\ProductBarcode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductAdminCatalogController extends Controller
{
    public function index(Request $r)
    {
        return app(ProductAdminCatalog::class)->page($r->user(), $r->all());
    }

    public function options(Request $r)
    {
        return ['data' => app(ProductAdminCatalog::class)->options($r->user())];
    }

    public function bulk(Request $r)
    {
        return ['data' => app(ProductAdminCatalog::class)->bulk($r->user(), $r->all())];
    }

    public function export(Request $r)
    {
        [$products,$ids] = app(ProductAdminCatalog::class)->selection($r->user(), $r->all());
        $categories = DB::table('categories')->pluck('name', 'id');

        // Selection report only. Existing round-trip CSV importer/exporter remains separate.
        return response()->streamDownload(function () use ($products, $categories) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ID', 'Producto', 'SKU', 'Categoría', 'Estado'], ',', '"', '');
            foreach ($products as $p) {
                $row = [$p->id, $p->catalog_name ?: $p->name, $p->sku, $categories[$p->category_id] ?? '', $p->active ? 'Activo' : 'Inactivo'];
                $row = array_map(fn ($v) => is_string($v) && preg_match('/^[=+@\-\t\r\n]/', $v) ? "'".$v : $v, $row);
                fputcsv($out, $row, ',', '"', '');
            }
            fclose($out);
        }, 'productos-seleccionados.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function labels(Request $r)
    {
        [$products,$ids] = app(ProductAdminCatalog::class)->selection($r->user(), $r->all());
        $presentations = DB::table('product_presentations')->whereIn('product_id', $ids)->orderBy('product_id')->orderBy('id')->get();
        $labels = [];
        foreach ($products as $p) {
            $rows = $presentations->where('product_id', $p->id);
            if ($rows->isEmpty()) {
                $rows = collect([(object) ['name' => '', 'sku' => $p->sku, 'barcode' => null]]);
            }
            foreach ($rows as $v) {
                $code = (string) ($v->barcode ?: $v->sku);
                $labels[] = ['name' => $p->catalog_name ?: $p->name, 'presentation' => $v->name, 'sku' => $v->sku, 'code' => $code, 'svg' => app(ProductBarcode::class)->svg($code)];
            }
        }

        return response()->view('panel.products.labels', ['labels' => $labels])->header('Cache-Control', 'private, no-store');
    }
}
