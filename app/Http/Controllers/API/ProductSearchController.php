<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Products\ProductSearch;
use App\Services\Products\ProductSearchCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductSearchController extends Controller
{
    public function options(Request $r)
    {
        abort_unless(collect(['products.view', 'inventory.view', 'purchases.create', 'purchases.view', 'events.manage', 'events.prepare', 'packages.manage', 'sales.manage'])->contains(fn ($permission) => app(InventoryAccess::class)->allows($r->user(), $permission)), 403);
        $r->validate(['q' => ['nullable', 'string', 'max:255'], 'page' => ['nullable', 'integer', 'min:1']]);

        return app(ProductSearch::class)->apply(Product::where('active', true), $r->input('q'))->orderBy('name')->paginate(30, ['id', 'name', 'caliber', 'sku', 'unit', 'active']);
    }

    public function terms(Request $r, int $product)
    {
        return app(ProductSearchCatalog::class)->show($r->user(), $product);
    }

    public function saveTerms(Request $r, int $product)
    {
        return app(ProductSearchCatalog::class)->save($r->user(), $product, $r->all());
    }

    public function families(Request $r)
    {
        $r->validate(['table' => ['sometimes', 'boolean']]);
        if ($r->boolean('table')) {
            return app(ProductSearchCatalog::class)->familyTable($r->user(), $r->all());
        }

        return ['data' => app(ProductSearchCatalog::class)->families($r->user())];
    }

    public function saveFamily(Request $r, ?int $family = null)
    {
        return app(ProductSearchCatalog::class)->family($r->user(), $r->all(), $family);
    }

    public function assign(Request $r)
    {
        return app(ProductSearchCatalog::class)->assign($r->user(), $r->all());
    }

    public function misses(Request $r)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'products.manage');

        $f = $r->validate(['q' => ['nullable', 'string', 'max:255'], 'status' => ['sometimes', 'in:pending,reviewed,discarded,all'], 'page' => ['sometimes', 'integer', 'min:1']]);

        return DB::table('product_search_misses')->when(($f['status'] ?? 'pending') !== 'all', fn ($q) => $q->where('review_status', $f['status'] ?? 'pending'))
            ->when(! empty($f['q']), fn ($q) => $q->where('term', 'like', '%'.$f['q'].'%'))->orderByDesc('search_count')->orderByDesc('id')->paginate(20)->withQueryString();
    }

    public function resolve(Request $r, int $miss)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'products.manage');
        $d = $r->validate(['target' => ['required', 'in:alias,keyword,family'], 'product_id' => ['required_unless:target,family', 'integer', 'exists:products,id'], 'family_id' => ['required_if:target,family', 'integer', 'exists:product_families,id']]);

        return DB::transaction(function () use ($r, $miss, $d) {
            $term = DB::table('product_search_misses')->where('id', $miss)->lockForUpdate()->first();
            abort_unless($term, 404);
            abort_unless($term->review_status === 'pending', 409, 'El término ya fue revisado. Actualiza la bandeja.');
            $catalog = app(ProductSearchCatalog::class);
            if ($d['target'] === 'family') {
                $family = collect($catalog->families($r->user()))->firstWhere('id', $d['family_id']);
                $catalog->family($r->user(), ['name' => $family['name'], 'aliases' => [...$family['aliases'], $term->term], 'active' => $family['active']], $family['id']);
            } else {
                $catalog->save($r->user(), $d['product_id'], ['aliases' => $d['target'] === 'alias' ? [$term->term] : [], 'keywords' => $d['target'] === 'keyword' ? [$term->term] : [], 'family_ids' => []], true);
            }
            DB::table('product_search_misses')->where('id', $miss)->update(['review_status' => 'reviewed', 'reviewed_by' => $r->user()->id, 'reviewed_at' => now(), 'review_details' => json_encode($d)]);
            app(AuditService::class)->record($r->user()->id, 'product_search_miss_reviewed', 'product_search_miss', $miss, $d, (array) $term);

            return ['resolved' => true];
        });
    }

    public function discard(Request $r, int $miss)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'products.manage');
        $d = $r->validate(['reason' => ['required', 'string', 'max:1000']]);

        return DB::transaction(function () use ($r, $miss, $d) {
            $term = DB::table('product_search_misses')->where('id', $miss)->lockForUpdate()->first();
            abort_unless($term, 404);
            abort_unless($term->review_status === 'pending', 409, 'El término ya fue revisado. Actualiza la bandeja.');
            DB::table('product_search_misses')->where('id', $miss)->update(['review_status' => 'discarded', 'reviewed_by' => $r->user()->id, 'reviewed_at' => now(), 'review_details' => json_encode($d)]);
            app(AuditService::class)->record($r->user()->id, 'product_search_miss_discarded', 'product_search_miss', $miss, $d, (array) $term);

            return ['discarded' => true];
        });
    }

    public function export(Request $r)
    {
        $r->validate(['template' => ['sometimes', 'boolean']]);
        app(InventoryAccess::class)->authorize($r->user(), 'products.manage');

        return response()->streamDownload(function () use ($r) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['product_id', 'sku', 'aliases', 'families', 'keywords'], ',', '"', '');
            if ($r->boolean('template')) {
                fclose($f);

                return;
            }
            $catalog = app(ProductSearchCatalog::class);
            $families = collect($catalog->families($r->user()))->keyBy('id');
            $canonical = Product::get(['id', 'catalog_parent_id'])->mapWithKeys(fn ($p) => [$p->id => $p->catalog_parent_id ?: $p->id]);
            $terms = DB::table('inventory_product_aliases')->where('active', true)->orderBy('id')->get()->groupBy(fn ($row) => $canonical[$row->product_id]);
            $links = DB::table('product_family_product')->get()->groupBy('product_id');
            $encode = fn ($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            foreach (Product::whereNull('catalog_parent_id')->orderBy('id')->cursor() as $p) {
                $rows = $terms[$p->id] ?? collect();
                $familyRows = collect($links[$p->id] ?? [])->map(fn ($link) => ['name' => $families[$link->family_id]['name'], 'aliases' => $families[$link->family_id]['aliases'], 'active' => $families[$link->family_id]['active']])->all();
                $sku = (string) ($p->sku ?? '');
                if (preg_match('/^[=+@\-\t\r]/', $sku)) {
                    $sku = "'".$sku;
                }
                fputcsv($f, [$p->id, $sku, $encode($rows->where('kind', 'alias')->pluck('alias')->all()), $encode($familyRows), $encode($rows->where('kind', 'keyword')->pluck('alias')->all())], ',', '"', '');
            }
            fclose($f);
        }, 'product-search-terms.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function import(Request $r)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'products.manage');
        $r->validate(['file' => ['required', 'file', 'max:2048'], 'preview' => ['sometimes', 'boolean']]);
        $f = fopen($r->file('file')->getRealPath(), 'r');
        try {
            $header = fgetcsv($f, null, ',', '"', '');
            abort_unless($header && array_map(fn ($v) => trim($v, "\xEF\xBB\xBF \r\n"), $header) === ['product_id', 'sku', 'aliases', 'families', 'keywords'], 422, 'Usa la plantilla CSV de términos de búsqueda.');
            $rows = [];
            while (($row = fgetcsv($f, null, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                abort_unless(count($row) === 5 && count($rows) < 5000, 422, 'CSV inválido o más de 5000 filas.');
                try {
                    $values = array_map(fn ($v) => json_decode($v, true, 16, JSON_THROW_ON_ERROR), array_slice($row, 2));
                } catch (\JsonException) {
                    abort(422, 'Alias, familias y palabras clave deben contener listas JSON.');
                }
                abort_unless(collect($values)->every(fn ($v) => is_array($v) && array_is_list($v)), 422, 'Los términos deben ser listas JSON.');
                $p = Product::findOrFail($row[0]);
                abort_unless((string) ($p->sku ?? '') === $row[1] || (preg_match('/^[=+@\-\t\r]/', (string) $p->sku) && "'".$p->sku === $row[1]), 422, 'La identidad SKU/producto del archivo no coincide.');
                validator(['aliases' => $values[0], 'keywords' => $values[2], 'families' => $values[1]], ['aliases' => ['array', 'max:100'], 'aliases.*' => ['required', 'string', 'max:255'], 'keywords' => ['array', 'max:100'], 'keywords.*' => ['required', 'string', 'max:255'], 'families' => ['array', 'max:100']])->validate();
                foreach ($values[1] as $family) {
                    $family = is_string($family) ? ['name' => $family] : $family;
                    abort_unless(is_array($family), 422, 'Familia inválida.');
                    validator($family, ['name' => ['required', 'string', 'max:255'], 'aliases' => ['sometimes', 'array', 'max:100'], 'aliases.*' => ['required', 'string', 'max:255'], 'active' => ['sometimes', 'boolean']])->validate();
                    abort_if(ProductSearch::normalize($family['name']) === '', 422, 'El nombre de familia debe contener letras o números.');
                }
                $rows[] = [$p->id, ...$values];
            }
        } finally {
            fclose($f);
        }

        if ($r->boolean('preview')) {
            return ['preview' => true, 'valid' => true, 'row_count' => count($rows), 'rows' => array_map(fn ($row) => ['product_id' => $row[0], 'aliases' => $row[1], 'families' => $row[2], 'keywords' => $row[3]], $rows)];
        }

        return DB::transaction(function () use ($rows, $r) {
            $catalog = app(ProductSearchCatalog::class);
            foreach ($rows as [$id, $aliases, $families, $keywords]) {
                abort_unless(count($families) <= 100, 422, 'Máximo 100 familias por producto.');
                $ids = [];
                foreach ($families as $family) {
                    if (is_string($family)) {
                        $family = ['name' => $family, 'aliases' => []];
                    }
                    abort_unless(is_array($family), 422, 'Familia inválida.');
                    $validated = validator($family, ['name' => ['required', 'string', 'max:255'], 'aliases' => ['sometimes', 'array'], 'aliases.*' => ['string', 'max:255'], 'active' => ['sometimes', 'boolean']])->validate();
                    $old = collect($catalog->families($r->user()))->firstWhere('normalized', ProductSearch::normalize($validated['name']));
                    if ($old) {
                        $merged = array_values($catalog->terms([...$old['aliases'], ...($validated['aliases'] ?? [])]));
                        // Import adds terms; it never reactivates or deactivates an existing family.
                        if ($merged !== $old['aliases']) {
                            $old = $catalog->family($r->user(), ['name' => $old['name'], 'aliases' => $merged, 'active' => $old['active']], $old['id']);
                        }
                    } else {
                        $old = $catalog->family($r->user(), ['name' => $validated['name'], 'aliases' => $validated['aliases'] ?? [], 'active' => $validated['active'] ?? true]);
                    }
                    $ids[] = $old['id'];
                }
                $catalog->save($r->user(), $id, ['aliases' => $aliases, 'keywords' => $keywords, 'family_ids' => $ids], true);
            }

            return ['imported_rows' => count($rows)];
        });
    }
}
