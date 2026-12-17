<?php

namespace App\Services\Products;

use App\Models\User;
use App\Services\Cashier\PosPriceService;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PresentationPriceMatrix
{
    private function permit(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
        app(InventoryAccess::class)->authorize($actor, 'prices.view');
    }

    public function index(User $actor, array $input): array
    {
        $this->permit($actor);
        $f = Validator::make($input, ['matrix' => ['sometimes', 'boolean'], 'product_id' => ['nullable', 'integer', 'exists:products,id'], 'include_inactive' => ['sometimes', 'boolean'], 'q' => ['nullable', 'string', 'max:100'], 'client_type_id' => ['nullable', 'integer', 'exists:client_types,id'], 'missing' => ['sometimes', 'boolean'], 'price_status' => ['sometimes', 'in:all,missing,zero,incomplete'], 'quick' => ['sometimes', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1']])->validate();
        $q = DB::table('product_presentations as p')->join('products as s', 's.id', '=', 'p.inventory_product_id')->join('products as r', 'r.id', '=', 'p.product_id')->crossJoin('client_types as t')->leftJoin('price_list_items as v', fn ($j) => $j->on('v.product_presentetion_id', '=', 'p.id')->on('v.client_type_id', '=', 't.id'));
        if (empty($f['include_inactive'])) {
            $q->where('p.is_active', true)->where('s.active', true)->where('r.active', true);
        }
        $eligible = clone $q;
        if (! empty($f['product_id'])) {
            $q->where('p.product_id', $f['product_id']);
        }
        if (! empty($f['q'])) {
            $q->where(fn ($b) => $b->where('p.sku', 'like', '%'.$f['q'].'%')->orWhere('p.name', 'like', '%'.$f['q'].'%')->orWhere('r.name', 'like', '%'.$f['q'].'%')->orWhere('r.catalog_name', 'like', '%'.$f['q'].'%'));
        }
        if (! empty($f['client_type_id'])) {
            $q->where('t.id', $f['client_type_id']);
        }
        if (! empty($f['missing'])) {
            $q->whereNull('v.price');
        }
        switch ($f['price_status'] ?? 'all') {
            case 'missing':
                $q->whereNull('v.price');
                break;
            case 'zero':
                $q->where('v.price', 0);
                break;
            case 'incomplete':
                $q->where(fn ($query) => $query->whereNull('v.price')->orWhere('v.price', 0));
                break;
        }
        if (! empty($f['quick'])) {
            $q->whereIn('s.id', DB::table('inventory_audits')->where('action', 'pos_catalog_captured')->where('entity_type', 'product')->select('entity_id'));
        }

        $columns = ['p.id as presentation_id', 'p.sku', 'p.name as presentation_name', 'p.product_id', 's.id as stock_product_id', DB::raw("COALESCE(NULLIF(r.catalog_name, ''), r.name) as product_name"), 't.id as client_type_id', 't.name as client_type_name', 'v.price', 'v.currency', 'p.multiplier_to_base', 'p.equivalence_verified', 'p.inventory_mode', 's.inventory_pack_size', 's.open_unit_name', 's.unit', 'r.unit as base_unit'];
        $present = fn ($r) => array_merge((array) $r, ['price' => $r->price === null ? null : Fixed::money((int) $r->price), 'expected_price' => $r->price === null ? null : Fixed::money((int) $r->price)]);
        $types = DB::table('client_types')->orderBy('name')->get(['id', 'name']);
        if (! empty($f['matrix'])) {
            // Page products, then load their entire eligible cross-product. A matrix
            // must never manufacture pending cells from a page cut in the middle.
            $products = (clone $q)->select('r.id')->groupBy('r.id')->orderBy('r.id')->paginate(5)->withQueryString();
            $rows = $eligible->whereIn('r.id', $products->pluck('id'))->when(! empty($f['client_type_id']), fn ($b) => $b->where('t.id', $f['client_type_id']))->select($columns)->orderBy('r.id')->orderBy('p.id')->orderBy('t.id')->get()->map($present);

            return ['types' => $types, 'products' => $products, 'rows' => ['data' => $rows]];
        }

        return ['types' => $types, 'rows' => $q->select($columns)->orderBy('r.id')->orderBy('p.id')->orderBy('t.id')->paginate(50)->through($present)];
    }

    /** Read-only review of legacy presentation prices, before an explicit copy to a real type. */
    public function legacyPreview(User $actor, array $input): array
    {
        $this->permit($actor);
        $data = Validator::make($input, ['client_type_id' => ['required', 'integer', 'exists:client_types,id'], 'q' => ['nullable', 'string', 'max:100']])->validate();
        $query = DB::table('product_presentations as p')->join('products as r', 'r.id', '=', 'p.product_id')->join('products as s', 's.id', '=', 'p.inventory_product_id')
            ->where('p.is_active', true)->where('r.active', true)->where('s.active', true)->where('p.price', '>', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('price_list_items as v')->whereColumn('v.product_presentetion_id', 'p.id')->where('v.client_type_id', $data['client_type_id']))
            ->when(! empty($data['q']), fn ($q) => $q->where(fn ($b) => $b->where('p.sku', 'like', '%'.$data['q'].'%')->orWhere('r.name', 'like', '%'.$data['q'].'%')->orWhere('r.catalog_name', 'like', '%'.$data['q'].'%')));
        $total = (clone $query)->count();
        $rows = $query->orderBy('p.id')->limit(200)->get(['p.id', 'p.name', 'p.sku', 'p.price', 'r.name as product_name'])->map(fn ($p) => [
            'presentation_id' => (int) $p->id, 'client_type_id' => (int) $data['client_type_id'], 'price' => Fixed::money(Fixed::parse((string) $p->price)), 'expected_price' => null,
            'legacy_price' => Fixed::money(Fixed::parse((string) $p->price)), 'product_name' => $p->product_name, 'presentation_name' => $p->name, 'sku' => $p->sku,
        ])->all();

        return ['rows' => $rows, 'total' => $total, 'can_confirm' => count($rows) > 0, 'source' => 'legacy', 'client_type_name' => DB::table('client_types')->where('id', $data['client_type_id'])->value('name')];
    }

    public function save(User $actor, array $input): array
    {
        $this->permit($actor);
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'rows' => ['required', 'array', 'min:1', 'max:200'], 'rows.*.presentation_id' => ['required', 'integer', 'exists:product_presentations,id'], 'rows.*.client_type_id' => ['required', 'integer', 'exists:client_types,id'], 'rows.*.price' => ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'rows.*.legacy_price' => ['sometimes', 'required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'rows.*.expected_price' => ['present', 'nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D']])->validate();

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'catalog:price-matrix', $data, function () use ($actor, $data) {
            $seen = [];
            foreach ($data['rows'] as $line) {
                $pair = $line['presentation_id'].':'.$line['client_type_id'];
                Data::assert(! isset($seen[$pair]), 'La combinación está repetida.');
                $seen[$pair] = true;
                Data::assert(Fixed::parse($line['price']) > 0, 'Un precio vacío o cero no se convierte en una venta gratuita. Captura un precio positivo.');
                $presentation = DB::table('product_presentations')->where('id', $line['presentation_id'])->lockForUpdate()->first();
                Data::assert($presentation !== null, 'Presentación inactiva.');
                $stock = \App\Models\Product::whereKey($presentation->inventory_product_id)->lockForUpdate()->firstOrFail();
                Data::assert(\App\Models\Product::whereKey($presentation->product_id)->exists(), 'Producto principal inactivo.');
                $old = DB::table('price_list_items')->where('product_presentetion_id', $presentation->id)->where('client_type_id', $line['client_type_id'])->lockForUpdate()->first();
                Data::assert(($old === null && $line['expected_price'] === null) || ($old !== null && $line['expected_price'] !== null && (int) $old->price === Fixed::parse($line['expected_price'])), 'El precio cambió desde la revisión. Recarga la matriz.', 'PRICE_CHANGED');
                if (isset($line['legacy_price'])) {
                    Data::assert($old === null && $line['expected_price'] === null, 'La vinculación no reemplaza precios configurados. Repite la revisión.', 'PRICE_CHANGED');
                    Data::assert($presentation->is_active && $stock->active && DB::table('products')->where('id', $presentation->product_id)->where('active', true)->exists(), 'La presentación dejó de estar activa. Repite la revisión.');
                    Data::assert($presentation->price !== null && Fixed::parse((string) $presentation->price) === Fixed::parse($line['legacy_price']) && Fixed::parse($line['price']) === Fixed::parse($line['legacy_price']), 'El precio original cambió desde la revisión. Repite la previsualización.', 'PRICE_CHANGED');
                }
                if ($old) {
                    Data::assert($old->currency === 'MXN', 'La moneda necesita revisión.');
                    Data::update('price_list_items', $old->id, ['price' => Fixed::parse($line['price'])]);
                } else {
                    app(PosPriceService::class)->saveMissing($stock, (int) $line['client_type_id'], ['presentation_id' => $presentation->id, 'price_tier' => 'unit', 'expected_price' => '0.00', 'unit_price' => $line['price']], true);
                }
                app(AuditService::class)->record($actor->id, 'presentation_type_price_updated', 'product_presentation', $presentation->id, ['client_type_id' => $line['client_type_id'], 'price' => $line['price'], 'previous_price' => $old ? Fixed::money((int) $old->price) : null, 'source' => isset($line['legacy_price']) ? 'legacy_presentation_price' : 'matrix']);
            }

            return ['updated' => count($seen)];
        });
    }

    public function preview(User $actor, array $input): array
    {
        $this->permit($actor);
        $data = Validator::make($input, ['csv' => ['required', 'string', 'max:200000']])->validate();
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $data['csv']);
        rewind($stream);
        try {
            $header = fgetcsv($stream, 0, ',', '"', '');
            Data::assert($header === ['presentation_sku', 'client_type_id', 'price'], 'Encabezado requerido: presentation_sku,client_type_id,price');
            $rows = [];
            $errors = [];
            $seen = [];
            $number = 1;
            while (($cells = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $number++;
                if ($cells === [null]) {
                    continue;
                }
                if ($number > 201) {
                    $errors[] = ['row' => $number, 'message' => 'Máximo 200 combinaciones por importación.'];
                    break;
                }
                if (count($cells) !== 3) {
                    $errors[] = ['row' => $number, 'message' => 'Se requieren tres columnas.'];

                    continue;
                }
                [$sku,$type,$price] = array_map('trim', $cells);
                $p = DB::table('product_presentations')->where('sku', $sku)->where('is_active', true)->first();
                $key = $sku.':'.$type;
                if (! $p || ! ctype_digit($type) || ! DB::table('client_types')->where('id', (int) $type)->exists() || ! preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $price) || Fixed::parse($price) <= 0 || isset($seen[$key])) {
                    $errors[] = ['row' => $number, 'message' => 'SKU/tipo/precio inválido o combinación repetida.'];

                    continue;
                }
                if (! \App\Models\Product::whereKey($p->inventory_product_id)->where('active', true)->exists() || ! \App\Models\Product::whereKey($p->product_id)->where('active', true)->exists()) {
                    $errors[] = ['row' => $number, 'message' => 'Producto o identidad de inventario inactiva.'];

                    continue;
                }
                $seen[$key] = true;
                $old = DB::table('price_list_items')->where('product_presentetion_id', $p->id)->where('client_type_id', (int) $type)->first();
                $rows[] = ['presentation_id' => $p->id, 'client_type_id' => (int) $type, 'price' => Fixed::money(Fixed::parse($price)), 'expected_price' => $old ? Fixed::money((int) $old->price) : null];
            }

            return ['rows' => $rows, 'errors' => $errors, 'can_confirm' => count($rows) > 0 && count($errors) === 0];
        } finally {
            fclose($stream);
        }
    }
}
