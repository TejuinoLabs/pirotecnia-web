<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Products\ProductCatalogGrouping;
use App\Services\Products\ProductPresentationCatalog;
use Illuminate\Support\Facades\DB;

/** One company-wide price per real customer type and physical presentation. */
class PosPriceService
{
    public function offer(Product $product, ?int $presentation, string $tier, ?int $type): array
    {
        $offer = app(ProductPresentationCatalog::class)->offer($product, $presentation, $tier);
        if ($type === null) {
            return $offer; // Existing API clients retain their legacy contract during rollout.
        }
        $row = $tier === 'unit' && isset($offer['presentation_id']) ? DB::table('price_list_items')->where('client_type_id', $type)->where('product_presentetion_id', $offer['presentation_id'])->first() : null;
        Data::assert(! $row || $row->currency === 'MXN', 'La moneda del precio no es compatible. Revisa la combinación.');
        $offer['unit_price'] = $row ? Fixed::money((int) $row->price) : '0.00';
        $offer['requires_price'] = $row === null;
        $offer['client_type_id'] = $type;

        return $offer;
    }

    /** Resolve the existing public type; never invent a type or assume its ID. */
    public function defaultClientTypeId(?\Illuminate\Support\Collection $types = null): ?int
    {
        $matches = ($types ?? DB::table('client_types')->get(['id', 'name']))->filter(fn ($type) => in_array(\Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii(\Illuminate\Support\Str::squish($type->name))), ['publico', 'publico general', 'publico en general'], true));

        return $matches->count() === 1 ? (int) $matches->first()->id : null;
    }

    public function context(array $context, ?int $type): array
    {
        $context['client_types'] = DB::table('client_types')->orderBy('name')->get(['id', 'name']);
        $context['default_client_type_id'] = $this->defaultClientTypeId($context['client_types']);
        $type ??= $context['default_client_type_id'];
        $context['selected_client_type_id'] = $type;
        if ($type === null) {
            return $context;
        }
        $rows = $context['products']->getCollection();
        $ids = $rows->flatMap(fn ($p) => array_column($p['price_options'], 'presentation_id'))->unique()->values();
        $prices = DB::table('price_list_items')->where('client_type_id', $type)->whereIn('product_presentetion_id', $ids)->get()->keyBy('product_presentetion_id');
        $context['products']->setCollection($rows->map(function ($p) use ($type, $prices) {
            $p['price_options'] = array_values(array_map(function ($o) use ($type, $prices) {
                $row = ($o['price_tier'] ?? $o['key']) === 'unit' ? ($prices[$o['presentation_id'] ?? 0] ?? null) : null;
                $o['unit_price'] = $row ? Fixed::money((int) $row->price) : '0.00';
                $o['requires_price'] = $row === null;
                $o['client_type_id'] = $type;

                return $o;
            }, $p['price_options']));
            $p['unit_price'] = $p['price_options'][0]['unit_price'] ?? '0.00';

            return $p;
        }));

        return $context;
    }

    /** Materialize only the presentation of this exact stock identity, never another product. */
    public function presentation(Product $product, ?int $presentation = null): int
    {
        $offer = app(ProductPresentationCatalog::class)->offer($product, $presentation, 'unit');
        if (! isset($offer['presentation_id'])) {
            Data::assert(! $product->catalog_parent_id, 'Revisa la presentación del producto principal.');
            $handle = $product->catalog_handle ?: 'pos-product-'.$product->id.'-'.\Illuminate\Support\Str::uuid();
            $ref = (string) $product->sku;
            if ($ref === '') {
                $ref = DB::table('product_csv_variants')->where('product_id', $product->id)->value('reference');
                if ($ref === null || $ref === '') {
                    $ref = app(\App\Services\Inventory\ProductCatalogService::class)->generateSku();
                }
            }
            DB::table('product_csv_variants')->updateOrInsert(['product_id' => $product->id], ['reference' => $ref, 'handle' => $handle, 'base_name' => $product->catalog_name ?: $product->name, 'sold_by_weight' => $product->unit === 'kg', 'options' => '[]', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $map = app(ProductCatalogGrouping::class)->attach([['handle' => $handle, 'base_name' => $product->catalog_name ?: $product->name, 'ref' => $ref, 'options' => [['name' => 'Presentación', 'value' => $product->unit]]]], [$ref => $product->id]);
            $offer['presentation_id'] = $map[$ref]['presentation_id'];
        }

        return (int) $offer['presentation_id'];
    }

    /** Caller holds the idempotent inventory transaction and catalog permissions. Only fills a missing combination. */
    public function saveMissing(Product $product, int $typeId, array $input, bool $catalogEditing = false): array
    {
        Data::assert($input['price_tier'] === 'unit', 'Selecciona la presentación física.');
        $type = DB::table('client_types')->where('id', $typeId)->lockForUpdate()->first();
        abort_unless($type, 404);
        if ($catalogEditing) {
            $presentation = (int) ($input['presentation_id'] ?? 0);
            Data::assert(DB::table('product_presentations')->where('id', $presentation)->where('inventory_product_id', $product->id)->exists(), 'Presentación ajena al artículo.');
        } else {
            $presentation = $this->presentation($product, $input['presentation_id'] ?? null);
        }
        Data::assert(! DB::table('price_list_items')->where('client_type_id', $typeId)->where('product_presentetion_id', $presentation)->exists(), 'Esta combinación ya tiene precio. El POS no modifica precios permanentes existentes.', 'PRICE_ALREADY_CONFIGURED');
        Data::assert(Fixed::parse($input['expected_price']) === 0, 'Actualiza el precio antes de guardar.', 'PRICE_CHANGED');
        $list = $type->price_list_id;
        if ($list === null) {
            $list = Data::insert('price_lists', ['name' => 'Precios de tipo #'.$typeId, 'description' => 'Precios generales de empresa por presentación.', 'default_markup_percent' => 0, 'currency' => 'MXN', 'is_active' => true]);
            DB::table('client_types')->where('id', $typeId)->update(['price_list_id' => $list, 'updated_at' => now()]);
        }
        $listRow = DB::table('price_lists')->where('id', $list)->first();
        Data::assert($listRow && $listRow->currency === 'MXN' && $listRow->is_active, 'La lista vinculada necesita revisión de moneda o estado.');
        Data::insert('price_list_items', ['price_list_id' => $list, 'product_presentetion_id' => $presentation, 'client_type_id' => $typeId, 'price' => Fixed::parse($input['unit_price']), 'currency' => 'MXN']);

        return ['product_id' => $product->id, 'presentation_id' => $presentation, 'price_tier' => 'unit', 'client_type_id' => $typeId, 'unit_price' => Fixed::money(Fixed::parse($input['unit_price']))];
    }
}
