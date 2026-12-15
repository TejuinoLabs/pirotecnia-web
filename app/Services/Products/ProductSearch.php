<?php

namespace App\Services\Products;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** A scoped, batched catalog projection. No commercial state is changed by a match. */
class ProductSearch
{
    private array $normalizedTexts = [];

    public static function normalize(string $value): string
    {
        // Most catalog references/names are ASCII. Avoid Unicode transliteration for these values.
        if (preg_match('/^[\x00-\x7f]*$/D', $value)) {
            return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($value)));
        }
        if (class_exists(\Normalizer::class)) {
            $value = \Normalizer::normalize($value, \Normalizer::FORM_C);
        }

        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::ascii(mb_strtolower(preg_replace('/\p{M}+/u', '', $value)))));
    }

    public static function words(string $value): string
    {
        return implode(' ', array_map(function ($word) {
            if (strlen($word) < 5 || preg_match('/\d/', $word)) {
                return $word;
            }
            if (str_ends_with($word, 'ces')) {
                return substr($word, 0, -3).'z';
            }
            if (preg_match('/[lnr]es$/', $word)) {
                return substr($word, 0, -2);
            }
            if (preg_match('/[aeiou]s$/', $word)) {
                return substr($word, 0, -1);
            }

            return $word;
        }, explode(' ', self::normalize($value))));
    }

    public function apply(Builder $query, ?string $term, bool $grouped = false, bool $recordMiss = false): Builder
    {
        $this->normalizedTexts = [];
        $term = trim($term ?? '');
        if ($term === '') {
            return $query;
        }
        if (mb_strlen($term) > 255) {
            throw \Illuminate\Validation\ValidationException::withMessages(['q' => 'Máximo 255 caracteres de búsqueda.']);
        }
        $needle = self::words($term);
        // Apply the caller's active/location/category/role restrictions before loading search data.
        $columns = ['products.id', 'products.name', 'products.sku', 'products.unit', 'products.caliber', 'products.category_id'];
        $grouping = Schema::hasColumn('products', 'catalog_parent_id');
        if ($grouping) {
            $columns = array_merge($columns, ['products.catalog_parent_id', 'products.catalog_name']);
        }
        $scope = (clone $query)->reorder()->get($columns);
        $products = $scope->keyBy('id');
        if ($grouped && $grouping) {
            $products = $products->merge(\App\Models\Product::where('active', true)->whereIn('catalog_parent_id', $scope->pluck('id'))->get($columns))->keyBy('id');
        }
        $rootIds = $products->map(fn ($p) => $p->catalog_parent_id ?: $p->id)->unique();
        $ids = $products->keys()->merge($rootIds)->unique();
        $roots = $grouping ? \App\Models\Product::whereIn('id', $rootIds)->get($columns)->keyBy('id') : $products;
        $aliases = Schema::hasTable('inventory_product_aliases') ? DB::table('inventory_product_aliases')->whereIn('product_id', $ids)->get(['product_id', 'kind', 'alias', 'normalized', 'active'])->groupBy('product_id') : collect();
        $categories = DB::table('categories')->whereIn('id', $products->pluck('category_id')->merge($roots->pluck('category_id'))->filter())->pluck('name', 'id');
        $families = Schema::hasTable('product_families') ? DB::table('product_family_product as link')->join('product_families as family', 'family.id', '=', 'link.family_id')->where('family.active', true)->whereIn('link.product_id', $ids)->select('link.product_id', 'family.name', 'family.aliases')->get()->groupBy('product_id') : collect();
        $presentations = $grouping ? DB::table('product_presentations')->whereIn('inventory_product_id', $ids)->where('is_active', true)->get(['id', 'inventory_product_id', 'name', 'sku', 'barcode', 'qr_code'])->groupBy('inventory_product_id') : collect();
        $variants = Schema::hasTable('product_csv_variants') ? DB::table('product_csv_variants')->whereIn('product_id', $ids)->get(['product_id', 'presentation_id', 'reference', 'barcode'])->groupBy('product_id') : collect();
        $matches = [];
        $ranks = [];
        foreach ($products as $p) {
            $root = $roots[$p->catalog_parent_id ?: $p->id] ?? $p;
            $docs = [];
            $add = function ($kind, $value, $presentation = null) use (&$docs) {
                if (trim((string) $value) !== '') {
                    $docs[] = [$kind, (string) $value, $presentation];
                }
            };
            $add('code', $p->sku);
            $add('name', $root->catalog_name ?: $root->name);
            $add('name', $p->name);
            $add('presentation', $p->unit);
            $add('presentation', $p->caliber);
            foreach (array_unique([$p->id, $root->id]) as $owner) {
                foreach ($aliases[$owner] ?? [] as $a) {
                    if (($a->active ?? true)) {
                        $add($a->kind ?? 'alias', $a->alias ?? $a->normalized);
                    }
                }
                foreach ($families[$owner] ?? [] as $family) {
                    $add('family', $family->name);
                    foreach (json_decode($family->aliases, true) ?? [] as $alias) {
                        $add('family', $alias);
                    }
                }
            }
            $add('category', $categories[$p->category_id] ?? $categories[$root->category_id] ?? null);
            foreach ($presentations[$p->id] ?? [] as $v) {
                $add('presentation', $v->name, $v->id);
                $add('code', $v->sku, $v->id);
                $add('code', $v->barcode, $v->id);
                $add('code', $v->qr_code ?? null, $v->id);
            }
            foreach ($variants[$p->id] ?? [] as $v) {
                $add('code', $v->reference, $v->presentation_id ?? null);
                $add('code', $v->barcode, $v->presentation_id ?? null);
            }
            $best = null;
            foreach ($docs as [$kind, $value, $presentation]) {
                $key = $kind."\0".$value;
                if (! array_key_exists($key, $ranks)) {
                    $ranks[$key] = $this->rank($term, $needle, $kind, $value);
                }
                $rank = $ranks[$key];
                if ($rank === null || ($best && ($rank > $best['rank'] || ($rank === $best['rank'] && ($presentation === null || $best['presentation_id'] !== null))))) {
                    continue;
                }
                $best = ['rank' => $rank, 'kind' => $kind, 'term' => $value, 'presentation_id' => $presentation, 'product_id' => $p->id, 'exact_code' => $kind === 'code' && $value === $term];
            }
            if (! $best) {
                continue;
            }
            $id = $grouped ? ($p->catalog_parent_id ?: $p->id) : $p->id;
            if (! isset($matches[$id]) || $best['rank'] < $matches[$id]['rank']) {
                $matches[$id] = $best;
            }
        }
        if (! $matches && $recordMiss && Schema::hasTable('product_search_misses')) {
            $this->miss($term);
        }
        $column = $query->getModel()->qualifyColumn('id');
        $query->whereIn($column, array_keys($matches));
        if ($matches) {
            $case = 'CASE '.$column;
            foreach ($matches as $id => $match) {
                $case .= ' WHEN '.(int) $id.' THEN '.(int) $match['rank'];
            }
            $query->reorder()->orderByRaw($case.' ELSE 999 END');
            $query->afterQuery(function ($rows) use ($matches) {
                foreach ($rows as $row) {
                    if ($row instanceof \Illuminate\Database\Eloquent\Model) {
                        $row->setAttribute('search_match', $matches[$row->id] ?? null);
                    }
                }

                return $rows;
            });
        }

        return $query;
    }

    private function rank(string $raw, string $needle, string $kind, string $value): ?int
    {
        if ($kind === 'code') {
            return $raw === $value ? 0 : null;
        }
        if ($needle === '') {
            return null;
        }
        $text = $this->normalizedTexts[$value] ??= self::words($value);
        if ($text === $needle) {
            return match ($kind) {
                'name' => 100, 'alias' => 200, 'family' => 300, 'presentation' => 400, default => 500
            };
        }
        $words = explode(' ', $needle);
        $containsAll = true;
        foreach ($words as $word) {
            if (! str_contains($text, $word)) {
                $containsAll = false;
                break;
            }
        }
        if ($containsAll) {
            return in_array($kind, ['name', 'alias', 'presentation', 'family']) ? 450 : 550;
        }
        // Never fuzzy-match identifiers; one typo for short words, at most two for longer words.
        $tokens = explode(' ', $text);
        $distance = 0;
        foreach ($words as $word) {
            if (strlen($word) < 4 || preg_match('/\d/', $word)) {
                return null;
            }
            $best = min(array_map(fn ($token) => abs(strlen($token) - strlen($word)) > 2 ? 99 : levenshtein($word, $token), $tokens));
            if ($best > (strlen($word) >= 7 ? 2 : 1)) {
                return null;
            }
            $distance += $best;
        }

        return 600 + $distance;
    }

    public function miss(string $term): void
    {
        $normalized = self::words($term);
        if ($normalized === '' || mb_strlen($normalized) > 255) {
            return;
        }
        DB::table('product_search_misses')->insertOrIgnore(['term' => mb_substr($term, 0, 255), 'normalized' => $normalized, 'search_count' => 0, 'last_searched_at' => now()]);
        DB::table('product_search_misses')->where('normalized', $normalized)->update(['search_count' => DB::raw('search_count + 1'), 'last_searched_at' => now()]);
    }
}
