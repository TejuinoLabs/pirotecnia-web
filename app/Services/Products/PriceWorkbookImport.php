<?php

namespace App\Services\Products;

use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PriceWorkbookImport
{
    public const LABELS = ['public' => 'Público', 'medium' => 'Medio mayoreo', 'credit' => 'Mayoreo crédito', 'wholesale' => 'Mayoreo'];

    public function permit(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        app(InventoryAccess::class)->authorize($actor, 'prices.view');
    }

    public function preview(User $actor, string $path, ?string $costColumn = null): array
    {
        $this->permit($actor);
        $parsed = app(PriceWorkbookReader::class)->read($path, $costColumn);
        $presentations = $this->presentations()->orderBy('root.name')->orderBy('p.id')->limit(5001)->get($this->columns());
        abort_if($presentations->count() > 5000, 422, 'El catálogo supera las 5,000 presentaciones permitidas por este importador. Utiliza la matriz o su importación CSV.');
        $names = [];
        foreach ($presentations as $presentation) {
            foreach (array_unique([$presentation->product_name, $presentation->stock_name]) as $name) {
                $names[$this->nameKey($name)][$presentation->id] = $presentation->id;
            }
        }
        $searchLabels = $presentations->mapWithKeys(fn ($p) => [$p->id => $this->searchKey($p->product_name.' '.$p->name.' '.$p->sku)])->all();
        $existingNames = $this->existingNames();
        $draft = DB::table('price_workbook_drafts')->where('user_id', $actor->id)->where('source_hash', $this->sourceHash($parsed['rows']))->first();
        $state = $draft ? json_decode($draft->state, true, flags: JSON_THROW_ON_ERROR) : null;
        $saved = collect($state['matches'] ?? [])->keyBy('row');
        $byId = $presentations->keyBy('id');
        $rows = array_map(function ($row) use ($names, $existingNames, $searchLabels, $saved, $byId) {
            $candidates = array_values($names[$this->nameKey($row['name'])] ?? []);
            if (count($candidates) === 0) {
                $term = preg_match('/\bcake\s+([^\s]+)/iu', $row['name'], $match) ? $match[1] : $row['name'];
                $words = preg_split('/\s+/u', $this->searchKey($term), -1, PREG_SPLIT_NO_EMPTY);
                $candidates = $words ? array_keys(array_filter($searchLabels, function ($label) use ($words) {
                    foreach ($words as $word) {
                        if (! str_contains($label, $word)) {
                            return false;
                        }
                    }

                    return true;
                })) : [];
            }
            $row += ['presentation_id' => count($candidates) === 1 ? $candidates[0] : null, 'name_exists' => isset($existingNames[$this->nameKey($row['name'])])];
            if ($previous = $saved->get($row['row'])) {
                $p = $byId->get($previous['presentation_id']);
                $stale = $previous['presentation_id'] !== null && (! $p || ! hash_equals($previous['presentation_identity'], $this->identity($p)));
                $row = array_merge($row, $previous, ['presentation_id' => $stale ? null : $previous['presentation_id'], 'link_warning' => $stale ? 'La presentación guardada cambió o ya no existe. Vuelve a vincular esta fila.' : null]);
            }

            return $row;
        }, $parsed['rows']);
        usort($rows, fn ($a, $b) => ((int) (! empty($a['presentation_id']) && empty($a['create'])) <=> (int) (! empty($b['presentation_id']) && empty($b['create']))) ?: $a['row'] <=> $b['row']);

        return $parsed + ['token' => $this->seal($actor, 'source', ['rows' => $parsed['rows'], 'errors' => $parsed['errors'], 'format' => $parsed['format'] ?? 'prices']),
            'matches' => $rows, 'presentations' => $presentations, 'types' => DB::table('client_types')->orderBy('name')->get(['id', 'name']),
            'roles' => DB::table('product_roles')->orderBy('name')->get(['id', 'name']), 'labels' => self::LABELS,
            'locations' => app(\App\Services\Inventory\CatalogStockBatch::class)->locations($actor),
            'can_import_stock' => app(InventoryAccess::class)->allows($actor, 'inventory.adjust'),
            'draft' => ['revision' => (int) ($draft->revision ?? 0), 'state' => $state, 'updated_at' => $draft->updated_at ?? null]];
    }

    public function saveProgress(User $actor, array $input): array
    {
        $this->permit($actor);
        $data = Validator::make($input, [
            'token' => ['required', 'string', 'max:1000000'], 'revision' => ['required', 'integer', 'min:0'],
            'state' => ['required', 'array:matches,types,new_product,page,stock'],
            'state.stock' => ['sometimes', 'array:apply,location_id'], 'state.stock.apply' => ['required_with:state.stock', 'boolean'],
            'state.stock.location_id' => ['nullable', 'integer'],
            'state.page' => ['required', 'integer', 'min:1', 'max:50'],
            'state.types' => ['required', 'array:public,medium,credit,wholesale'],
            'state.types.*' => ['nullable', 'integer', 'exists:client_types,id'],
            'state.new_product' => ['required', 'array:product_role_id,unit,active'],
            'state.new_product.product_role_id' => ['nullable', 'integer', 'exists:product_roles,id'],
            'state.new_product.unit' => ['nullable', 'string', 'max:100'], 'state.new_product.active' => ['required', 'boolean'],
            'state.matches' => ['required', 'array', 'min:1', 'max:500'],
            'state.matches.*' => ['required', 'array:row,selected,create,presentation_id,newName,newRole,newUnit,search'],
            'state.matches.*.row' => ['required', 'integer', 'distinct'],
            'state.matches.*.selected' => ['required', 'boolean'], 'state.matches.*.create' => ['required', 'boolean'],
            'state.matches.*.presentation_id' => ['nullable', 'integer'],
            'state.matches.*.newName' => ['nullable', 'string', 'max:255'], 'state.matches.*.newRole' => ['nullable', 'integer'],
            'state.matches.*.newUnit' => ['nullable', 'string', 'max:100'], 'state.matches.*.search' => ['nullable', 'string', 'max:1200'],
        ])->validate();
        // Linking is a durable draft, not permission to write old financial values.
        $source = $this->open($actor, 'source', $data['token'], true);
        $sourceRows = collect($source['rows'])->keyBy('row');
        $identities = $this->presentations()->whereIn('p.id', array_column($data['state']['matches'], 'presentation_id'))->get($this->columns())->keyBy('id');
        $roleIds = array_filter(array_column($data['state']['matches'], 'newRole'));
        $roles = DB::table('product_roles')->whereIn('id', array_unique($roleIds))->pluck('id')->flip();
        $state = $data['state'];
        $state['matches'] = array_map(function ($match) use ($sourceRows, $identities, $roles) {
            abort_if(filled($match['newRole'] ?? null) && ! $roles->has($match['newRole']), 422, 'Un tipo de artículo ya no está disponible. Revisa las altas preparadas.');
            abort_unless($sourceRows->has($match['row']), 422, 'Una fila no corresponde al archivo cargado.');
            $p = empty($match['create']) ? $identities->get($match['presentation_id'] ?? null) : null;
            abort_if(! empty($match['presentation_id']) && empty($match['create']) && ! $p, 422, 'Una presentación ya no está disponible. Vuelve a cargar el archivo para recuperar tu avance.');

            return ['row' => (int) $match['row'], 'selected' => (bool) $match['selected'], 'create' => (bool) $match['create'],
                'presentation_id' => $p ? (int) $p->id : null, 'presentation_identity' => $p ? $this->identity($p) : null,
                'newName' => $match['newName'] ?? $sourceRows[$match['row']]['name'], 'newRole' => filled($match['newRole'] ?? null) ? (int) $match['newRole'] : null,
                'newUnit' => $match['newUnit'] ?? '', 'search' => $match['search'] ?? ''];
        }, $state['matches']);
        usort($state['matches'], fn ($a, $b) => $a['row'] <=> $b['row']);
        $state['types'] = collect(array_keys(self::LABELS))->mapWithKeys(fn ($key) => [$key => filled($state['types'][$key] ?? null) ? (int) $state['types'][$key] : null])->all();
        $state['new_product'] = ['product_role_id' => filled($state['new_product']['product_role_id'] ?? null) ? (int) $state['new_product']['product_role_id'] : null, 'unit' => $state['new_product']['unit'] ?? 'pz', 'active' => (bool) $state['new_product']['active']];
        $state['page'] = (int) $state['page'];
        $json = json_encode($state, JSON_THROW_ON_ERROR);

        return DB::transaction(function () use ($actor, $source, $data, $json) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->firstOrFail();
            $key = ['user_id' => $actor->id, 'source_hash' => $this->sourceHash($source['rows'])];
            $draft = DB::table('price_workbook_drafts')->where($key)->lockForUpdate()->first();
            // The same saved payload also recovers an acknowledged write whose response was lost.
            $same = $draft && json_decode($draft->state, true) == json_decode($json, true);
            abort_unless($same || (int) ($draft->revision ?? 0) === (int) $data['revision'], 409, 'El avance cambió en otra pestaña. Vuelve a cargar el archivo para recuperarlo sin sobrescribirlo.');
            if (! $same) {
                $values = ['state' => $json, 'revision' => (int) ($draft->revision ?? 0) + 1, 'updated_at' => now()];
                if ($draft) {
                    DB::table('price_workbook_drafts')->where('id', $draft->id)->update($values);
                } else {
                    DB::table('price_workbook_drafts')->insert($key + $values + ['created_at' => now()]);
                }
            }
            $draft = DB::table('price_workbook_drafts')->where($key)->first();

            return ['revision' => (int) $draft->revision, 'updated_at' => $draft->updated_at];
        });
    }

    public function review(User $actor, array $input): array
    {
        $this->permit($actor);
        $data = Validator::make($input, [
            'token' => ['required', 'string', 'max:1000000'], 'types' => ['required', 'array:public,medium,credit,wholesale'],
            ...collect(array_keys(self::LABELS))->mapWithKeys(fn ($key) => ['types.'.$key => ['required', 'integer', 'distinct', 'exists:client_types,id']])->all(),
            'matches' => ['required', 'array', 'min:1', 'max:500'], 'matches.*.row' => ['required', 'integer', 'distinct'],
            'matches.*.presentation_id' => ['nullable', 'integer', 'exists:product_presentations,id'],
            'matches.*.create' => ['sometimes', 'boolean'], 'matches.*.name' => ['nullable', 'string', 'max:255'],
            'matches.*.product_role_id' => ['nullable', 'integer', 'exists:product_roles,id'], 'matches.*.unit' => ['nullable', 'string', 'max:100'],
            'new_product' => ['sometimes', 'array:product_role_id,unit,active'], 'new_product.product_role_id' => ['nullable', 'integer', 'exists:product_roles,id'],
            'new_product.unit' => ['nullable', 'string', 'max:100'], 'new_product.active' => ['sometimes', 'boolean'],
            'stock' => ['sometimes', 'array:apply,location_id'], 'stock.apply' => ['required_with:stock', 'boolean'],
            'stock.location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames([
            'token' => 'archivo revisado', 'types' => 'tipos de cliente', 'types.public' => 'tipo de público',
            'types.medium' => 'tipo de medio mayoreo', 'types.credit' => 'tipo de mayoreo crédito', 'types.wholesale' => 'tipo de mayoreo',
            'matches' => 'filas seleccionadas', 'matches.*.row' => 'fila del Excel', 'matches.*.presentation_id' => 'presentación elegida',
        ])->validate();
        abort_unless(count(array_unique($data['types'])) === 4, 422, 'Asigna un tipo de cliente distinto a cada tarifa.');
        $source = $this->open($actor, 'source', $data['token'], true);
        abort_if(count($source['errors']) > 0, 422, 'Corrige las filas con errores en el archivo y vuelve a cargarlo.');
        $sourceRows = collect($source['rows'])->keyBy('row');
        $stockLocation = null;
        if (! empty($data['stock']['apply'])) {
            abort_unless(($source['format'] ?? '') === 'polvorin', 422, 'Este formato no contiene existencias de polvorín.');
            abort_unless(! empty($data['stock']['location_id']), 422, 'Selecciona el polvorín o almacén de destino.');
            $stockLocation = (int) $data['stock']['location_id'];
            app(WorkbookStockImport::class)->authorize($actor, $stockLocation);
        }
        $identities = $this->presentations()->whereIn('p.id', array_column($data['matches'], 'presentation_id'))->get($this->columns())->keyBy('id');
        $duplicates = collect($data['matches'])->filter(fn ($match) => empty($match['create']) && ! empty($match['presentation_id']))->groupBy('presentation_id')->filter(fn ($matches) => $matches->count() > 1);
        $errors = [];
        foreach ($duplicates as $presentationId => $matches) {
            $p = $identities->get($presentationId);
            $rows = $matches->map(fn ($match) => 'fila '.$match['row'].' «'.($sourceRows->get($match['row'])['name'] ?? 'Artículo no disponible').'»')->implode(', ');
            $message = 'La presentación «'.($p ? $p->product_name.' · '.$p->name.' · SKU '.$p->sku : $presentationId).'» está elegida en '.$rows.'. Elige otra presentación u omite una de esas filas.';
            foreach ($data['matches'] as $index => $match) {
                if (empty($match['create']) && (string) ($match['presentation_id'] ?? '') === (string) $presentationId) {
                    $errors['matches.'.$index.'.presentation_id'] = $message;
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $prices = DB::table('price_list_items')->whereIn('product_presentetion_id', $identities->keys())->whereIn('client_type_id', $data['types'])->get()->keyBy(fn ($row) => $row->product_presentetion_id.':'.$row->client_type_id);
        $entries = [];
        $seenStock = [];
        $existingNames = $this->existingNames();
        $newNames = [];
        foreach ($data['matches'] as $index => $match) {
            $row = $sourceRows->get($match['row']);
            abort_unless($row, 422, 'Una fila no corresponde al archivo revisado.');
            if (! empty($match['create'])) {
                $new = [
                    'name' => $match['name'] ?? $row['name'], 'product_role_id' => $match['product_role_id'] ?? $data['new_product']['product_role_id'] ?? null,
                    'unit' => $match['unit'] ?? $data['new_product']['unit'] ?? 'pz', 'active' => (bool) ($data['new_product']['active'] ?? false),
                ];
                try {
                    app(ProductAuthoringService::class)->validateSection($actor, 'general', $new);
                } catch (ValidationException $error) {
                    $fields = [];
                    foreach ($error->errors() as $field => $messages) {
                        $fields['matches.'.$index.'.'.$field] = $messages;
                    }
                    throw ValidationException::withMessages($fields);
                }
                $key = $this->nameKey($new['name']);
                if (isset($existingNames[$key]) || isset($newNames[$key])) {
                    throw ValidationException::withMessages(['matches.'.$index.'.name' => 'Ya existe un artículo llamado «'.$new['name'].'». Vincula su presentación o cambia explícitamente el nombre del artículo nuevo.']);
                }
                $newNames[$key] = true;
                $new['role_name'] = DB::table('product_roles')->where('id', $new['product_role_id'])->value('name');
                $tariffs = [];
                foreach ($data['types'] as $key => $type) {
                    if ($row['prices'][$key] !== null) {
                        $tariffs[] = ['presentation_id' => null, 'client_type_id' => $type, 'price' => $row['prices'][$key], 'expected_price' => null];
                    }
                }
                $entries[] = ['row' => $row['row'], 'name' => $row['name'], 'presentation' => $new['name'].' · Unidad ('.$new['unit'].') · Nuevo',
                    'new_product' => $new, 'presentation_id' => null, 'product_id' => null, 'stock_product_id' => null,
                    'cost' => $row['cost'], 'expected_cost' => null, 'expected_presentation_cost' => null, 'prices' => $tariffs];

                continue;
            }
            $p = $identities->get($match['presentation_id'] ?? null);
            if (! $p) {
                throw ValidationException::withMessages(['matches.'.$index.'.presentation_id' => 'La presentación ya no está disponible. Revisa las coincidencias de esta fila.']);
            }
            abort_if(isset($seenStock[$p->stock_product_id]), 422, 'Dos filas apuntan a la misma referencia de inventario. Revisa las presentaciones elegidas.');
            $seenStock[$p->stock_product_id] = true;
            $tariffs = [];
            foreach ($data['types'] as $key => $type) {
                if ($row['prices'][$key] === null) {
                    continue; // A blank never deletes an existing tariff.
                }
                $old = $prices->get($p->id.':'.$type);
                if ($old && $old->currency !== 'MXN') {
                    throw ValidationException::withMessages(['matches.'.$index.'.presentation_id' => 'La presentación '.$p->sku.' tiene una tarifa en otra moneda.']);
                }
                $tariffs[] = ['presentation_id' => $p->id, 'client_type_id' => $type, 'price' => $row['prices'][$key], 'expected_price' => $old ? Fixed::money((int) $old->price) : null];
            }
            $entries[] = ['row' => $row['row'], 'name' => $row['name'], 'presentation' => $p->product_name.' · '.$p->name.' · '.$p->sku, 'expected_identity' => $this->identity($p),
                'presentation_id' => $p->id, 'product_id' => $p->product_id, 'stock_product_id' => $p->stock_product_id,
                'cost' => $row['cost'], 'expected_cost' => $this->cost($p->purchase_cost), 'expected_presentation_cost' => $this->cost($p->cost), 'prices' => $tariffs];
        }
        foreach ($entries as &$entry) {
            $quantity = $sourceRows[$entry['row']]['stock'] ?? null;
            if ($stockLocation !== null && $quantity !== null) {
                $snapshot = app(WorkbookStockImport::class)->snapshot($entry['stock_product_id'], $stockLocation);
                $entry['stock'] = ['quantity' => $quantity, 'previous_quantity' => $snapshot['quantity'], 'version' => $snapshot['version']];
            }
        }
        unset($entry);
        $typeNames = DB::table('client_types')->whereIn('id', $data['types'])->pluck('name', 'id');

        return ['plan' => $this->seal($actor, 'plan', ['entries' => $entries, 'types' => $data['types'], 'type_names' => $typeNames->all(), 'stock_location_id' => $stockLocation,
            'source_hash' => $this->sourceHash($source['rows']), 'draft_revision' => (int) (DB::table('price_workbook_drafts')->where('user_id', $actor->id)->where('source_hash', $this->sourceHash($source['rows']))->value('revision') ?? 0)]),
            'entries' => $entries, 'types' => $typeNames, 'price_count' => collect($entries)->sum(fn ($entry) => count($entry['prices'])),
            'stock_count' => collect($entries)->filter(fn ($entry) => isset($entry['stock']))->count(),
            'stock_location' => $stockLocation ? DB::table('inventory_locations')->where('id', $stockLocation)->value('name') : null,
            'create_count' => collect($entries)->filter(fn ($entry) => isset($entry['new_product']))->count(), 'omitted_rows' => count($source['rows']) - count($entries)];
    }

    public function confirm(User $actor, array $input): array
    {
        $this->permit($actor);
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'plan' => ['required', 'string', 'max:2000000']])->validate();
        $plan = $this->open($actor, 'plan', $data['plan'], true);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'catalog:price-workbook', $data, function () use ($actor, $plan) {
            // An already committed UUID can still recover its result after expiration.
            abort_unless($plan['_expires'] >= now()->timestamp, 409, 'La revisión de precios venció. Vuelve a revisar los cambios; tus vinculaciones se conservan.');
            if (isset($plan['source_hash'], $plan['draft_revision'])) {
                $revision = (int) (DB::table('price_workbook_drafts')->where('user_id', $actor->id)->where('source_hash', $plan['source_hash'])->value('revision') ?? 0);
                abort_unless($revision === $plan['draft_revision'], 409, 'El avance cambió desde la revisión. Recupera el avance guardado y vuelve a revisar los cambios.');
            }
            // All changes, including the matrix's batches, belong to this transaction.
            $types = DB::table('client_types')->orderBy('id')->lockForUpdate()->get(['id', 'name'])->keyBy('id');
            foreach ($plan['type_names'] as $id => $name) {
                abort_unless(isset($types[$id]) && $types[$id]->name === $name, 409, 'Los tipos de cliente cambiaron. Repite la revisión.');
            }
            $entries = collect($plan['entries'])->sortBy('stock_product_id');
            $stockLocation = $plan['stock_location_id'] ?? null;
            if ($stockLocation !== null) {
                app(WorkbookStockImport::class)->authorize($actor, $stockLocation);
            }
            $rows = [];
            $created = 0;
            $resolved = [];
            $existingNames = $this->existingNames();
            foreach ($entries as $entry) {
                if (isset($entry['new_product'])) {
                    $new = $entry['new_product'];
                    $key = $this->nameKey($new['name']);
                    abort_if(isset($existingNames[$key]), 409, 'Se registró un artículo con el nombre «'.$new['name'].'» desde la revisión. Vuelve a vincularlo.');
                    abort_unless(DB::table('product_roles')->where('id', $new['product_role_id'])->value('name') === $new['role_name'], 409, 'El tipo de artículo cambió. Repite la revisión.');
                    $product = app(ProductCatalogService::class)->save([
                        'name' => $new['name'], 'unit' => $new['unit'], 'product_role_id' => $new['product_role_id'], 'active' => $new['active'],
                        'purchase_cost' => $entry['cost'], 'requires_document_review' => true, 'is_sellable' => true, 'tracks_inventory' => true,
                    ], $actor->id);
                    $presentationId = app(\App\Services\Cashier\PosPriceService::class)->presentation(\App\Models\Product::findOrFail($product['id']));
                    foreach ($entry['prices'] as $price) {
                        $rows[] = array_replace($price, ['presentation_id' => $presentationId]);
                    }
                    $existingNames[$key] = true;
                    $created++;
                    $resolved[$entry['row']] = $presentationId;
                    if (isset($entry['stock'])) {
                        app(WorkbookStockImport::class)->apply($actor, $product['id'], $stockLocation, $entry);
                    }

                    continue;
                }
                $stock = DB::table('products')->where('id', $entry['stock_product_id'])->lockForUpdate()->first();
                $p = DB::table('product_presentations')->where('id', $entry['presentation_id'])->lockForUpdate()->first();
                $root = DB::table('products')->where('id', $entry['product_id'])->first();
                abort_unless($stock && $root && $p && (int) $p->inventory_product_id === (int) $entry['stock_product_id'] && (int) $p->product_id === (int) $entry['product_id'], 409, 'Una presentación cambió. Repite la revisión.');
                $identity = (object) ['product_id' => $p->product_id, 'stock_product_id' => $p->inventory_product_id, 'name' => $p->name, 'sku' => $p->sku, 'unit' => $stock->unit,
                    'product_name' => $root->catalog_name ?: $root->name, 'is_active' => $p->is_active, 'root_active' => $root->active, 'stock_active' => $stock->active];
                abort_unless(hash_equals($entry['expected_identity'], $this->identity($identity)), 409, 'La identificación, unidad o estado de una presentación cambió. Repite la revisión.');
                abort_unless($this->cost($stock->purchase_cost) === $entry['expected_cost'] && $this->cost($p->cost) === $entry['expected_presentation_cost'], 409, 'El costo de compra cambió desde la revisión. No se aplicó la importación.');
                if (isset($entry['stock'])) {
                    app(WorkbookStockImport::class)->apply($actor, $entry['stock_product_id'], $stockLocation, $entry);
                }
                if ($entry['cost'] !== null) {
                    app(ProductCatalogService::class)->save(['purchase_cost' => $entry['cost']], $actor->id, $entry['stock_product_id']);
                }
                array_push($rows, ...$entry['prices']);
                $resolved[$entry['row']] = $entry['presentation_id'];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                app(PresentationPriceMatrix::class)->save($actor, ['request_id' => (string) Str::uuid(), 'rows' => $chunk]);
            }
            $this->rememberImportedLinks($actor, $plan, $resolved);
            app(AuditService::class)->record($actor->id, 'price_workbook_imported', 'price_workbook', 0, ['products' => $entries->count(), 'created' => $created, 'prices' => count($rows)]);

            return ['products' => $entries->count(), 'created' => $created, 'prices' => count($rows), 'stock_count' => $entries->filter(fn ($entry) => isset($entry['stock']))->count(), 'message' => 'Productos, costos, tarifas y existencias seleccionadas importados.'];
        });
    }

    private function rememberImportedLinks(User $actor, array $plan, array $resolved): void
    {
        if (! isset($plan['source_hash'], $plan['draft_revision'])) {
            return;
        }
        $draft = DB::table('price_workbook_drafts')->where('user_id', $actor->id)->where('source_hash', $plan['source_hash'])->lockForUpdate()->first();
        if (! $draft || (int) $draft->revision !== $plan['draft_revision']) {
            return; // A later linking session belongs to the operator; never overwrite it.
        }
        $identities = $this->presentations()->whereIn('p.id', array_values($resolved))->get($this->columns())->keyBy('id');
        $state = json_decode($draft->state, true, flags: JSON_THROW_ON_ERROR);
        foreach ($state['matches'] as &$match) {
            if ($p = $identities->get($resolved[$match['row']] ?? null)) {
                $match['presentation_id'] = (int) $p->id;
                $match['presentation_identity'] = $this->identity($p);
                $match['create'] = false;
                $match['search'] = '';
            }
        }
        unset($match);
        DB::table('price_workbook_drafts')->where('id', $draft->id)->update(['state' => json_encode($state, JSON_THROW_ON_ERROR), 'revision' => $draft->revision + 1, 'updated_at' => now()]);
    }

    private function presentations(): \Illuminate\Database\Query\Builder
    {
        return DB::table('product_presentations as p')->join('products as root', 'root.id', '=', 'p.product_id')->join('products as stock', 'stock.id', '=', 'p.inventory_product_id')
            ->whereNull('root.catalog_parent_id');
    }

    private function columns(): array
    {
        return ['p.id', 'p.product_id', 'p.inventory_product_id as stock_product_id', 'p.name', 'p.sku', 'p.cost', 'p.is_active', 'root.active as root_active', 'stock.active as stock_active', 'stock.purchase_cost', 'stock.unit', 'stock.name as stock_name', DB::raw("COALESCE(NULLIF(root.catalog_name, ''), root.name) as product_name")];
    }

    private function identity(object $p): string
    {
        return hash('sha256', json_encode([(int) $p->product_id, (int) $p->stock_product_id, $p->name, $p->sku, $p->unit, $p->product_name, (bool) $p->is_active, (bool) $p->root_active, (bool) $p->stock_active], JSON_THROW_ON_ERROR));
    }

    private function nameKey(string $name): string
    {
        return Str::ascii(mb_strtolower(preg_replace('/\s+/u', ' ', trim($name))));
    }

    private function searchKey(string $value): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', Str::ascii(mb_strtolower($value))));
    }

    private function sourceHash(array $rows): string
    {
        // Price corrections keep the same links; changed names or row identities require a new draft.
        return hash('sha256', json_encode(array_map(fn ($row) => [$row['row'], $row['name']], $rows), JSON_THROW_ON_ERROR));
    }

    private function existingNames(): array
    {
        $names = [];
        foreach (DB::table('products')->get(['name', 'catalog_name']) as $product) {
            foreach ([$product->name, $product->catalog_name] as $name) {
                if (filled($name)) {
                    $names[$this->nameKey($name)] = true;
                }
            }
        }

        return $names;
    }

    private function cost(mixed $cost): ?string
    {
        return $cost === null ? null : Fixed::money(Fixed::parse((string) $cost));
    }

    private function seal(User $actor, string $purpose, array $payload): string
    {
        return Crypt::encryptString(json_encode(['actor' => $actor->id, 'purpose' => $purpose, 'expires' => now()->addHour()->timestamp, 'payload' => $payload], JSON_THROW_ON_ERROR));
    }

    private function open(User $actor, string $purpose, string $token, bool $allowExpired = false): array
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            abort(422, 'La revisión no es válida. Vuelve a cargar el archivo.');
        }
        abort_unless($data['actor'] === $actor->id && $data['purpose'] === $purpose, 409, 'La revisión pertenece a otra cuenta. Carga el archivo con tu cuenta para continuar.');
        abort_unless($allowExpired || $data['expires'] >= now()->timestamp, 409, 'La revisión venció. Vuelve a revisar los cambios; tus vinculaciones se conservan.');

        return $data['payload'] + ['_expires' => $data['expires']];
    }
}
