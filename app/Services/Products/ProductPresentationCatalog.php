<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\ProductPresentationService;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryTransaction;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ProductPresentationCatalog
{
    /** Explicit quick action: one piece presentation on the original stock identity. */
    public function createBasic(User $actor, int $root, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        $data = Validator::make($input, ['request_id' => ['required', 'uuid']])->validate();

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'catalog:basic-presentation:'.$root, ['product_id' => $root], function () use ($actor, $root, $data) {
            $product = Product::whereKey($root)->lockForUpdate()->firstOrFail();
            abort_if($product->catalog_parent_id !== null, 422, 'Crea la presentación desde el producto principal del catálogo.');
            $existing = DB::table('product_presentations')->where('product_id', $root)->orderBy('id')->lockForUpdate()->get();
            if ($existing->isNotEmpty()) {
                return ['product_id' => $root, 'created' => false, 'presentation_id' => $existing->first()->id, 'presentation_count' => $existing->count()];
            }
            abort_if(DB::table('product_presentations')->where('inventory_product_id', $root)->exists(), 409, 'La referencia física pertenece a otro producto. Revisa sus presentaciones desde el detalle.');
            abort_unless(in_array(mb_strtolower(trim((string) $product->unit)), ['', 'pz', 'pza', 'pieza', 'piezas'], true), 409, 'La unidad registrada no es pieza. Revisa la unidad y sus presentaciones desde el detalle del producto.');
            $metadata = DB::table('product_csv_variants')->where('product_id', $root)->lockForUpdate()->first();
            $handle = $product->catalog_handle ?: $metadata?->handle ?: 'product-'.$root;
            abort_if(Product::where('catalog_handle', $handle)->whereNull('catalog_parent_id')->where('id', '!=', $root)->exists(), 409, 'El identificador del catálogo pertenece a otro producto. Revisa sus presentaciones desde el detalle.');
            if (blank(trim((string) $product->sku))) {
                app(ProductSkuService::class)->assign($actor, $root, $data);
                $product->refresh();
            }
            if ($product->unit !== 'pza') {
                app(ProductCatalogService::class)->save(['unit' => 'pza'], $actor->id, $root);
            }
            $result = $this->save($actor, $root, ['name' => 'pza', 'sku' => $product->sku, 'unit' => 'pza', 'is_active' => (bool) $product->active, 'use_base_reference' => true]);

            return ['product_id' => $root, 'created' => true, 'presentation_id' => $result['presentations'][0]['id'], 'presentation_count' => 1];
        });
    }

    public function index(User $actor, array $input = [])
    {
        app(InventoryAccess::class)->authorize($actor, 'products.view');
        $filters = Validator::make($input, ['q' => ['nullable', 'string', 'max:255'], 'page' => ['nullable', 'integer', 'min:1']])->validate();
        $grouped = app(ProductCatalogGrouping::class)->ready();
        $q = Product::query();
        if ($grouped) {
            $q->whereNull('catalog_parent_id');
        }
        $q = app(ProductSearch::class)->apply($q, $filters['q'] ?? '', $grouped, ! empty($filters['record_miss']));

        return $q->orderBy('id')->paginate(15)->withQueryString()->through(function ($p) use ($actor) {
            $row = array_merge($p->toArray(), ['name' => $p->catalog_name ?: $p->name, 'display_name' => $p->catalog_name ?: $p->display_name]);
            if (! app(\App\Services\Authorization\AuthorizationService::class)->canViewCosts($actor)) {
                unset($row['purchase_cost'],$row['purchase_price'],$row['cost']);
            }

            return $row;
        });
    }

    public function rows(User $actor, int $id): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        $p = Product::findOrFail($id);
        $root = $p->catalog_parent_id ?: $id;
        $baseUnit = Product::findOrFail($root)->unit;
        $default = DB::table('product_presentations')->where('product_id', $root)->orderByRaw('CASE WHEN inventory_product_id = ? THEN 0 ELSE 1 END', [$root])->orderBy('id')->value('id');

        $result = ['product_id' => $root, 'name' => Product::findOrFail($root)->catalog_name ?: Product::findOrFail($root)->name, 'presentations' => DB::table('product_presentations as v')->leftJoin('products as s', 's.id', '=', 'v.inventory_product_id')->where('v.product_id', $root)->select('v.*', 's.unit', 's.tracks_inventory', 's.is_sellable', 's.requires_document_review', 's.inventory_pack_size', 's.open_unit_name', 's.image_url')->orderBy('v.id')->get()->map(fn ($row) => array_merge((array) $row, ['base_unit' => $baseUnit, 'is_default' => (int) $row->id === (int) $default, 'requires_document_review' => (bool) ($row->requires_document_review ?? true), 'is_active' => (bool) $row->is_active, 'tracks_inventory' => (bool) $row->tracks_inventory, 'is_sellable' => (bool) $row->is_sellable]))->all()];
        if (! app(\App\Services\Authorization\AuthorizationService::class)->canViewCosts($actor)) {
            foreach ($result['presentations'] as $index => $row) {
                unset($result['presentations'][$index]['cost']);
            }
        }

        return $result;
    }

    public function save(User $actor, int $root, array $input, ?int $id = null, bool $posCapture = false): array
    {
        abort_unless(app(InventoryAccess::class)->allows($actor, 'products.manage') || ($posCapture && $id === null && app(InventoryAccess::class)->allows($actor, 'sales.catalog.capture')), 403);
        InventoryData::assert(app(ProductCatalogGrouping::class)->ready(), 'Aplica la migración de consolidación.');
        $data = Validator::make($input, ['use_base_reference' => ['sometimes', 'boolean'], 'base_unit_confirmed' => ['sometimes', 'boolean'], 'name' => ['required', 'string', 'max:255'], 'sku' => [$id ? 'required' : 'nullable', 'string', 'max:255', Rule::unique('product_presentations', 'sku')->ignore($id)], 'barcode' => ['nullable', 'string', 'max:255'], 'qr_code' => ['sometimes', 'nullable', 'string', 'max:255'], 'price' => ['nullable', 'numeric', 'min:0', 'max:999999999.99', 'decimal:0,2'], 'cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'unit' => ['required', 'string', 'max:100'], 'is_active' => ['required', 'boolean'], 'is_sellable' => ['sometimes', 'boolean'], 'tracks_inventory' => ['sometimes', 'boolean'], 'requires_document_review' => ['sometimes', 'boolean'], 'inventory_pack_size' => ['sometimes', 'integer', 'min:1', 'max:1000000'], 'open_unit_name' => ['sometimes', 'string', 'max:100']])->validate();

        return app(InventoryTransaction::class)->run(function () use ($actor, $root, $id, $data, $posCapture) {
            $parent = Product::whereKey($root)->lockForUpdate()->firstOrFail();
            InventoryData::assert(! $parent->catalog_parent_id, 'Edita las presentaciones desde el producto principal.');
            $old = $id ? DB::table('product_presentations')->where('product_id', $root)->where('id', $id)->lockForUpdate()->first() : null;
            if ($id) {
                abort_unless($old, 404);
            }
            $csvMetadata = DB::table('product_csv_variants')->where('product_id', $root)->lockForUpdate()->first();
            $originalReference = (string) $parent->sku !== '' ? (string) $parent->sku : $csvMetadata?->reference;
            $hasOriginalReference = $originalReference !== null && (string) $originalReference !== '';
            if (! $id && trim((string) ($data['sku'] ?? '')) === '') {
                $data['sku'] = ! empty($data['use_base_reference']) && $hasOriginalReference
                    ? $originalReference
                    : app(ProductCatalogService::class)->generateSku();
            }
            if (! empty($data['use_base_reference'])) {
                InventoryData::assert(trim((string) $parent->unit) !== '' && $data['unit'] === $parent->unit, 'La presentación individual debe conservar la unidad base registrada.');
                InventoryData::assert(! $hasOriginalReference || $data['sku'] === $originalReference, 'Conserva la referencia principal del producto.');
                InventoryData::assert(! $old || (int) $old->inventory_product_id === $root, 'No conviertas otra referencia en la unidad base.');
                InventoryData::assert($old || ! DB::table('product_presentations')->where('product_id', $root)->exists(), 'El producto ya tiene presentaciones. Recupera la sección antes de añadir otra.');
            }
            InventoryData::assert(! $old || ($old->inventory_product_id && Product::whereKey($old->inventory_product_id)->exists()), 'La presentación heredada no tiene una referencia física vinculada. Revisa el reporte de regularización antes de editarla.');
            $handle = $parent->catalog_handle ?: (! empty($data['use_base_reference']) ? $csvMetadata?->handle : null) ?: 'product-'.$parent->id;
            DB::table('products')->where('id', $root)->update(['catalog_handle' => $handle, 'catalog_name' => $parent->catalog_name ?: $parent->name]);
            // Initialize the original inventory reference as the first presentation of a previously standalone product.
            if (! $old && ! DB::table('product_presentations')->where('product_id', $root)->exists()) {
                $ref = $hasOriginalReference ? $originalReference : (! empty($data['use_base_reference']) ? $data['sku'] : app(ProductCatalogService::class)->generateSku());
                if (empty($data['use_base_reference']) || ! $csvMetadata) {
                    DB::table('product_csv_variants')->updateOrInsert(['product_id' => $root], ['reference' => $ref, 'handle' => $handle, 'base_name' => $parent->catalog_name ?: $parent->name, 'sold_by_weight' => $parent->unit === 'kg', 'options' => '[]', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
                }
                app(ProductCatalogGrouping::class)->attach([['handle' => $handle, 'base_name' => $parent->catalog_name ?: $parent->name, 'ref' => $ref, 'options' => [['name' => 'Presentación', 'value' => $parent->unit]]]], [$ref => $root]);
                if (! empty($data['use_base_reference'])) {
                    $old = DB::table('product_presentations')->where('product_id', $root)->where('inventory_product_id', $root)->lockForUpdate()->first();
                }
            }
            $data += ['price' => $old->price ?? null, 'cost' => $old->cost ?? null, 'barcode' => $old->barcode ?? ''];
            $payload = ['name' => ($parent->catalog_name ?: $parent->name).' · '.$data['name'], 'sku' => $data['sku'], 'unit' => $data['unit'], 'sale_price' => $data['price'] ?? 0, 'purchase_cost' => $data['cost'] ?? null, 'product_role_id' => $parent->product_role_id, 'category_id' => $parent->category_id, 'description' => $parent->description, 'is_sellable' => $old ? (bool) Product::findOrFail($old->inventory_product_id)->is_sellable : (bool) $parent->is_sellable];
            foreach (['is_sellable', 'tracks_inventory', 'requires_document_review', 'inventory_pack_size', 'open_unit_name'] as $k) {
                if (array_key_exists($k, $data)) {
                    $payload[$k] = $data[$k];
                }
            }
            if ($old && (int) $old->inventory_product_id === $root) {
                $payload['name'] = $parent->name;
            }
            if ($old && $old->equivalence_verified) {
                InventoryData::assert($data['unit'] === Product::findOrFail($old->inventory_product_id)->unit, 'La unidad de una equivalencia verificada requiere revisión física; conserva la unidad o registra otra referencia autorizada.');
            }
            if (! empty($data['base_unit_confirmed'])) {
                InventoryData::assert($old && (int) $old->inventory_product_id === $root && (int) $old->multiplier_to_base === 1 && trim((string) $parent->unit) !== '' && $data['unit'] === $parent->unit, 'Solo verifica equivalencia 1 para la misma referencia y unidad base registrada.');
            }
            $stock = app(ProductCatalogService::class)->save($payload, $actor->id, $old?->inventory_product_id);
            $stockId = $stock['id'];
            DB::table('products')->where('id', $stockId)->where('id', '!=', $root)->update(['catalog_parent_id' => $root, 'catalog_archived_at' => now()]);
            $values = ['product_id' => $root, 'inventory_product_id' => $stockId, 'sku' => $data['sku'], 'name' => $data['name'], 'barcode' => $data['barcode'] ?? '', 'qr_code' => $data['qr_code'] ?? $old->qr_code ?? null, 'price' => $data['price'] ?? null, 'cost' => $data['cost'] ?? null, 'multiplier_to_base' => $old->multiplier_to_base ?? 1, 'is_active' => $data['is_active'], 'inventory_mode' => $old->inventory_mode ?? 'independent', 'equivalence_verified' => (! empty($data['base_unit_confirmed']) || (bool) ($old->equivalence_verified ?? false))];
            $pid = $old ? $old->id : InventoryData::insert('product_presentations', $values);
            if ($old) {
                InventoryData::update('product_presentations', $pid, $values);
            }
            if (! empty($data['use_base_reference']) && $csvMetadata) {
                DB::table('product_csv_variants')->where('id', $csvMetadata->id)->update(['presentation_id' => $pid, 'updated_at' => now()]);
            } else {
                DB::table('product_csv_variants')->updateOrInsert(['product_id' => $stockId], ['presentation_id' => $pid, 'reference' => $data['sku'], 'handle' => $handle, 'base_name' => $parent->catalog_name ?: $parent->name, 'sold_by_weight' => $data['unit'] === 'kg', 'options' => json_encode([['name' => 'Presentación', 'value' => $data['name']]], JSON_THROW_ON_ERROR), 'barcode' => $data['barcode'] ?? null, 'position' => $pid, 'created_at' => now(), 'updated_at' => now()]);
            }
            app(AuditService::class)->record($actor->id, $old ? 'presentation_updated' : 'presentation_created', 'product_presentation', $pid, $values, $old ? (array) $old : []);

            if (! $posCapture) {
                return $this->rows($actor, $root);
            }

            return ['product_id' => $root, 'presentations' => DB::table('product_presentations')->where('id', $pid)->get()->map(fn ($row) => (array) $row)->all()];
        });
    }

    /** Read-only preflight; never infers equivalences, prices or balances. */
    public function auditReport(): array
    {
        $products = DB::table('products')->whereNull('catalog_parent_id')->orderBy('id')->get(['id', 'name', 'sku', 'unit']);
        $presentations = DB::table('product_presentations')->orderBy('id')->get()->groupBy('product_id');
        $summary = ['products' => $products->count(), 'without_presentations' => 0, 'single' => 0, 'multiple' => 0, 'duplicate_names' => 0, 'unknown_equivalences' => 0, 'legacy_base_prices' => 0, 'missing_stock_reference' => 0];
        $stockIds = DB::table('products')->pluck('id')->flip();
        $references = DB::table('product_csv_variants')->pluck('reference', 'product_id');
        $affected = [];
        foreach ($products as $product) {
            $rows = $presentations->get($product->id, collect());
            $summary[$rows->isEmpty() ? 'without_presentations' : ($rows->count() === 1 ? 'single' : 'multiple')]++;
            $duplicates = $rows->groupBy(fn ($r) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($r->name))))->filter(fn ($r) => $r->count() > 1)->map(fn ($r) => $r->pluck('id')->all())->values()->all();
            $unknown = $rows->where('equivalence_verified', false)->pluck('id')->all();
            $legacy = $rows->whereNotNull('price')->pluck('id')->all();
            $missing = $rows->filter(fn ($r) => ! $r->inventory_product_id || ! isset($stockIds[$r->inventory_product_id]))->pluck('id')->all();
            $summary['duplicate_names'] += count($duplicates);
            $summary['unknown_equivalences'] += count($unknown);
            $summary['legacy_base_prices'] += count($legacy);
            $summary['missing_stock_reference'] += count($missing);
            if ($rows->isEmpty() || $duplicates || $unknown || $legacy || $missing) {
                $affected[] = ['product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'base_unit' => $product->unit, 'original_reference' => $product->sku ?: ($references[$product->id] ?? null), 'presentation_ids' => $rows->pluck('id')->all(), 'duplicate_names' => $duplicates, 'unknown_equivalences' => $unknown, 'legacy_base_prices' => $legacy, 'missing_stock_reference' => $missing, 'proposal' => $rows->isEmpty() ? 'Revisar identificación y unidad; preparar explícitamente Unidad (c/u) sobre la referencia original.' : 'Revisar sin fusionar, eliminar ni cambiar referencias históricas.'];
            }
        }

        return ['read_only' => true, 'generated_at' => now()->toIso8601String(), 'summary' => $summary, 'affected' => $affected, 'historical_references' => ['sales' => DB::table('operational_sale_items')->whereNotNull('presentation_id')->count(), 'purchases' => DB::table('purchase_items')->count(), 'legacy_product_purchase_links' => DB::table('productables')->where('productable_type', 'like', '%Purchase')->count(), 'prices' => DB::table('price_list_items')->count()]];
    }

    public function offer(Product $stock, ?int $presentation, string $tier = 'unit'): array
    {
        $offer = app(ProductPresentationService::class)->offer($stock, $tier);
        if (! app(ProductCatalogGrouping::class)->ready()) {
            return $offer;
        }
        $p = $presentation ? DB::table('product_presentations')->where('id', $presentation)->first() : DB::table('product_presentations')->where('inventory_product_id', $stock->id)->whereIn('id', DB::table('product_csv_variants')->where('product_id', $stock->id)->whereNotNull('presentation_id')->select('presentation_id'))->first();
        if (! $p) {
            InventoryData::assert($presentation === null, 'La presentación no existe.');

            return $offer;
        }
        InventoryData::assert((int) $p->inventory_product_id === $stock->id && (bool) $p->is_active, 'La presentación no está disponible para este artículo.');
        $root = Product::findOrFail($p->product_id);
        InventoryData::assert((bool) $root->active, 'El producto principal está inactivo.');

        return $this->withPresentation($offer, $p, $stock->id);
    }

    private function withPresentation(array $offer, object $p, int $stockId): array
    {
        $offer['presentation_id'] = $p->id;
        $offer['qr_code'] = $p->qr_code ?? null;
        $offer['presentation_name'] = $p->name;
        $offer['price_tier_label'] = $offer['key'] === 'unit' ? 'Precio base' : ProductPresentationService::LABELS[$offer['key']];
        $offer['catalog_product_id'] = $p->product_id;
        $offer['stock_product_id'] = $stockId;
        if ($offer['key'] === 'unit') {
            $offer['unit_price'] = number_format((float) ($p->price ?? 0), 2, '.', '');
            $offer['label'] = $p->name;
            $offer['presentation'] = $p->name;
            $offer['requires_price'] = (float) ($p->price ?? 0) <= 0;
        } else {
            $offer['presentation'] = $p->name.' · '.ProductPresentationService::LABELS[$offer['key']];
        }

        return $offer;
    }

    public function cashier(User $actor, array $f, $locations, ?int $location, ?int $exactRoot = null): array
    {
        // A local projection for this response only. Every new call re-reads effective permissions.
        $permissions = array_fill_keys(app(\App\Services\Authorization\AuthorizationService::class)->effective($actor), true);
        $can = fn (string $permission) => app(\App\Services\Cashier\PosAccess::class)->allows($actor, $permission);
        $q = Product::where('active', true)->when($exactRoot, fn ($q) => $q->whereKey($exactRoot));
        if ($f['category_id'] ?? null) {
            $q->where('category_id', $f['category_id']);
        }
        if (($f['group'] ?? 'all') !== 'all') {
            $q->where(fn ($w) => $w->where('sales_group', $f['group'])->whereNull('catalog_parent_id')->orWhereIn('catalog_parent_id', Product::whereNull('catalog_parent_id')->where('sales_group', $f['group'])->select('id')));
        }
        $q->whereNull('catalog_parent_id');
        $q = app(ProductSearch::class)->apply($q, $f['q'] ?? '', true, ! empty($f['record_miss']));
        $page = $q->orderByRaw("CASE sales_group WHEN 'toy' THEN 0 WHEN 'event' THEN 1 ELSE 2 END")->orderBy('name')->orderBy('id')->paginate(50);
        $ids = $page->pluck('id');
        $members = Product::where('active', true)->where(fn ($w) => $w->whereIn('id', $ids)->orWhereIn('catalog_parent_id', $ids))->orderBy('id')->get();
        $presentations = DB::table('product_presentations')->whereIn('product_id', $ids)->whereIn('id', DB::table('product_csv_variants')->whereNotNull('presentation_id')->select('presentation_id'))->orderBy('id')->get()->keyBy('inventory_product_id');
        $stock = [];
        if ($location) {
            app(\App\Services\Inventory\ProductMatcherService::class)->loadAttributes($members);
            $context = app(\App\Services\Inventory\InventoryAvailabilityService::class)->context($location, null, null, $members->pluck('id'), false);
            foreach ($members as $p) {
                $stock[$p->id] = app(\App\Services\Inventory\InventoryAvailabilityService::class)->stock($p, $location, demandProjection: [], context: $context);
            }
        }
        $registered = $location ? DB::table('inventory_balances')->where('location_id', $location)->whereIn('product_id', $members->pluck('id'))->pluck('product_id')->all() : [];
        $loose = $location && \Illuminate\Support\Facades\Schema::hasTable('pos_open_stock') ? DB::table('pos_open_stock')->where('location_id', $location)->whereIn('product_id', $members->pluck('id'))->pluck('quantity', 'product_id') : collect();
        $barcodes = DB::table('product_csv_variants')->whereIn('product_id', $members->pluck('id'))->pluck('barcode', 'product_id');
        $references = DB::table('product_csv_variants')->whereIn('product_id', $members->pluck('id'))->pluck('reference', 'product_id');
        $photos = app(\App\Services\Admin\AdminMediaService::class)->productPhotoSources($page->getCollection());
        $rows = $page->getCollection()->map(function ($root) use ($photos, $members, $presentations, $stock, $location, $registered, $loose, $barcodes, $references) {
            $options = [];
            $photo = $photos[$root->id] ?? null;
            foreach ($members->filter(fn ($p) => $p->id === $root->id || (int) $p->catalog_parent_id === $root->id) as $p) {
                $presentation = $presentations[$p->id] ?? null;
                if ($presentation && ! $presentation->is_active) {
                    continue;
                }$reasons = $this->blockers($p, $location);
                $s = $stock[$p->id] ?? null;
                $isRegistered = in_array($p->id, $registered) || isset($loose[$p->id]);
                $availableUnits = $location && $p->tracks_inventory ? round(max(0, (float) ($s['available_stock'] ?? 0)) * max(1, (int) $p->inventory_pack_size) + (float) ($loose[$p->id] ?? 0), 3) : null;
                foreach (app(ProductPresentationService::class)->offers($p) as $o) {
                    $tier = $o['key'];
                    if ($presentation) {
                        $o = $this->withPresentation($o, $presentation, $p->id);
                        $o['key'] = 'presentation:'.$presentation->id.':'.$tier;
                    }$options[] = array_merge($o, ['product_id' => $p->id, 'price_tier' => $tier, 'reference' => $p->sku ?: ($references[$p->id] ?? null), 'barcode' => $barcodes[$p->id] ?? $presentation?->barcode, 'inventory_unit' => $p->unit, 'tracks_inventory' => (bool) $p->tracks_inventory, 'inventory_registered' => $isRegistered, 'inventory_pack_size' => max(1, (int) $p->inventory_pack_size), 'available_units' => $availableUnits, 'available_quantity' => $availableUnits === null ? null : round($availableUnits / max(1, $o['units']), 3), 'can_sell' => ! $reasons, 'sale_blockers' => $reasons, 'available_stock' => $s['available_stock'] ?? null, 'physical_stock' => $s['physical_stock'] ?? null, 'availability_label' => $location === null ? 'Selecciona punto de venta' : (! $p->tracks_inventory ? 'Sin control de stock' : ($availableUnits > 0 ? 'Disponible: '.round($availableUnits / max(1, $o['units']), 3).' · '.$o['label'] : ($isRegistered ? 'Sin stock registrado · venta permitida' : 'Inventario no registrado · venta permitida')))]);
                }
            }$first = $options[0] ?? [];

            return ['search_match' => $root->search_match, 'id' => $root->id, 'name' => $root->catalog_name ?: $root->display_name, 'variant' => $root->caliber, 'unit' => $root->unit, 'sales_group' => $root->sales_group, 'image_url' => app(\App\Services\Admin\AdminMediaService::class)->presentForPos($photo, $root->id), 'price_options' => $options, 'unit_price' => $first['unit_price'] ?? '0.00', 'can_sell' => collect($options)->contains(fn ($o) => $o['can_sell']), 'sale_blockers' => $first['sale_blockers'] ?? ['No hay presentaciones activas.'], 'allows_unrecorded_stock' => true, 'available_stock' => $first['available_stock'] ?? null, 'physical_stock' => $first['physical_stock'] ?? null, 'location_id' => $location, 'category_id' => $root->category_id, 'status_label' => $first['availability_label'] ?? 'Sin presentaciones activas'];
        });
        $page->setCollection($rows);

        return ['locations' => $locations, 'selected_location_id' => $location, 'products' => $page, 'categories' => DB::table('categories')->orderBy('name')->get(['id', 'name']), 'can_configure_products' => $can('products.manage'), 'can_capture_products' => $can('products.manage') || $can('sales.catalog.capture'), 'capture_product_roles' => ($can('products.manage') || $can('sales.catalog.capture')) ? DB::table('product_roles')->orderBy('name')->get(['id', 'name']) : [], 'can_request_stock' => $can('inventory.adjustments.request'), 'can_save_prices' => $can('products.manage'), 'can_override_prices' => $can('products.manage') || $can('sales.price.override'), 'can_regularize_inventory' => ($can('inventory.adjust') && $can('inventory.view')) || $can('inventory.adjustments.request'), 'location_notice' => $locations->isEmpty() ? 'Asigna un punto de venta autorizado a este usuario.' : ($location === null ? 'Selecciona el punto de venta para comenzar.' : null), 'empty_reason' => 'No hay productos o presentaciones que coincidan con la búsqueda.'];
    }

    private function blockers(Product $p, ?int $location): array
    {
        $r = [];
        if (! $location) {
            $r[] = 'Selecciona un punto de venta.';
        }if (! $p->is_sellable) {
            $r[] = 'La presentación no está marcada como vendible.';
        }if ($p->tracks_individual_assets) {
            $r[] = 'La presentación requiere activos individuales.';
        }

        return $r;
    }
}
