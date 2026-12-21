<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Products\ProductAdminCatalog;
use App\Services\Products\ProductLabelLayout;
use App\Services\Products\ProductLabelRenderer;
use App\Services\Products\ProductLabelService;
use App\Services\Products\ProductLabelTemplates;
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

    public function generateSku(Request $r, int $product)
    {
        return response()->json(['data' => app(\App\Services\Products\ProductSkuService::class)->assign($r->user(), $product, $r->all())])->header('Cache-Control', 'private, no-store');
    }

    public function createBasicPresentation(Request $r, int $product)
    {
        return response()->json(['data' => app(\App\Services\Products\ProductPresentationCatalog::class)->createBasic($r->user(), $product, $r->all())])->header('Cache-Control', 'private, no-store');
    }

    public function stockPreview(Request $r)
    {
        return ['data' => app(\App\Services\Inventory\CatalogStockBatch::class)->preview($r->user(), $r->all())];
    }

    public function stockConfirm(Request $r)
    {
        return ['data' => app(\App\Services\Inventory\CatalogStockBatch::class)->confirm($r->user(), $r->all())];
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
        $service = app(ProductLabelService::class);
        $service->authorize($r->user());
        $labels = $r->filled('product_ids') ? $service->selection($r->user(), $r->all()) : [];
        $initialSvg = null;
        if ($labels && count($labels) <= 1000) {
            $plan = $service->plan($r->user(), ['items' => array_map(fn ($row) => ['key' => $row['key']], $labels)]);
            $initialSvg = app(ProductLabelRenderer::class)->svg($plan, 0);
        }
        $base = url(($r->is('api/*') ? '/api' : '/inventory/operations').'/products/admin-table/labels');
        $bootstrap = json_decode(json_encode(['csrf' => csrf_token(), 'rows' => $labels, 'defaults' => ProductLabelLayout::DEFAULTS, 'schema' => app(ProductLabelLayout::class)->schema(), 'presets' => app(ProductLabelLayout::class)->presets(), 'templates' => app(ProductLabelTemplates::class)->all($r->user()), 'base' => $base, 'user_id' => $r->user()->id], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true);

        return response()->view('panel.products.labels', compact('bootstrap', 'initialSvg'))->header('Cache-Control', 'private, no-store');
    }

    public function labelSearch(Request $r)
    {
        return response()->json(app(ProductLabelService::class)->search($r->user(), $r->all()), 200, [], JSON_INVALID_UTF8_SUBSTITUTE)->header('Cache-Control', 'private, no-store');
    }

    public function labelPreview(Request $r)
    {
        $r->validate(['page' => ['nullable', 'integer', 'between:0,499'], 'configuration' => ['sometimes', 'array']]);
        $plan = app(ProductLabelService::class)->plan($r->user(), $r->all());
        $page = min((int) $r->input('page', 0), max(0, $plan['layout']['pages'] - 1));

        return response()->json(['fingerprint' => $plan['fingerprint'], 'layout' => $plan['layout'], 'configuration' => $plan['configuration'], 'rows' => collect($plan['rows'])->map(fn ($row) => collect($row)->except(['geometry', 'guide'])->all())->all(), 'issues' => $plan['issues'], 'printable' => $plan['printable'], 'page' => $page, 'svg' => app(ProductLabelRenderer::class)->svg($plan, $page)], 200, [], JSON_INVALID_UTF8_SUBSTITUTE)->header('Cache-Control', 'private, no-store');
    }

    public function labelPdf(Request $r)
    {
        $r->validate(['configuration' => ['sometimes', 'array'], 'expected_fingerprint' => ['required', 'string', 'size:64']]);
        $plan = app(ProductLabelService::class)->plan($r->user(), $r->all());
        abort_unless(hash_equals($plan['fingerprint'], $r->input('expected_fingerprint')), 409, 'La selección cambió desde la vista previa. Actualiza antes de imprimir.');

        return response(app(ProductLabelRenderer::class)->pdf($plan))->withHeaders(['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="etiquetas.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function labelPrint(Request $r)
    {
        $r->validate(['configuration' => ['sometimes', 'array'], 'expected_fingerprint' => ['required', 'string', 'size:64']]);
        $plan = app(ProductLabelService::class)->plan($r->user(), $r->all());
        abort_unless(hash_equals($plan['fingerprint'], $r->input('expected_fingerprint')), 409, 'La selección cambió desde la vista previa. Actualiza antes de imprimir.');
        $renderer = app(ProductLabelRenderer::class);
        $renderer->assertPrintable($plan);

        return response()->view('panel.products.label-sheet', compact('plan', 'renderer'))->header('Cache-Control', 'private, no-store');
    }

    public function labelTemplates(Request $r)
    {
        return ['templates' => app(ProductLabelTemplates::class)->all($r->user())];
    }

    public function saveLabelTemplate(Request $r, ?string $template = null)
    {
        return ['template' => app(ProductLabelTemplates::class)->save($r->user(), $r->all(), $template)];
    }

    public function deleteLabelTemplate(Request $r, string $template)
    {
        $data = $r->validate(['revision' => ['required', 'integer', 'min:1']]);
        app(ProductLabelTemplates::class)->delete($r->user(), $template, (int) $data['revision']);

        return response()->noContent();
    }
}
