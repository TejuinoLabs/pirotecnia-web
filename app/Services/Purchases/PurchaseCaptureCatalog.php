<?php

namespace App\Services\Purchases;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosPriceService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Products\ProductPresentationCatalog;
use App\Services\PublicCatalog\PublicCatalogService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** The quick-capture capability is limited to positively classified, non-regulated references. */
final class PurchaseCaptureCatalog
{
    public function canCreate(User $actor): bool
    {
        $access = app(InventoryAccess::class);

        return $access->allows($actor, 'products.manage') && $access->allows($actor, 'settings.manage') && $access->allows($actor, 'inventory.capture.regulated');
    }

    public function create(User $actor, array $input): array
    {
        abort_unless($this->canCreate($actor), 403, 'El alta no pirotécnica requiere permisos de productos y clasificación administrativa.');
        $data = Validator::make($input, [
            'request_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255', 'regex:/\S/u'],
            'product_role_id' => ['required', 'integer', 'exists:product_roles,id'],
            'unit' => ['required', 'string', 'max:100', 'regex:/\S/u'],
            'presentation' => ['required', 'string', 'max:255', 'regex:/\S/u'],
            'sku' => ['nullable', 'string', 'max:255'],
        ])->validate();

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'purchase-capture:product', $data, function () use ($actor, $data) {
            $catalog = app(ProductCatalogService::class);
            $sku = trim($data['sku'] ?? '') ?: $catalog->generateSku();
            Validator::make(['sku' => $sku], ['sku' => ['unique:products,sku', 'unique:product_presentations,sku']])->validate();
            $product = $catalog->save([
                'name' => trim($data['name']), 'sku' => $sku, 'unit' => trim($data['unit']),
                'product_role_id' => $data['product_role_id'], 'active' => true,
                'tracks_inventory' => true,
            ], $actor->id);
            $presentation = app(PosPriceService::class)->presentation(Product::findOrFail($product['id']));
            app(ProductPresentationCatalog::class)->save($actor, $product['id'], [
                'name' => trim($data['presentation']), 'sku' => $sku, 'unit' => trim($data['unit']), 'is_active' => true,
            ], $presentation);
            app(PublicCatalogService::class)->approveProduct($actor, $product['id'], [
                'active' => false, 'image_approved' => false, 'publication_state' => 'draft',
            ]);

            return $this->resolve($presentation);
        });
    }

    private function query(): Builder
    {
        return DB::table('product_presentations as v')->join('products as r', 'r.id', '=', 'v.product_id')->join('products as p', 'p.id', '=', 'v.inventory_product_id')
            ->where('v.is_active', true)
            ->where('r.active', true)->where('p.active', true)->whereNull('r.catalog_archived_at')

            ->select(['v.id', 'r.id as root_id', 'p.name as physical_name', 'v.inventory_product_id as product_id', 'r.name', 'r.catalog_name', 'v.name as presentation', 'v.sku', 'v.barcode', 'v.multiplier_to_base', 'v.equivalence_verified', 'p.unit']);
    }

    public function search(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $like = '%'.addcslashes($query, '%_\\').'%';

        return $this->query()->where(function ($q) use ($like) {
            foreach (['r.name', 'r.catalog_name', 'p.name', 'v.name', 'v.sku', 'v.barcode', 'p.sku'] as $field) {
                $q->orWhere($field, 'like', $like);
            }
            $q->orWhereExists(fn ($alias) => $alias->selectRaw('1')->from('inventory_product_aliases as a')->where('a.active', true)->where(fn ($ids) => $ids->whereColumn('a.product_id', 'r.id')->orWhereColumn('a.product_id', 'p.id'))->where('a.alias', 'like', $like));
        })->orderBy('r.name')->orderBy('v.id')->limit(20)->get()->map(fn ($row) => $this->present($row))->all();
    }

    public function matchMany(array $lines): array
    {
        $terms = array_values(array_unique(array_map(fn ($line) => trim($line['description']), $lines)));
        $rows = $this->query()->where(function ($query) use ($terms) {
            foreach (['r.name', 'r.catalog_name', 'p.name', 'v.sku', 'v.barcode'] as $field) {
                $query->orWhereIn($field, $terms);
            }
            $query->orWhereExists(fn ($alias) => $alias->selectRaw('1')->from('inventory_product_aliases as a')->where('a.active', true)->where(fn ($ids) => $ids->whereColumn('a.product_id', 'r.id')->orWhereColumn('a.product_id', 'p.id'))->whereIn('a.alias', $terms));
        })->orderBy('v.id')->limit(4000)->get();
        $aliases = DB::table('inventory_product_aliases')->where('active', true)->whereIn('product_id', $rows->pluck('product_id')->merge($rows->pluck('root_id'))->unique())->get()->groupBy('product_id');
        $normalize = fn ($value) => \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii(trim((string) $value)));

        return array_map(function ($line) use ($rows, $aliases, $normalize) {
            $matches = $rows->filter(function ($row) use ($line, $aliases, $normalize) {
                $names = [$row->name, $row->catalog_name, $row->physical_name, $row->sku, $row->barcode, ...($aliases[$row->product_id] ?? collect())->pluck('alias')->all(), ...($aliases[$row->root_id] ?? collect())->pluck('alias')->all()];

                return in_array($normalize($line['description']), array_map($normalize, $names), true) && (empty($line['presentation']) || $normalize($line['presentation']) === $normalize($row->presentation));
            })->take(20)->map(fn ($row) => $this->present($row))->values()->all();

            return ['candidates' => $matches, 'status' => count($matches) === 1 ? 'identified' : ($matches ? 'review' : 'unmatched')];
        }, $lines);
    }

    public function references(array $ids, bool $lock = false): array
    {
        $query = $this->query()->whereIn('v.id', array_unique($ids));
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->map(fn ($row) => $this->present($row))->keyBy('id')->all();
    }

    public function resolve(int $presentation): array
    {
        $row = $this->query()->where('v.id', $presentation)->first();
        Data::assert($row !== null, 'Selecciona una presentación activa, clasificada como decoración no pirotécnica y sin atributos regulados.', 'PURCHASE_NON_PYROTECHNIC_ONLY');

        return $this->present($row);
    }

    private function present(object $row): array
    {
        return ['id' => (int) $row->id, 'product_id' => (int) $row->product_id, 'name' => $row->catalog_name ?: $row->name, 'presentation' => $row->presentation, 'unit' => $row->unit, 'sku' => $row->sku, 'barcode' => $row->barcode, 'equivalence' => $row->equivalence_verified ? 'Equivalencia verificada: '.$row->multiplier_to_base.' unidades base' : 'Sin equivalencia verificada'];
    }

    public function suppliers(string $query): array
    {
        if (trim($query) === '') {
            return [];
        }

        return DB::table('purchases')->whereNotNull('supplier_name')->where('supplier_name', 'like', '%'.addcslashes(trim($query), '%_\\').'%')->distinct()->orderBy('supplier_name')->limit(15)->pluck('supplier_name')->all();
    }
}
