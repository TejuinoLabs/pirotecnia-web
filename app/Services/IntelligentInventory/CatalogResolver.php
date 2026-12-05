<?php

namespace App\Services\IntelligentInventory;

use App\Models\Product;
use App\Services\Products\ProductSearch;

class CatalogResolver
{
    public static function normalize(string $value): string
    {
        return ProductSearch::normalize($value);
    }

    public function candidates(string $name): array
    {
        if (ProductSearch::normalize($name) === '') return [];
        return app(ProductSearch::class)->apply(Product::where('active', true)->where('tracks_inventory', true), $name, recordMiss: false)
            ->orderBy('id')->get()->map(function ($p) {
                $rank = $p->search_match['rank'];
                // Families and approximate results always require explicit human selection.
                $score = $rank <= 200 ? 100 : ($rank < 600 ? 85 : 70);
                return ['id' => $p->id, 'name' => $p->name, 'unit' => $p->unit, 'score' => $score, 'tracks_individual_assets' => (bool) $p->tracks_individual_assets, 'requires_document_review' => (bool) $p->requires_document_review, 'is_returnable' => (bool) $p->is_returnable];
            })->take(5)->values()->all();
    }
}
