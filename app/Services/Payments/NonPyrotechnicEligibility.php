<?php

namespace App\Services\Payments;

use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;

/** A positive decoration classification never overrides regulatory/technical product data. */
final class NonPyrotechnicEligibility
{
    public function assertItems(array $items): void
    {
        Data::assert(count($items) > 0, 'Agrega artículos de decoración antes de cobrar.');
        foreach ($items as $item) {
            $ids = [(int) ($item['product_id'] ?? 0)];
            if (! empty($item['presentation_id'])) {
                $presentation = DB::table('product_presentations')->find($item['presentation_id']);
                Data::assert($presentation && in_array((int) $presentation->product_id, $ids, true), 'La presentación no pertenece al producto.');
                $ids[] = (int) $presentation->inventory_product_id;
            }
            foreach (DB::table('products')->whereIn('id', $ids)->get() as $p) {
                $root = $p->catalog_parent_id ? DB::table('products')->find($p->catalog_parent_id) : $p;
                Data::assert($root && $root->active && $root->is_sellable && $p->active && $p->is_sellable,
                    'Este medio de pago solo admite pirotécnica vendibles', 'PAYMENT_PRODUCT_NOT_ELIGIBLE');
                $ids = array_values(array_diff($ids, [(int) $p->id]));
            }
            Data::assert(! $ids, 'No se pudo verificar la referencia física del producto.', 'PAYMENT_PRODUCT_NOT_ELIGIBLE');
        }
    }
}
