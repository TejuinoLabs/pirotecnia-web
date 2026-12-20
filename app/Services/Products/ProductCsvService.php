<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\InventoryTransaction;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductCsvService
{
    public function options(User $actor): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');

        return ['headers' => ProductCsvFormat::HEADERS, 'roles' => DB::table('product_roles')->orderBy('id')->get(['id', 'name']),
            'locations' => app(WarehouseScope::class)->locations($actor, DB::table('inventory_locations'))->where('active', true)->whereIn('type', ['warehouse', 'stand'])->orderBy('name')->get(['id', 'name']),
            'can_import_stock' => app(InventoryAccess::class)->allows($actor, 'inventory.adjust')];
    }

    public function preview(User $actor, string $path, array $options): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        InventoryData::assert(app(ProductCatalogGrouping::class)->ready(), 'Aplica la migración de consolidación antes de importar; así se evita crear productos duplicados.');
        $parsed = app(ProductCsvFormat::class)->parse($path);
        $location = $options['location_id'] ?? null;
        $stock = (bool) ($options['apply_stock'] ?? false);
        $this->authorizeLocation($actor, $location, $stock);
        $existing = $this->resolve(array_column($parsed['items'], 'ref'));
        $errors = $parsed['errors'];
        $legacyGroups = [];
        if (app(ProductCatalogGrouping::class)->ready()) {
            foreach (collect($parsed['items'])->groupBy('handle') as $handle => $group) {
                $legacy = DB::table('product_csv_variants')->where('handle', $handle)->whereNull('presentation_id')->count();
                if ($legacy > 1) {
                    $legacyGroups[] = ['row' => $group->first()['row'], 'handle' => $handle];
                }
            }
        }
        if ($legacyGroups) {
            $errors[] = ['row' => $legacyGroups[0]['row'], 'code' => 'CATALOG_REPAIR_REQUIRED', 'message' => 'El catálogo anterior necesita consolidarse antes de reimportar: '.count($legacyGroups).' productos tienen sus presentaciones separadas. Solicita al administrador aplicar la reparación revisada y vuelve a cargar el mismo archivo; no necesitas editar el CSV.'];
        }
        $count = count($errors);
        $rows = [];
        $creates = 0;
        $updates = 0;
        $stockRows = 0;
        $minimumRows = 0;
        foreach ($parsed['items'] as &$item) {
            $old = $existing[$item['ref']] ?? null;
            if (! $old && DB::table('product_catalog_mappings')->where('reference', $item['ref'])->exists()) {
                $errors[] = ['row' => $item['row'], 'message' => 'La REF '.$item['ref'].' tiene un mapeo histórico y fue modificada. Revisa su identidad antes de reimportar.'];
                $count++;
            }
            $old ? $updates++ : $creates++;
            $item['expected_product'] = $old ? $this->fingerprint($old) : null;
            $item['expected_stock'] = $location && $old ? (float) (DB::table('inventory_balances')->where('product_id', $old->id)->where('location_id', $location)->value('quantity') ?? 0) : 0;
            $item['expected_minimum'] = $location && $old ? $this->minimum($old->id, $location) : null;
            try {
                $this->validateTransition($item, $old, $stock);
                if ($item['minimum'] !== null) {
                    InventoryData::assert($location !== null, 'Selecciona la ubicación correspondiente a las existencias bajas del archivo.');
                }
                if ($stock && $item['stock'] !== null) {
                    $stockRows++;
                }
                if ($item['minimum'] !== null) {
                    $minimumRows++;
                }
            } catch (\App\Services\Inventory\InventoryException $e) {
                $errors[] = ['row' => $item['row'], 'message' => $e->getMessage()];
                $count++;
            }
            $rows[] = ['row' => $item['row'], 'ref' => $item['ref'], 'name' => $item['name'], 'action' => $old ? 'update' : 'create', 'price' => $item['price'], 'tracks_inventory' => $item['tracks_inventory'], 'stock' => $item['stock'], 'previous_stock' => $item['expected_stock']];
        }unset($item);
        $recipeErrors = $this->recipeErrors($parsed['items']);
        $errors = array_merge($errors, $recipeErrors);
        $count += count($recipeErrors);
        $summary = ['groups' => $parsed['groups'], 'variants' => count($parsed['items']), 'source_rows' => $parsed['source_rows'], 'creates' => $creates, 'updates' => $updates, 'stock_changes' => $stockRows, 'minimum_changes' => $minimumRows,
            'warnings' => array_values(array_filter([
                collect($parsed['items'])->contains(fn ($i) => ! $i['tracks_inventory']) ? 'Las referencias marcadas N conservan el control de inventario desactivado.' : null,
                ! $stock && collect($parsed['items'])->contains(fn ($i) => $i['stock'] !== null) ? 'Las existencias del archivo no se aplicarán: elegiste importar solo catálogo.' : null,
                'Los saldos y mínimos vacíos se conservan; no se interpretan como cero.',
                'Cada presentación es una referencia independiente; no se convierten cajas a piezas.',
                'Los artículos nuevos conservan la revisión documental requerida hasta que un usuario autorizado los clasifique.',
            ]))];
        $id = (string) Str::uuid();
        if ($count === 0) {
            DB::table('product_csv_imports')->insert(['id' => $id, 'user_id' => $actor->id, 'file_hash' => hash_file('sha256', $path), 'payload' => json_encode(['items' => $parsed['items'], 'options' => ['location_id' => $location, 'apply_stock' => $stock, 'product_role_id' => (int) $options['product_role_id']]], JSON_THROW_ON_ERROR), 'summary' => json_encode($summary, JSON_THROW_ON_ERROR), 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['id' => $count === 0 ? $id : null, 'valid' => $count === 0, 'summary' => $summary, 'rows' => array_slice($rows, 0, 50), 'preview_limit' => 50, 'errors' => array_slice($errors, 0, 200), 'error_count' => $count, 'repair_required' => $legacyGroups ? ['groups' => count($legacyGroups), 'handles' => array_column($legacyGroups, 'handle')] : null];
    }

    public function show(User $actor, string $id): array
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');

        return app(InventoryTransaction::class)->run(function () use ($actor, $id) {
            $row = DB::table('product_csv_imports')->where('id', $id)->where('user_id', $actor->id)->lockForUpdate()->first();
            abort_unless($row, 404);
            $payload = InventoryData::json($row->payload);
            $rows = array_map(fn ($i) => ['row' => $i['row'], 'ref' => $i['ref'], 'name' => $i['name'], 'price' => $i['price'], 'tracks_inventory' => $i['tracks_inventory'], 'stock' => $i['stock'], 'previous_stock' => $i['expected_stock'], 'action' => $i['expected_product'] ? 'update' : 'create'], array_slice($payload['items'] ?? [], 0, 50));

            return ['id' => $row->id, 'valid' => ! $row->confirmed_at && now()->lt($row->expires_at), 'confirmed' => (bool) $row->confirmed_at, 'summary' => InventoryData::json($row->summary), 'options' => $payload['options'] ?? null, 'rows' => $rows, 'errors' => [], 'error_count' => 0, 'result' => $row->result ? InventoryData::json($row->result) : null];
        });
    }

    public function confirm(User $actor, string $id): array
    {
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.import', 'products.manage');
        app(InventoryAccess::class)->authorize($actor, 'products.manage');

        return app(InventoryTransaction::class)->run(function () use ($actor, $id) {
            $import = DB::table('product_csv_imports')->where('id', $id)->where('user_id', $actor->id)->lockForUpdate()->first();
            abort_unless($import, 404);
            if ($import->confirmed_at) {
                return InventoryData::json($import->result);
            }
            InventoryData::assert(now()->lt($import->expires_at), 'La vista previa caducó. Carga nuevamente el archivo.', 'CSV_PREVIEW_EXPIRED');
            $payload = InventoryData::json($import->payload);
            $options = $payload['options'];
            $items = $payload['items'];
            $location = $options['location_id'];
            $stock = $options['apply_stock'];
            $this->authorizeLocation($actor, $location, $stock);
            $role = DB::table('product_roles')->where('id', $options['product_role_id'])->first();
            InventoryData::assert($role !== null, 'El tipo de producto ya no está disponible.');
            $current = $this->resolve(array_column($items, 'ref'), true);
            foreach ($items as $item) {
                $old = $current[$item['ref']] ?? null;
                if (($old ? $this->fingerprint($old) : null) !== $item['expected_product']) {
                    throw new \App\Services\Inventory\InventoryException('El catálogo cambió desde la vista previa. Revisa nuevamente el archivo.', 'CSV_PREVIEW_STALE', [], 409);
                }
                $this->validateTransition($item, $old, $stock);
                if ($stock && $item['stock'] !== null) {
                    $actual = $old ? (float) (DB::table('inventory_balances')->where('product_id', $old->id)->where('location_id', $location)->value('quantity') ?? 0) : 0.0;
                    if ($actual !== (float) $item['expected_stock']) {
                        throw new \App\Services\Inventory\InventoryException('Las existencias cambiaron. Genera otra vista previa.', 'CSV_PREVIEW_STALE', [], 409);
                    }
                }
                if ($item['minimum'] !== null && $old && $this->minimum($old->id, $location) !== $item['expected_minimum']) {
                    throw new \App\Services\Inventory\InventoryException('El mínimo cambió. Genera otra vista previa.', 'CSV_PREVIEW_STALE', [], 409);
                }
            }
            InventoryData::assert(! $this->recipeErrors($items), 'La composición cambió o contiene referencias inválidas. Genera otra vista previa.');
            $products = [];
            $created = 0;
            $updated = 0;
            $movements = [];
            $affected = [];
            foreach ($items as $item) {
                $old = $current[$item['ref']] ?? null;
                $old ? $updated++ : $created++;
                $category = null;
                if ($item['category'] !== '') {
                    $category = DB::table('categories')->where('name', $item['category'])->value('id') ?? InventoryData::insert('categories', ['name' => $item['category'], 'code' => 'CSV-'.substr(hash('sha256', $item['category']), 0, 24), 'active' => true]);
                }
                $values = ['name' => $item['name'], 'sku' => $item['ref'], 'tracks_inventory' => $item['tracks_inventory'], 'is_sellable' => $item['is_sellable'], 'unit' => $this->unit($item)];
                if (! $old || $item['description'] !== '') {
                    $values['description'] = $item['description'];
                }
                if (! $old || $item['category'] !== '') {
                    $values['category_id'] = $category;
                }
                if (! $old) {
                    $values['product_role_id'] = $options['product_role_id'];
                }
                if ($item['cost'] !== null) {
                    $values['purchase_cost'] = $item['cost'];
                }if ($item['price'] !== null) {
                    $values['sale_price'] = $item['price'];
                }
                $saved = app(ProductCatalogService::class)->save($values, $actor->id, $old?->id);
                $pid = $saved['id'];
                $products[$item['ref']] = $pid;
                DB::table('product_csv_variants')->updateOrInsert(['product_id' => $pid], ['reference' => $item['ref'], 'handle' => $item['handle'], 'base_name' => $item['base_name'], 'sold_by_weight' => $item['sold_by_weight'], 'options' => json_encode($item['options'], JSON_THROW_ON_ERROR), 'barcode' => $item['barcode'] ?: (DB::table('product_csv_variants')->where('product_id', $pid)->value('barcode') ?? null), 'position' => $item['position'], 'created_at' => now(), 'updated_at' => now()]);
                if ($item['minimum'] !== null) {
                    DB::table('inventory_stock_policies')->updateOrInsert(['product_id' => $pid, 'location_id' => $location], ['minimum_stock' => $item['minimum'], 'updated_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
                    if ($item['tracks_inventory']) {
                        app(InventoryTransaction::class)->stock($pid, $location, $actor->id);
                    }
                }
                if ($stock && $item['stock'] !== null) {
                    $count = app(InventoryMovementService::class)->count(['product_id' => $pid, 'location_id' => $location, 'quantity' => $item['stock'], 'expected_quantity' => $item['expected_stock'], 'purpose' => 'correction', 'notes' => 'Importación CSV '.$id.' · fila '.$item['row'].' · REF '.$item['ref']], $actor->id);
                    if ($count['movement_id']) {
                        $movements[] = $count['movement_id'];
                    }foreach ($count['affected_events'] as $event) {
                        $affected[$event['event_id']] = true;
                    }
                }
            }
            $catalogMap = app(ProductCatalogGrouping::class)->ready() ? app(ProductCatalogGrouping::class)->attach($items, $products) : [];
            foreach ($items as $item) {
                $pid = $products[$item['ref']];
                if (! $item['components']) {
                    continue;
                }
                $recipe = [];
                foreach ($item['components'] as $component) {
                    $componentId = $products[$component['ref']] ?? $this->resolve([$component['ref']])->first()?->id;
                    $recipe[$componentId] = ['quantity' => $component['quantity'], 'price' => 0];
                }
                // Only this product's composition is replaced; package/event snapshots remain historical.
                DB::table('productables')->where('productable_type', Product::class)->where('productable_id', $pid)->delete();
                foreach ($recipe as $componentId => $pivot) {
                    DB::table('productables')->insert(['productable_type' => Product::class, 'productable_id' => $pid, 'product_id' => $componentId] + $pivot + ['created_at' => now(), 'updated_at' => now()]);
                }
            }
            app(InventoryTransaction::class)->flushStock();
            $events = [];
            foreach (array_keys($affected) as $event) {
                $s = app(\App\Services\Inventory\InventorySupplyService::class)->event($event, false);
                $events[] = collect($s)->only(['event_id', 'missing', 'label'])->all();
            }
            $result = ['main_products' => count(array_unique(array_column($catalogMap, 'product_id'))), 'presentations' => count($items), 'affected_events' => $events, 'import_id' => $id, 'created' => $created, 'updated' => $updated, 'variants' => count($items), 'movement_ids' => $movements];
            DB::table('product_csv_imports')->where('id', $id)->update(['confirmed_at' => now(), 'payload' => null, 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'products_csv_imported', 'product_csv_import', 0, ['import_id' => $id, 'file_hash' => $import->file_hash] + $result);

            return $result;
        });
    }

    public function resolve(array $references, bool $lock = false)
    {
        $query = Product::where(fn ($q) => $q->whereIn('sku', $references)->orWhere(fn ($q) => $q->where(fn ($q) => $q->whereNull('sku')->orWhere('sku', ''))->whereIn('id', DB::table('product_csv_variants')->whereIn('reference', $references)->select('product_id'))))->orderBy('id');
        $rows = ($lock ? $query->lockForUpdate() : $query)->get();
        $metadata = DB::table('product_csv_variants')->whereIn('product_id', $rows->pluck('id'))->pluck('reference', 'product_id');

        return $rows->mapWithKeys(fn ($p) => [$p->sku ?: $metadata[$p->id] => $p]);
    }

    private function authorizeLocation(User $actor, ?int $location, bool $stock): void
    {
        if ($stock) {
            app(InventoryAccess::class)->authorize($actor, 'inventory.adjust');
            InventoryData::assert($location !== null, 'Selecciona la ubicación para importar existencias.');
        }
        if ($location !== null) {
            app(WarehouseScope::class)->assert($actor, $location);
            app(\App\Services\Inventory\InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $location));
        }
    }

    private function unit(array $item): string
    {
        return $item['sold_by_weight'] ? 'kg' : (count(array_filter(array_column($item['options'], 'value'))) == 1 && mb_strlen($item['options'][0]['value']) <= 100 && $item['options'][0]['value'] !== '' ? $item['options'][0]['value'] : 'pz');
    }

    private function minimum(int $product, int $location): ?string
    {
        return DB::table('inventory_stock_policies')->where('product_id', $product)->where('location_id', $location)->value('minimum_stock');
    }

    private function fingerprint(Product $product): string
    {
        return hash('sha256', json_encode([$product->getAttributes(), DB::table('products')->where('id', $product->catalog_parent_id ?? $product->id)->first(), DB::table('product_presentations')->where('inventory_product_id', $product->id)->first(), DB::table('sale_stock_reconciliations')->where('product_id', $product->id)->orderBy('id')->get(['id', 'status', 'quantity']), DB::table('product_csv_variants')->where('product_id', $product->id)->first(), DB::table('productables')->where('productable_type', Product::class)->where('productable_id', $product->id)->orderBy('product_id')->get()], JSON_THROW_ON_ERROR));
    }

    private function validateTransition(array $item, ?Product $old, bool $stock): void
    {
        if ($stock && $item['stock'] !== null) {
            InventoryData::assert($item['tracks_inventory'], 'Una referencia con existencias debe marcar Seguir el Inventario = Y.');
        }
        if (! $old) {
            return;
        }
        if (! $item['tracks_inventory']) {
            InventoryData::assert(! $old->tracks_individual_assets, 'Los activos identificados deben conservar el control de inventario.');
        }
        if ($stock && $item['stock'] !== null) {
            InventoryData::assert(! $old->tracks_individual_assets, 'Los activos requieren captura identificada; no se ajustan mediante este CSV.');
        }
        if (! $item['tracks_inventory']) {
            InventoryData::assert(! DB::table('inventory_balances')->where('product_id', $old->id)->where('quantity', '!=', 0)->exists() && ! DB::table('requirement_allocations')->where('product_id', $old->id)->whereIn('status', ['reserved', 'picked'])->exists(), 'La referencia '.$item['ref'].' tiene mercancía o reservas: concilia antes de desactivar el inventario.');
        }
        if ($old->unit !== $this->unit($item)) {
            InventoryData::assert(! DB::table('inventory_movements')->where('product_id', $old->id)->exists() && ! DB::table('requirement_allocations')->where('product_id', $old->id)->whereIn('status', ['reserved', 'picked'])->exists(), 'La referencia '.$item['ref'].' tiene historial: conserva su unidad y presentación antes de importarla.');
        }
    }

    private function recipeErrors(array $items): array
    {
        $errors = [];
        $refs = array_column($items, 'ref');
        $meta = DB::table('product_csv_variants')->pluck('reference', 'product_id');
        $known = [];
        foreach (Product::get(['id', 'sku']) as $p) {
            $ref = $p->sku ?: ($meta[$p->id] ?? null);
            if ($ref !== null) {
                $known[$ref] = $p->id;
            }
        }$idsToRefs = array_flip($known);
        $graph = [];
        foreach (DB::table('productables')->where('productable_type', Product::class)->get(['productable_id', 'product_id']) as $edge) {
            if (isset($idsToRefs[$edge->productable_id],$idsToRefs[$edge->product_id])) {
                $graph[$idsToRefs[$edge->productable_id]][] = $idsToRefs[$edge->product_id];
            }
        }
        foreach ($items as $item) {
            $graph[$item['ref']] = array_column($item['components'], 'ref');
            foreach ($item['components'] as $component) {
                if (! isset($known[$component['ref']]) && ! in_array($component['ref'], $refs, true)) {
                    $errors[] = ['row' => $item['row'], 'message' => 'No existe la REF del componente '.$component['ref'].'. Inclúyela en el archivo o créala antes.'];
                }
            }
        }
        $states = [];
        $visit = function (string $ref, int $depth = 0) use (&$visit, $graph, &$states): bool {
            if ($depth > 512) {
                return false;
            }if (isset($states[$ref])) {
                return $states[$ref] === 2;
            }$states[$ref] = 1;
            foreach ($graph[$ref] ?? [] as $child) {
                if (! $visit((string) $child, $depth + 1)) {
                    $states[$ref] = 3;

                    return false;
                }
            }$states[$ref] = 2;

            return true;
        };
        foreach ($items as $item) {
            if (! $visit($item['ref'])) {
                $errors[] = ['row' => $item['row'], 'message' => 'Los componentes de '.$item['ref'].' forman un ciclo o superan 512 niveles.'];
            }
        }

        return $errors;
    }
}
