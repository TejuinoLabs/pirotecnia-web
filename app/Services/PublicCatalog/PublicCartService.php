<?php

namespace App\Services\PublicCatalog;

use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Private selection only: no POS drafts, requests, payments or inventory effects. */
class PublicCartService
{
    public function read(User $user): array
    {
        $this->available();
        $cart = DB::table('public_catalog_carts')->where('user_id', $user->id)->first();

        return $this->state($user, $cart);
    }

    public function update(User $user, array $input): array
    {
        $this->available();
        $data = Validator::make($input, [
            'operation_id' => ['required', 'uuid'],
            'action' => ['required', 'in:adjust,set,merge,consume'],
            'presentation_id' => ['required_if:action,adjust,set', 'integer', 'min:1'],
            'delta' => ['required_if:action,adjust', 'integer', 'between:-999999,999999', 'not_in:0'],
            'quantity' => ['required_if:action,set', 'integer', 'between:0,999999'],
            'expected_quantity' => ['required_if:action,set', 'integer', 'between:0,999999'],
            'items' => ['required_if:action,merge,consume', 'array', 'min:1', 'max:50'],
            'items.*.presentation_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'between:1,999999'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['operation_id' => 'referencia de guardado', 'action' => 'acción', 'quantity' => 'cantidad', 'expected_quantity' => 'cantidad anterior', 'delta' => 'cambio de cantidad', 'presentation_id' => 'presentación', 'items' => 'productos', 'items.*.quantity' => 'cantidad', 'items.*.presentation_id' => 'presentación'])->validate();
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $data, $hash) {
            // Serialize creation and updates for this account, including its first two devices.
            DB::table('users')->where('id', $user->id)->lockForUpdate()->firstOrFail();
            $cart = DB::table('public_catalog_carts')->where('user_id', $user->id)->first();
            if (! $cart) {
                $id = DB::table('public_catalog_carts')->insertGetId(['user_id' => $user->id, 'items' => '[]', 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
                $cart = DB::table('public_catalog_carts')->find($id);
            }
            $old = DB::table('public_catalog_cart_operations')->where('cart_id', $cart->id)->where('operation_id', $data['operation_id'])->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash), 409, 'Este guardado ya corresponde a otro cambio. Recarga el catálogo.');

                return $this->state($user, $cart);
            }
            $items = collect($this->state($user, $cart)['items'])->mapWithKeys(fn ($i) => [$i['presentation_id'] => (int) $i['quantity']])->all();
            if ($data['action'] === 'set') {
                $id = $data['presentation_id'];
                abort_unless(($items[$id] ?? 0) === $data['expected_quantity'], 409, 'Otro dispositivo cambió esta cantidad. Se recuperó el carrito actualizado; vuelve a indicar la cantidad.');
                $items[$id] = $data['quantity'];
            } elseif ($data['action'] === 'adjust') {
                $id = $data['presentation_id'];
                $items[$id] = max(0, ($items[$id] ?? 0) + $data['delta']);
            } else {
                foreach ($data['items'] as $line) {
                    $id = $line['presentation_id'];
                    $items[$id] = max(0, ($items[$id] ?? 0) + ($data['action'] === 'consume' ? -1 : 1) * $line['quantity']);
                }
            }
            $items = array_filter($items, fn ($q) => $q > 0);
            Data::assert(count($items) <= 50 && (! $items || max($items) <= 999999), 'El carrito admite hasta 50 presentaciones y 999999 unidades por presentación.');
            $lines = [];
            foreach ($items as $id => $quantity) {
                $lines[] = ['presentation_id' => (int) $id, 'quantity' => $quantity];
            }
            // Authoritative publication, presentation and public-price validation. No cached price is accepted.
            if ($lines) {
                app(PublicCatalogService::class)->quoteCollaborationItems($lines);
            }
            DB::table('public_catalog_carts')->where('id', $cart->id)->update(['items' => json_encode($lines, JSON_THROW_ON_ERROR), 'revision' => $cart->revision + 1, 'updated_at' => now()]);
            DB::table('public_catalog_cart_operations')->insert(['cart_id' => $cart->id, 'operation_id' => $data['operation_id'], 'payload_hash' => $hash, 'created_at' => now()]);

            return $this->state($user, DB::table('public_catalog_carts')->find($cart->id));
        });
    }

    private function available(): void
    {
        abort_unless(Schema::hasTable('public_catalog_carts'), 503, 'El guardado en tu cuenta no está disponible por el momento. Conserva el carrito en este navegador.');
        abort_unless(app(PublicCatalogService::class)->settings()['enabled'], 404);
    }

    private function state(User $user, ?object $cart): array
    {
        $lines = $cart ? json_decode($cart->items, true, flags: JSON_THROW_ON_ERROR) : [];

        return ['owner_id' => $user->id, 'revision' => (int) ($cart->revision ?? 0), ...$this->restore($lines)];
    }

    public function restore(array $lines): array
    {
        $ids = array_column($lines, 'presentation_id');
        $catalog = app(PublicCatalogService::class);
        $allowed = DB::table('product_presentations as p')->join('products as s', 's.id', '=', 'p.inventory_product_id')->whereIn('p.id', $ids)->where('p.is_active', true)->where('s.active', true)->where('s.is_sellable', true)->where('s.tracks_individual_assets', false)->whereIn('p.product_id', $catalog->publishedEntries()->where('non_regulated_offering', true)->select('product_id'))->pluck('p.id')->all();
        $valid = array_values(array_filter($lines, fn ($line) => in_array($line['presentation_id'], $allowed)));

        return ['items' => $valid ? $catalog->quoteCollaborationItems($valid) : [], 'removed' => array_values(array_diff($ids, $allowed))];
    }
}
