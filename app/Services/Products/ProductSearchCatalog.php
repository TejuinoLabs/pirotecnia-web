<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ProductSearchCatalog
{
    private function authorize(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
    }

    public function root(int $id): int
    {
        $p = Product::findOrFail($id);

        return (int) ($p->catalog_parent_id ?: $p->id);
    }

    public function show(User $actor, int $id): array
    {
        $this->authorize($actor);
        $id = $this->root($id);
        $terms = DB::table('inventory_product_aliases')->whereIn('product_id', Product::where('id', $id)->orWhere('catalog_parent_id', $id)->pluck('id'))->where('active', true)->orderBy('id')->get();

        return ['product_id' => $id, 'aliases' => $terms->where('kind', 'alias')->pluck('alias')->unique()->values()->all(), 'keywords' => $terms->where('kind', 'keyword')->pluck('alias')->unique()->values()->all(), 'family_ids' => DB::table('product_family_product')->where('product_id', $id)->pluck('family_id')->all()];
    }

    public function save(User $actor, int $id, array $input, bool $merge = false): array
    {
        $this->authorize($actor);
        $data = Validator::make($input, [
            'aliases' => ['present', 'array', 'max:100'], 'aliases.*' => ['required', 'string', 'max:255'],
            'keywords' => ['present', 'array', 'max:100'], 'keywords.*' => ['required', 'string', 'max:255'],
            'family_ids' => ['present', 'array', 'max:100'], 'family_ids.*' => ['integer', 'distinct', 'exists:product_families,id'],
        ])->validate();

        return DB::transaction(function () use ($actor, $id, $data, $merge) {
            $id = $this->root($id);
            Product::whereKey($id)->lockForUpdate()->firstOrFail();
            $old = $this->show($actor, $id);
            // An explicit catalog save adopts legacy terms from already-consolidated presentations.
            // Retain the original rows and their authors instead of deleting historical aliases.
            $archived = DB::table('inventory_product_aliases')->whereIn('product_id', Product::where('catalog_parent_id', $id)->pluck('id'))->where('active', true)->update(['active' => false, 'updated_by' => $actor->id, 'updated_at' => now()]);
            foreach (['aliases' => 'alias', 'keywords' => 'keyword'] as $key => $kind) {
                $terms = $this->terms($merge ? array_merge($old[$key], $data[$key]) : $data[$key]);
                DB::table('inventory_product_aliases')->where('product_id', $id)->where('kind', $kind)->whereNotIn('normalized', array_keys($terms))->where('active', true)->update(['active' => false, 'updated_by' => $actor->id, 'updated_at' => now()]);
                foreach ($terms as $normalized => $term) {
                    $row = DB::table('inventory_product_aliases')->where(['product_id' => $id, 'kind' => $kind, 'normalized' => $normalized])->first();
                    if ($row && $row->alias === $term && $row->active) {
                        continue;
                    }
                    $values = ['alias' => $term, 'active' => true, 'updated_by' => $actor->id, 'updated_at' => now()];
                    if ($row) {
                        DB::table('inventory_product_aliases')->where('id', $row->id)->update($values);
                    } else {
                        DB::table('inventory_product_aliases')->insert($values + ['product_id' => $id, 'kind' => $kind, 'normalized' => $normalized, 'created_by' => $actor->id, 'created_at' => now()]);
                    }
                }
            }
            $families = array_unique(array_map('intval', $merge ? array_merge($old['family_ids'], $data['family_ids']) : $data['family_ids']));
            DB::table('product_family_product')->where('product_id', $id)->whereNotIn('family_id', $families)->delete();
            foreach ($families as $family) {
                DB::table('product_family_product')->insertOrIgnore(['product_id' => $id, 'family_id' => $family, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            $saved = $this->show($actor, $id);
            if ($saved !== $old || $archived) {
                app(AuditService::class)->record($actor->id, 'product_search_terms_saved', 'product', $id, $saved, $old + ['legacy_terms_archived' => $archived]);
            }

            return $saved;
        });
    }

    public function terms(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            $value = trim($value);
            $key = ProductSearch::normalize($value);
            Validator::make(['term' => $key], ['term' => ['required', 'string', 'max:255']])->validate();
            $result[$key] = $value;
        }

        return $result;
    }

    public function families(User $actor): array
    {
        $this->authorize($actor);

        return DB::table('product_families')->orderBy('name')->get()->map(function ($row) {
            $data = (array) $row;
            $data['aliases'] = json_decode($row->aliases, true);
            $data['active'] = (bool) $row->active;

            return $data;
        })->all();
    }

    public function familyTable(User $actor, array $input)
    {
        $this->authorize($actor);
        $f = Validator::make($input, ['q' => ['nullable', 'string', 'max:255'], 'active' => ['nullable', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1']])->validate();

        return DB::table('product_families as f')->select('f.*')
            ->selectSub(DB::table('product_family_product as fp')->join('products as p', 'p.id', '=', 'fp.product_id')->whereColumn('fp.family_id', 'f.id')->selectRaw('COUNT(DISTINCT COALESCE(p.catalog_parent_id,p.id))'), 'product_count')
            ->when(! empty($f['q']), fn ($q) => $q->where(fn ($b) => $b->where('f.name', 'like', '%'.$f['q'].'%')->orWhere('f.aliases', 'like', '%'.$f['q'].'%')))
            ->when(isset($f['active']), fn ($q) => $q->where('f.active', (bool) $f['active']))
            ->orderBy('f.name')->orderBy('f.id')->paginate(20)->withQueryString()
            ->through(fn ($row) => array_merge((array) $row, ['aliases' => json_decode($row->aliases, true), 'active' => (bool) $row->active]));
    }

    public function family(User $actor, array $input, ?int $id = null): array
    {
        $this->authorize($actor);
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:255'], 'aliases' => ['present', 'array', 'max:100'], 'aliases.*' => ['required', 'string', 'max:255'], 'active' => ['required', 'boolean']])->validate();
        $normalized = ProductSearch::normalize($data['name']);
        Validator::make(['normalized' => $normalized], ['normalized' => ['required', 'max:255', Rule::unique('product_families')->ignore($id)]])->validate();

        return DB::transaction(function () use ($actor, $id, $data, $normalized) {
            $old = $id ? DB::table('product_families')->where('id', $id)->lockForUpdate()->first() : null;
            if ($id) {
                abort_unless($old, 404);
            }
            $values = ['name' => trim($data['name']), 'normalized' => $normalized, 'aliases' => json_encode(array_values($this->terms($data['aliases'])), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'active' => $data['active'], 'updated_by' => $actor->id, 'updated_at' => now()];
            if ($id) {
                DB::table('product_families')->where('id', $id)->update($values);
            } else {
                $id = DB::table('product_families')->insertGetId($values + ['created_by' => $actor->id, 'created_at' => now()]);
            }
            app(AuditService::class)->record($actor->id, 'product_family_saved', 'product_family', $id, $values, $old ? (array) $old : []);

            return collect($this->families($actor))->firstWhere('id', $id);
        });
    }

    public function assign(User $actor, array $input): array
    {
        $this->authorize($actor);
        $data = Validator::make($input, ['product_ids' => ['required', 'array', 'min:1', 'max:500'], 'product_ids.*' => ['integer', 'distinct', 'exists:products,id'], 'family_id' => ['required', 'integer', 'exists:product_families,id'], 'remove' => ['sometimes', 'boolean']])->validate();

        return DB::transaction(function () use ($actor, $data) {
            $ids = Product::whereIn('id', $data['product_ids'])->get()->map(fn ($p) => $p->catalog_parent_id ?: $p->id)->unique()->sort()->values();
            Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            foreach ($ids as $id) {
                if ($data['remove'] ?? false) {
                    DB::table('product_family_product')->where('product_id', $id)->where('family_id', $data['family_id'])->delete();
                } else {
                    DB::table('product_family_product')->insertOrIgnore(['product_id' => $id, 'family_id' => $data['family_id'], 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            app(AuditService::class)->record($actor->id, 'product_family_bulk_assigned', 'product_family', $data['family_id'], ['product_ids' => $ids->all(), 'remove' => $data['remove'] ?? false]);

            return ['product_ids' => $ids->all(), 'family_id' => $data['family_id']];
        });
    }
}
