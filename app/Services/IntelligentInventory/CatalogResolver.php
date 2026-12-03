<?php

namespace App\Services\IntelligentInventory;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CatalogResolver
{
    public static function normalize(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::ascii(mb_strtolower($value))));
    }

    public function candidates(string $name): array
    {
        $needle = self::normalize($name);
        if ($needle === '') {
            return [];
        }
        $aliases = DB::table('inventory_product_aliases')->pluck('product_id', 'normalized');

        return Product::where('active', true)->where('tracks_inventory', true)->get(['id', 'name', 'sku', 'unit', 'tracks_individual_assets', 'requires_document_review', 'is_returnable'])->map(function ($p) use ($needle, $aliases) {
            $name = self::normalize($p->name);
            $exact = $name === $needle || self::normalize($p->sku ?? '') === $needle || ($aliases[$needle] ?? null) === $p->id;
            $singular = fn ($v) => preg_replace('/s\b/', '', $v);
            $distance = levenshtein($singular($needle), $singular($name));
            $score = $exact ? 100 : ($singular($needle) === $singular($name) ? 95 : max(0, 85 - $distance * 12));

            return ['id' => $p->id, 'name' => $p->name, 'unit' => $p->unit, 'score' => $score, 'tracks_individual_assets' => (bool) $p->tracks_individual_assets, 'requires_document_review' => (bool) $p->requires_document_review, 'is_returnable' => (bool) $p->is_returnable];
        })->filter(fn ($p) => $p['score'] >= 60)->sortByDesc('score')->take(5)->values()->all();
    }
}
