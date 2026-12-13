<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryAccess;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Read-only projection: printing never initializes presentations, references or inventory. */
class ProductLabelService
{
    private ?Dompdf $metrics = null;

    public function authorize(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
    }

    public function search(User $actor, array $input): array
    {
        $this->authorize($actor);
        $data = Validator::make($input, ['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'format' => ['sometimes', 'in:code39,code128,qr,both']])->validate();
        $query = app(ProductSearch::class)->apply(Product::whereNull('catalog_parent_id'), $data['q'] ?? '', true);
        $page = $query->orderByRaw('COALESCE(catalog_name,name)')->orderBy('id')->paginate(12);
        $rows = collect($this->identifierFeedback($this->definitions($page->getCollection()), $data['format'] ?? 'code39'))->groupBy('product_id');

        return ['products' => $page->getCollection()->map(fn ($p) => ['id' => $p->id, 'name' => $p->catalog_name ?: $p->name, 'sku' => $p->sku, 'presentations' => ($rows[$p->id] ?? collect())->values()])->values(), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()];
    }

    public function selection(User $actor, array $input): array
    {
        [$products] = app(ProductAdminCatalog::class)->selection($actor, $input);

        return $this->definitions($products);
    }

    private function definitions($products): array
    {
        $presentations = DB::table('product_presentations as p')->leftJoin('products as s', 's.id', '=', 'p.inventory_product_id')->whereIn('p.product_id', $products->pluck('id'))->select('p.*', 's.unit', 's.inventory_pack_size')->get()->groupBy('product_id');
        $stockIds = $presentations->flatten()->pluck('inventory_product_id')->merge($products->pluck('id'))->filter()->unique();
        $metadata = DB::table('product_csv_variants')->whereIn('product_id', $stockIds)->get()->keyBy('product_id');
        $rows = [];
        foreach ($products as $product) {
            $variants = $presentations[$product->id] ?? collect();
            if ($variants->isEmpty()) {
                $variants = collect([(object) ['id' => null, 'inventory_product_id' => $product->id, 'name' => 'Sin presentación registrada', 'sku' => $product->sku, 'barcode' => null, 'is_active' => true, 'unit' => $product->unit, 'inventory_pack_size' => $product->inventory_pack_size, 'equivalence_verified' => false]]);
            }
            $group = [];
            foreach ($variants as $variant) {
                $imported = (string) ($metadata[$variant->inventory_product_id]->barcode ?? '');
                $stored = (string) ($variant->barcode ?? '');
                $code = $stored !== '' ? $stored : ($imported !== '' ? $imported : (string) ($variant->sku ?? ''));
                $issues = [];
                if ($stored !== '' && $imported !== '' && $stored !== $imported) {
                    $issues[] = ['severity' => 'error', 'legacy' => true, 'message' => 'El código de la presentación difiere del importado. Revisa las referencias antes de imprimir.'];
                }
                $name = (string) ($product->catalog_name ?: $product->name);
                foreach ([$name, (string) $variant->name] as $text) {
                    if (! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\u{FFFD}")) {
                        $issues[] = ['severity' => 'error', 'message' => 'Nombre con texto dañado. Coteja el original y corrígelo desde la ficha del producto; no se reemplazará automáticamente.'];
                        break;
                    }
                    if (preg_match('/Ã[\x{0080}-\x{00BF}]|Â[\x{0080}-\x{00BF}]/u', $text)) {
                        $issues[] = ['severity' => 'warning', 'message' => 'Posible texto mal codificado: requiere cotejo con la fuente original.'];
                    }
                }
                $units = ! empty($variant->equivalence_verified) ? (float) $variant->multiplier_to_base : ((int) ($variant->inventory_pack_size ?? 1) > 1 ? (int) $variant->inventory_pack_size : (in_array(mb_strtolower((string) $variant->unit), ['pz', 'pieza', 'unidad', 'c/u'], true) ? 1 : null));
                $rank = $units === 1.0 || $units === 1 ? 0 : (in_array(mb_strtolower((string) $variant->unit), ['caja', 'box'], true) ? 3 : ($units === null ? 4 : ($units < 100 ? 1 : 2)));
                $group[] = ['key' => $variant->id ? 'presentation:'.$variant->id : 'product:'.$product->id, 'product_id' => $product->id, 'presentation_id' => $variant->id, 'name' => $name, 'presentation' => (string) $variant->name, 'sku' => (string) ($variant->sku ?? ''), 'code' => $code, 'code_source' => $stored !== '' ? 'barcode' : ($imported !== '' ? 'imported_barcode' : 'reference'), 'active' => (bool) $variant->is_active, 'units' => $units, 'rank' => $rank, 'issues' => $issues];
            }
            usort($group, fn ($a, $b) => [$a['rank'], $a['units'] ?? PHP_INT_MAX, $a['presentation_id'] ?? 0] <=> [$b['rank'], $b['units'] ?? PHP_INT_MAX, $b['presentation_id'] ?? 0]);
            array_push($rows, ...$group);
        }

        return $rows;
    }

    private function identifierFeedback(array $rows, string $format = 'code39'): array
    {
        if ($format !== 'code39') {
            foreach ($rows as &$row) {
                $row['code'] = $row['sku'];
                $row['issues'] = array_values(array_filter($row['issues'], fn ($issue) => empty($issue['legacy'])));
            }
            unset($row);
        }
        $owners = $this->owners(array_values(array_unique(array_column($rows, 'code'))));
        foreach ($rows as &$row) {
            foreach ($format === 'both' ? ['code128', 'qr'] : [$format] as $kind) {
                if (! app(ProductLabelCode::class)->geometry($row['code'], $kind)) {
                    $row['issues'][] = ['severity' => 'error', 'message' => $format === 'code39' ? 'Falta un código o referencia compatible con Code 39 (1–30 caracteres: 0–9, A–Z, espacio y - . $ / + %). No se modificará para imprimir.' : 'Falta un SKU existente compatible: QR admite hasta 255 bytes sin caracteres de control; Code 128 admite texto ASCII imprimible. Revisa la ficha; no se generan identificadores.'];
                }
            }
            if (count($owners['c:'.$row['code']] ?? []) > 1) {
                $row['issues'][] = ['severity' => 'error', 'message' => 'Código repetido: el identificador está repetido en referencias distintas. Revisa las presentaciones antes de seleccionarlo.'];
            }
            $row['identifier_format'] = $format;
            $row['selectable'] = ! collect($row['issues'])->contains('severity', 'error');
            $row['unavailable_reason'] = collect($row['issues'])->where('severity', 'error')->pluck('message')->unique()->implode(' ');
        }
        unset($row);

        return $rows;
    }

    private function resolve(User $actor, array $input): array
    {
        $this->authorize($actor);
        $data = Validator::make($input, ['items' => ['required', 'array', 'min:1', 'max:1000'], 'items.*.key' => ['required', 'string', 'distinct', 'regex:/^(presentation|product):[1-9][0-9]*$/D'], 'items.*.copies' => ['sometimes', 'integer', 'between:1,500']])->validate();
        $presentationIds = [];
        $rootIds = [];
        foreach ($data['items'] as $item) {
            [$kind,$id] = explode(':', $item['key']);
            if ($kind === 'presentation') {
                $presentationIds[] = (int) $id;
            } else {
                $rootIds[] = (int) $id;
            }
        }
        $found = DB::table('product_presentations')->whereIn('id', $presentationIds)->get(['id', 'product_id']);
        if ($found->count() !== count($presentationIds)) {
            throw ValidationException::withMessages(['items' => 'Alguna presentación ya no existe. Actualiza la selección.']);
        }
        $rootIds = array_unique(array_merge($rootIds, $found->pluck('product_id')->all()));
        if (count($rootIds) > 200) {
            throw ValidationException::withMessages(['items' => 'Selecciona hasta 200 productos por lote.']);
        }
        $roots = Product::whereNull('catalog_parent_id')->whereIn('id', $rootIds)->get();
        $available = collect($this->definitions($roots))->keyBy('key');
        $rows = [];
        foreach ($data['items'] as $item) {
            if (! isset($available[$item['key']])) {
                throw ValidationException::withMessages(['items' => 'La referencia no pertenece a una presentación vigente de ese producto. Actualiza la cola.']);
            }
            $rows[] = $available[$item['key']] + ['copies' => $item['copies'] ?? null];
        }

        return $rows;
    }

    /** Include collisions outside the selected queue, including imported scanner references. */
    private function owners(array $codes): array
    {
        $owners = [];
        $add = function (string $code, string $owner) use (&$owners, $codes) {
            if ($code !== '' && in_array($code, $codes, true)) {
                $owners['c:'.$code][$owner] = true;
            }
        };
        foreach (DB::table('product_presentations')->where(fn ($q) => $q->whereIn('barcode', $codes)->orWhereIn('sku', $codes)->orWhereIn('qr_code', $codes))->get(['id', 'sku', 'barcode', 'qr_code']) as $row) {
            $add((string) $row->barcode, 'presentation:'.$row->id);
            $add((string) $row->sku, 'presentation:'.$row->id);
            $add((string) $row->qr_code, 'presentation:'.$row->id);
        }
        $variants = DB::table('product_csv_variants')->where(fn ($q) => $q->whereIn('barcode', $codes)->orWhereIn('reference', $codes))->get(['product_id', 'presentation_id', 'barcode', 'reference']);
        $presentations = DB::table('product_presentations')->whereIn('inventory_product_id', $variants->pluck('product_id'))->get(['id', 'inventory_product_id'])->keyBy('inventory_product_id');
        foreach ($variants as $row) {
            $owner = $row->presentation_id ? 'presentation:'.$row->presentation_id : (isset($presentations[$row->product_id]) ? 'presentation:'.$presentations[$row->product_id]->id : 'product:'.$row->product_id);
            $add((string) $row->reference, $owner);
            $add((string) $row->barcode, $owner);
        }
        foreach (Product::whereIn('sku', $codes)->whereNotIn('id', DB::table('product_presentations')->select('inventory_product_id'))->get(['id', 'sku']) as $row) {
            $add((string) $row->sku, 'product:'.$row->id);
        }

        return $owners;
    }

    public function plan(User $actor, array $input): array
    {
        $this->authorize($actor);
        $config = app(ProductLabelLayout::class)->configuration($input['configuration'] ?? []);
        $selected = $this->identifierFeedback($this->resolve($actor, $input), $config['format']);
        $rows = [];
        foreach ($selected as $row) {
            foreach ($config['format'] === 'both' ? ['code128', 'qr'] : [$config['format']] as $format) {
                $rows[] = $row + ['format' => $format];
            }
        }
        $guideHeight = 0;
        $total = 0;
        foreach ($rows as &$row) {
            $row['copies'] ??= $config['copies'];
            $total += $row['copies'];
            $identification = implode(' · ', array_filter([$config['show_product'] ? $row['name'] : '', $config['show_presentation'] ? $row['presentation'] : ''], fn ($text) => $text !== ''));
            $row['guide'] = $identification === '' ? [] : $this->wrap($identification, $config['label_width'] - 1.5, $config['identification_font']);
            $guideHeight = max($guideHeight, count($row['guide']) ? count($row['guide']) * $config['identification_font'] * 25.4 / 72 * 1.2 + .8 : 0);
            $geometry = app(ProductLabelCode::class)->geometry($row['code'], $row['format']);
            $row['geometry'] = $geometry;
            if ($row['format'] === 'qr') {
                $row['barcode_width'] = $config['qr_size'];
                $row['dots_per_module'] = $geometry ? $config['qr_size'] / $geometry['width'] * $config['dpi'] / 25.4 : 0;
                $inside = $config['mode'] === 'internal' && count($row['guide']) ? count($row['guide']) * $config['identification_font'] * 25.4 / 72 * 1.2 + .8 : 0;
                $reference = $config['human_readable'] ? $config['reference_font'] * 25.4 / 72 * 1.2 + .5 : 0;
                if ($config['qr_size'] > $config['label_width'] + .000001 || $config['qr_size'] + $inside + $reference > $config['label_height'] + .000001) {
                    $row['issues'][] = ['severity' => 'error', 'category' => 'configuration', 'fields' => ['qr_size', 'label_width', 'label_height', 'mode', 'human_readable'], 'message' => 'El QR cuadrado, incluida su zona libre, y los textos interiores no caben. Reduce el QR, aumenta la etiqueta o desactiva los textos.'];
                }
                if ($geometry && $row['dots_per_module'] < 4) {
                    $row['issues'][] = ['severity' => 'warning', 'category' => 'configuration', 'fields' => ['qr_size', 'dpi'], 'message' => 'Resolución aproximada: '.round($row['dots_per_module'], 2).' puntos por módulo a '.$config['dpi'].' DPI. Se recomiendan al menos 4; aumenta el QR o la resolución y verifica una impresión física.'];
                }
            } else {
                $row['barcode_width'] = $geometry ? $geometry['width'] * $config['module_mm'] : 0;
                $maxWidth = $config['barcode_max_width'] > 0 ? min($config['barcode_max_width'], $config['label_width'] - 1.5) : $config['label_width'] - 1.5;
                if ($row['barcode_width'] > $maxWidth + .000001) {
                    $row['issues'][] = ['severity' => 'error', 'message' => 'Combinación incompatible: el código necesita '.number_format($row['barcode_width'] + 1.5, 2, '.', '').' mm de ancho de etiqueta. Aumenta el ancho o el máximo del código; las barras no se comprimen.', 'category' => 'configuration', 'fields' => ['label_width', 'barcode_max_width', 'module_mm']];
                }
                if ($geometry && $config['barcode_height'] < max(5, ($row['barcode_width'] - 20 * $config['module_mm']) * .15)) {
                    $row['issues'][] = ['severity' => 'error', 'message' => 'Combinación incompatible: la altura de barras debe ser al menos '.number_format(max(5, ($row['barcode_width'] - 20 * $config['module_mm']) * .15), 2, '.', '').' mm para este código.', 'category' => 'configuration', 'fields' => ['barcode_height']];
                }
                $referenceHeight = $config['human_readable'] ? $config['reference_font'] * 25.4 / 72 * 1.2 + .5 : 0;
                $insideGuide = $config['mode'] === 'internal' && count($row['guide']) ? count($row['guide']) * $config['identification_font'] * 25.4 / 72 * 1.2 + .8 : 0;
                if ($config['label_height'] < $config['barcode_height'] + $referenceHeight + $insideGuide + 1.5) {
                    $row['issues'][] = ['severity' => 'error', 'message' => 'Combinación incompatible: el alto de etiqueta debe ser al menos '.number_format($config['barcode_height'] + $referenceHeight + $insideGuide + 1.5, 2, '.', '').' mm con estas barras, identificación y referencia.', 'category' => 'configuration', 'fields' => ['label_height', 'barcode_height']];
                }
            }
            if ($config['human_readable'] && $this->width($row['code'], $config['reference_font']) > $config['label_width'] - 1.5) {
                $row['issues'][] = ['severity' => 'error', 'message' => 'Combinación incompatible: la referencia legible no cabe completa. Aumenta el ancho o reduce su fuente dentro de 5–14 pt.', 'category' => 'configuration', 'fields' => ['label_width', 'reference_font']];
            }
        }
        unset($row);
        if ($total > 2000) {
            throw ValidationException::withMessages(['items' => 'El lote admite hasta 2,000 etiquetas. Divide la impresión sin reducir el código.']);
        }
        $grid = app(ProductLabelLayout::class)->grid($config, $config['mode'] === 'external' ? $guideHeight : 0, $total);
        $cells = [];
        $issues = [];
        foreach ($rows as $row) {
            foreach ($row['issues'] as $issue) {
                $issues[] = $issue + ['category' => 'selection', 'fields' => [], 'key' => $row['key'], 'name' => $row['name']];
            }
            for ($copy = 0; $copy < $row['copies']; $copy++) {
                $cells[] = app(ProductLabelLayout::class)->position($config, $grid, count($cells)) + ['row' => $row];
            }
        }

        return ['fingerprint' => hash('sha256', json_encode([$config, $rows], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), 'configuration' => $config, 'layout' => $grid, 'rows' => $rows, 'cells' => $cells, 'issues' => $issues, 'printable' => ! collect($issues)->contains('severity', 'error')];
    }

    public function width(string $text, float $points): float
    {
        $this->metrics ??= new Dompdf;
        $metrics = $this->metrics->getFontMetrics();

        return $metrics->getTextWidth($text, $metrics->getFont('DejaVu Sans'), $points) * 25.4 / 72;
    }

    private function wrap(string $text, float $width, float $font): array
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $lines = [];
        $line = '';
        foreach (preg_split('//u', preg_replace('/\s+/u', ' ', $text), -1, PREG_SPLIT_NO_EMPTY) as $character) {
            if ($line !== '' && $this->width($line.$character, $font) > $width) {
                $lines[] = rtrim($line);
                $line = '';
            }
            $line .= $character;
        }
        if (trim($line) !== '') {
            $lines[] = trim($line);
        }

        return $lines ?: [''];
    }
}
