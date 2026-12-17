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

class PriceWorkbookImport
{
    public const LABELS = ['public' => 'Público', 'medium' => 'Medio mayoreo', 'credit' => 'Mayoreo crédito', 'wholesale' => 'Mayoreo'];

    public function permit(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        app(InventoryAccess::class)->authorize($actor, 'prices.view');
    }

    public function preview(User $actor, string $path): array
    {
        $this->permit($actor);
        $parsed = app(PriceWorkbookReader::class)->read($path);
        $presentations = $this->presentations()->orderBy('root.name')->orderBy('p.id')->limit(5001)->get($this->columns());
        abort_if($presentations->count() > 5000, 422, 'El catálogo supera las 5,000 presentaciones permitidas por este importador. Utiliza la matriz o su importación CSV.');
        $names = [];
        foreach ($presentations as $presentation) {
            foreach (array_unique([$presentation->product_name, $presentation->stock_name]) as $name) {
                $names[$this->nameKey($name)][$presentation->id] = $presentation->id;
            }
        }
        $existingNames = $this->existingNames();
        $rows = array_map(function ($row) use ($names, $existingNames) {
            $candidates = array_values($names[$this->nameKey($row['name'])] ?? []);

            return $row + ['presentation_id' => count($candidates) === 1 ? $candidates[0] : null, 'name_exists' => isset($existingNames[$this->nameKey($row['name'])])];
        }, $parsed['rows']);

        return $parsed + ['token' => $this->seal($actor, 'source', ['rows' => $parsed['rows'], 'errors' => $parsed['errors']]),
            'matches' => $rows, 'presentations' => $presentations, 'types' => DB::table('client_types')->orderBy('name')->get(['id', 'name']),
            'roles' => DB::table('product_roles')->orderBy('name')->get(['id', 'name']), 'labels' => self::LABELS];
    }

    public function review(User $actor, array $input): array
    {
        $this->permit($actor);
        $data = Validator::make($input, [
            'token' => ['required', 'string', 'max:1000000'], 'types' => ['required', 'array:public,medium,credit,wholesale'],
            ...collect(array_keys(self::LABELS))->mapWithKeys(fn ($key) => ['types.'.$key => ['required', 'integer', 'distinct', 'exists:client_types,id']])->all(),
            'matches' => ['required', 'array', 'min:1', 'max:500'], 'matches.*.row' => ['required', 'integer', 'distinct'],
            'matches.*.presentation_id' => ['nullable', 'integer', 'distinct', 'exists:product_presentations,id'],
            'matches.*.create' => ['sometimes', 'boolean'], 'matches.*.name' => ['nullable', 'string', 'max:255'],
            'matches.*.product_role_id' => ['nullable', 'integer', 'exists:product_roles,id'], 'matches.*.unit' => ['nullable', 'string', 'max:100'],
            'new_product' => ['sometimes', 'array:product_role_id,unit,active'], 'new_product.product_role_id' => ['nullable', 'integer', 'exists:product_roles,id'],
            'new_product.unit' => ['nullable', 'string', 'max:100'], 'new_product.active' => ['sometimes', 'boolean'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames([
            'token' => 'archivo revisado', 'types' => 'tipos de cliente', 'types.public' => 'tipo de público',
            'types.medium' => 'tipo de medio mayoreo', 'types.credit' => 'tipo de mayoreo crédito', 'types.wholesale' => 'tipo de mayoreo',
            'matches' => 'filas seleccionadas', 'matches.*.row' => 'fila del Excel', 'matches.*.presentation_id' => 'presentación elegida',
        ])->validate();
        abort_unless(count(array_unique($data['types'])) === 4, 422, 'Asigna un tipo de cliente distinto a cada tarifa.');
        $source = $this->open($actor, 'source', $data['token']);
        abort_if(count($source['errors']) > 0, 422, 'Corrige las filas con errores en el archivo y vuelve a cargarlo.');
        $sourceRows = collect($source['rows'])->keyBy('row');
        $identities = $this->presentations()->whereIn('p.id', array_column($data['matches'], 'presentation_id'))->get($this->columns())->keyBy('id');
        $prices = DB::table('price_list_items')->whereIn('product_presentetion_id', $identities->keys())->whereIn('client_type_id', $data['types'])->get()->keyBy(fn ($row) => $row->product_presentetion_id.':'.$row->client_type_id);
        $entries = [];
        $seenStock = [];
        $existingNames = $this->existingNames();
        $newNames = [];
        foreach ($data['matches'] as $match) {
            $row = $sourceRows->get($match['row']);
            abort_unless($row, 422, 'Una fila no corresponde al archivo revisado.');
            if (! empty($match['create'])) {
                $new = [
                    'name' => $match['name'] ?? $row['name'], 'product_role_id' => $match['product_role_id'] ?? $data['new_product']['product_role_id'] ?? null,
                    'unit' => $match['unit'] ?? $data['new_product']['unit'] ?? 'pz', 'active' => (bool) ($data['new_product']['active'] ?? false),
                ];
                app(ProductAuthoringService::class)->validateSection($actor, 'general', $new);
                $key = $this->nameKey($new['name']);
                abort_if(isset($existingNames[$key]) || isset($newNames[$key]), 422, 'Ya existe un artículo llamado «'.$new['name'].'». Vincula su presentación o cambia explícitamente el nombre del artículo nuevo.');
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
            abort_unless($row && $p, 422, 'Una fila o presentación ya no está disponible. Revisa las coincidencias.');
            abort_if(isset($seenStock[$p->stock_product_id]), 422, 'Dos filas apuntan a la misma referencia de inventario. Revisa las presentaciones elegidas.');
            $seenStock[$p->stock_product_id] = true;
            $tariffs = [];
            foreach ($data['types'] as $key => $type) {
                if ($row['prices'][$key] === null) {
                    continue; // A blank never deletes an existing tariff.
                }
                $old = $prices->get($p->id.':'.$type);
                abort_if($old && $old->currency !== 'MXN', 422, 'La presentación '.$p->sku.' tiene una tarifa en otra moneda.');
                $tariffs[] = ['presentation_id' => $p->id, 'client_type_id' => $type, 'price' => $row['prices'][$key], 'expected_price' => $old ? Fixed::money((int) $old->price) : null];
            }
            $entries[] = ['row' => $row['row'], 'name' => $row['name'], 'presentation' => $p->product_name.' · '.$p->name.' · '.$p->sku, 'expected_identity' => $this->identity($p),
                'presentation_id' => $p->id, 'product_id' => $p->product_id, 'stock_product_id' => $p->stock_product_id,
                'cost' => $row['cost'], 'expected_cost' => $this->cost($p->purchase_cost), 'expected_presentation_cost' => $this->cost($p->cost), 'prices' => $tariffs];
        }
        $typeNames = DB::table('client_types')->whereIn('id', $data['types'])->pluck('name', 'id');

        return ['plan' => $this->seal($actor, 'plan', ['entries' => $entries, 'types' => $data['types'], 'type_names' => $typeNames->all()]),
            'entries' => $entries, 'types' => $typeNames, 'price_count' => collect($entries)->sum(fn ($entry) => count($entry['prices'])),
            'create_count' => collect($entries)->filter(fn ($entry) => isset($entry['new_product']))->count(), 'omitted_rows' => count($source['rows']) - count($entries)];
    }

    public function confirm(User $actor, array $input): array
    {
        $this->permit($actor);
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'plan' => ['required', 'string', 'max:2000000']])->validate();
        $plan = $this->open($actor, 'plan', $data['plan'], true);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'catalog:price-workbook', $data, function () use ($actor, $plan) {
            // An already committed UUID can still recover its result after expiration.
            abort_unless($plan['_expires'] >= now()->timestamp, 409, 'La revisión venció. Vuelve a cargar el archivo.');
            // All changes, including the matrix's batches, belong to this transaction.
            $types = DB::table('client_types')->orderBy('id')->lockForUpdate()->get(['id', 'name'])->keyBy('id');
            foreach ($plan['type_names'] as $id => $name) {
                abort_unless(isset($types[$id]) && $types[$id]->name === $name, 409, 'Los tipos de cliente cambiaron. Repite la revisión.');
            }
            $entries = collect($plan['entries'])->sortBy('stock_product_id');
            $rows = [];
            $created = 0;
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
                app(ProductCatalogService::class)->save(['purchase_cost' => $entry['cost']], $actor->id, $entry['stock_product_id']);
                array_push($rows, ...$entry['prices']);
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                app(PresentationPriceMatrix::class)->save($actor, ['request_id' => (string) Str::uuid(), 'rows' => $chunk]);
            }
            app(AuditService::class)->record($actor->id, 'price_workbook_imported', 'price_workbook', 0, ['products' => $entries->count(), 'created' => $created, 'prices' => count($rows)]);

            return ['products' => $entries->count(), 'created' => $created, 'prices' => count($rows), 'message' => 'Costos y tarifas importados.'];
        });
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
        abort_unless($data['actor'] === $actor->id && $data['purpose'] === $purpose && ($allowExpired || $data['expires'] >= now()->timestamp), 409, 'La revisión venció o pertenece a otra cuenta. Vuelve a cargar el archivo.');

        return $data['payload'] + ['_expires' => $data['expires']];
    }
}
