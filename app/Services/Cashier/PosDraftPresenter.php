<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\InventoryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Draft values are quotes, never authority to change catalog, stock or money. */
class PosDraftPresenter
{
    public function present(User $actor, object $draft): array
    {
        if (empty($draft->is_account)) {
            app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        }
        app(InventoryAccess::class)->authorize($actor, 'prices.view');
        if (! empty($draft->is_account)) {
            app(PosAccountAccess::class)->authorize($actor, $draft);
        } else {
            abort_unless((int) $draft->owner_id === $actor->id, 404);
        }
        $allowed = $draft->location_id && app(CashierService::class)->locations($actor)->where('id', $draft->location_id)->exists();
        abort_if($draft->location_id !== null && ! $allowed, 404, 'El punto de venta ya no está autorizado.');
        $lines = DB::table('pos_draft_items')->where('draft_id', $draft->id)->orderBy('position')->orderBy('id')->get();
        $products = Product::whereIn('id', $lines->pluck('product_id')->filter())->get()->keyBy('id');
        $catalogProducts = Product::whereIn('id', $products->map(fn ($p) => $p->catalog_parent_id ?: $p->id)->unique())->get()->keyBy('id');
        $availability = app(InventoryAvailabilityService::class);
        $context = $allowed ? $availability->context((int) $draft->location_id, null, null, $products->keys(), false) : null;
        $loose = $allowed ? DB::table('pos_open_stock')->where('location_id', $draft->location_id)->whereIn('product_id', $products->keys())->pluck('quantity', 'product_id') : collect();
        $blockers = $allowed ? [] : ['Selecciona un punto de venta autorizado.'];
        if (DB::table('public_catalog_requests')->where('draft_id', $draft->id)->whereIn('status', ['cancelled', 'rejected'])->exists()) {
            $blockers[] = 'El pedido del catálogo fue cancelado o rechazado. No se puede cobrar ni entregar desde este carrito.';
        }
        if ($draft->client_type_id === null && DB::table('client_types')->exists()) {
            $blockers[] = 'Selecciona explícitamente el tipo de cliente para esta venta.';
        }
        $commercial = $draft->sale_mode !== 'cash';
        if ($commercial) {
            if (! $draft->season_id) {
                $blockers[] = 'Selecciona al responsable de esta operación.';
            } else {
                $season = DB::table('commercial_seasons')->where('id', $draft->season_id)->first();
                if (! $season || $season->closed_at) {
                    $blockers[] = 'La temporada no está disponible o está cerrada.';
                } elseif ((int) $season->year !== (int) now(config('mobile.event_timezone'))->format('Y')) {
                    $blockers[] = 'La venta necesita la temporada actual. Guarda el borrador para actualizarla.';
                } else {
                    if ($draft->sale_date && ($draft->sale_date < $season->from_date || $draft->sale_date > $season->to_date)) {
                        $blockers[] = 'La fecha de la venta debe corresponder a la temporada actual.';
                    }
                    app(\App\Services\Commercial\CommercialAccess::class)->account($actor, $season->account_id);
                }
            }
        }
        if ($draft->customer_id) {
            $customer = DB::table('clients')->where('id', $draft->customer_id)->where('active', true)->first();
            if (! $customer || (int) $customer->client_type_id !== (int) $draft->client_type_id) {
                $blockers[] = 'El cliente o su tipo cambió. Revisa la selección.';
            }
        }
        $items = [];
        $total = 0;
        foreach ($lines as $line) {
            $product = $products[$line->product_id] ?? null;
            $offer = null;
            $issues = [];
            if (! $product || ! $product->active || ! $product->is_sellable || $product->tracks_individual_assets) {
                $issues[] = 'Resuelve la identidad o disponibilidad del artículo '.$line->captured_name.'.';
            } else {
                try {
                    $offer = app(PosPriceService::class)->offer($product, $line->presentation_id ? (int) $line->presentation_id : null, $line->price_tier, $draft->client_type_id ? (int) $draft->client_type_id : null);
                } catch (InventoryException $error) {
                    $issues[] = $error->getMessage();
                }
            }
            $identityIssues = $issues;
            if ($commercial && $product && ! $product->tracks_inventory) {
                $issues[] = 'El artículo «'.$product->display_name.'» no tiene control de inventario por cantidad, requerido para crédito y consignación. Revisa su configuración en Productos.';
            }
            $price = $line->unit_price === null ? null : Fixed::money(Fixed::parse((string) $line->unit_price));
            $catalog = $offer && ! ($offer['requires_price'] ?? false) ? Fixed::money(Fixed::parse($offer['unit_price'])) : null;
            $reference = $line->reference_price === null ? null : Fixed::money(Fixed::parse((string) $line->reference_price));
            if ($price === null || $line->price_state === 'pending') {
                if ($draft->sale_mode !== 'consignment') {
                    $issues[] = 'Los artículos sin precio solo admiten consignación.';
                }
            } elseif (! app(PosAccess::class)->scoped($actor) && Fixed::parse($price) === 0 && ! app(InventoryAccess::class)->allows($actor, 'sales.price.override') && ! app(InventoryAccess::class)->allows($actor, 'products.manage')) {
                $issues[] = 'El precio explícito en cero requiere autorización.';
            } elseif ($catalog !== null) {
                if ($line->price_state === 'registered' && $price !== $catalog) {
                    $issues[] = 'El precio de '.$line->captured_name.' cambió; revisa la partida.';
                } elseif ($line->price_state !== 'registered' && $reference !== $catalog) {
                    $issues[] = 'Cambió el precio de referencia de '.$line->captured_name.'; revisa la partida.';
                } elseif (! app(PosAccess::class)->scoped($actor) && $line->price_state !== 'registered' && Fixed::parse($catalog) > 0 && ! app(InventoryAccess::class)->allows($actor, 'products.manage') && ! app(InventoryAccess::class)->allows($actor, 'sales.price.override')) {
                    $issues[] = 'No tienes permiso para modificar este precio configurado.';
                }
            }
            $stock = $product && $allowed ? $availability->stock($product, (int) $draft->location_id, demandProjection: [], context: $context) : null;
            $units = $product && $product->tracks_inventory && $allowed ? round(max(0, (float) ($stock['available_stock'] ?? 0)) * max(1, (int) $product->inventory_pack_size) + (float) ($loose[$product->id] ?? 0), 3) : null;
            $option = $offer ? array_merge($offer, ['product_id' => (int) $product->id, 'price_tier' => $line->price_tier,
                'key' => $line->presentation_id ? 'presentation:'.$line->presentation_id.':'.$line->price_tier : $line->price_tier,
                'tracks_inventory' => (bool) $product->tracks_inventory, 'available_units' => $units,
                'physical_stock' => $stock['physical_stock'] ?? null, 'can_sell' => ! $identityIssues, 'sale_blockers' => $identityIssues]) : null;
            $item = (array) $line;
            $catalogProduct = $product ? ($catalogProducts[$product->catalog_parent_id ?: $product->id] ?? $product) : null;
            $item['display_name'] = in_array($draft->status, PosDraftService::EDITABLE, true) && $catalogProduct
                ? ($catalogProduct->catalog_name ?: $catalogProduct->display_name)
                : ($line->display_name ?: $line->captured_name);
            $item['quantity'] = Fixed::quantity(Fixed::parse((string) $line->quantity, 3));
            $item['unit_price'] = $price;
            $item['catalog_price'] = $catalog;
            $item['reference_price'] = $reference;
            $item['blockers'] = $issues;
            $item['product'] = ['id' => $line->product_id, 'product_id' => $line->product_id,
                'name' => $item['display_name'], 'unit' => $product?->unit,
                'price_options' => $option ? [$option] : [], 'can_sell' => ! $identityIssues, 'sale_blockers' => $identityIssues];
            if ($price !== null) {
                $total += Fixed::line(Fixed::parse($item['quantity'], 3), Fixed::parse($price));
            }
            $items[] = $item;
            array_push($blockers, ...$issues);
        }
        $pendingPrices = count(array_filter($items, fn ($item) => $item['unit_price'] === null));
        if ($pendingPrices && ! $draft->customer_id && ! trim($draft->client_name)) {
            $blockers[] = 'Identifica al cliente o responsable de la consignación.';
        }
        $discounts = \App\Services\Inventory\InventoryData::json($draft->discounts);
        $discountSummary = app(PosDiscountService::class)->calculate($actor, $items, $discounts);
        if ($pendingPrices && $discounts) {
            $blockers[] = 'Asigna los precios pendientes antes de autorizar descuentos generales.';
        }
        $manualDiscountSummary = $discountSummary;
        $requiredAuthorizations = app(PosAuthorizationService::class)->requirements($actor, $draft, $items, $discountSummary);
        foreach ($requiredAuthorizations as $requirement) {
            $blockers[] = $requirement['label'].'. El carrito se conserva.';
        }

        $engine = app(\App\Services\Promotions\PromotionEligibilityService::class);
        [$channel, $identity] = $engine->channel($draft->uuid);
        $identity ??= app(\App\Services\Promotions\CustomerIdentityResolver::class)->forClient($draft->customer_id);
        $promoItems = array_map(fn ($line) => $line + ['manual_discount_cents' => $discountSummary['lines'][$line['line_uuid']] ?? 0], $items);
        $promotionResult = $draft->sale_mode === 'cash' ? $engine->evaluate($engine->lines($promoItems), $identity, $channel, $draft->promotion_code ?? $engine->requestCode($draft->uuid), manualDiscount: $manualDiscountSummary['discount_cents'] > 0) : ['discount_cents' => 0, 'lines' => [], 'promotions' => []];
        $promotionNamesById = collect($promotionResult['explanations'] ?? [])->pluck('name', 'id');
        $promotionSummary = $engine->publicResult($promotionResult);
        foreach ($promotionResult['promotions'] as $index => $appliedPromotion) {
            $configuration = $appliedPromotion['configuration'];
            $promotionSummary['benefits'][$index]['name'] = $promotionNamesById[$appliedPromotion['id']] ?? $appliedPromotion['title'];
            $promotionSummary['benefits'][$index]['discount_type'] = $configuration['discount_type'];
            $promotionSummary['benefits'][$index]['percentage'] = $configuration['discount_type'] === 'percent'
                ? $configuration['discount_value'] / 100
                : null;
        }
        $promotionCodeResult = $draft->sale_mode === 'cash' ? $engine->codeFeedback($promotionResult, $draft->promotion_code ?? $engine->requestCode($draft->uuid)) : null;
        foreach ($items as $index => $line) {
            $amount = $promotionResult['lines'][$index] ?? 0;
            $discountSummary['lines'][$line['line_uuid']] += $amount;
            $discountSummary['net_lines'][$line['line_uuid']] -= $amount;
        }
        $discountSummary['discount_cents'] += $promotionResult['discount_cents'];
        $discountSummary['total_cents'] -= $promotionResult['discount_cents'];
        $shipping = (int) ($draft->shipping_cents ?? 0);
        $grandTotal = $discountSummary['total_cents'] + $shipping;
        $amounts = \App\Services\Inventory\InventoryData::json($draft->mode_amounts);
        $allocations = ['cash' => 0, 'credit' => 0, 'consignment' => 0];
        if ($draft->sale_mode === 'mixed') {
            foreach ($allocations as $mode => $_) {
                $allocations[$mode] = Fixed::parse($amounts[$mode] ?? '0.00');
            }
            if (array_sum($allocations) !== $grandTotal) {
                $blockers[] = 'La distribución por importes debe sumar el total neto de la venta.';
            }
        } else {
            $allocations[$draft->sale_mode] = $discountSummary['total_cents'];
            $allocations['cash'] += $shipping;
        }
        if ($draft->sale_mode === 'mixed' && $allocations['cash'] < $shipping) {
            $blockers[] = 'El importe de contado debe cubrir el costo de envío.';
        }
        $online = app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->forDraft($draft->id);
        if (($online->reconciliation_reason ?? null) && in_array($online->reconciliation_reason, ['late_payment_after_closed_intent', 'MP_IDENTITY_MISMATCH', 'MP_AMOUNT_MISMATCH', 'QR_SNAPSHOT_CHANGED'], true)) {
            $blockers[] = 'El pago requiere conciliación antes de finalizar.';
        }
        if ($online && ! in_array($online->status, ['cancelled', 'refunded'], true)) {
            if ($online->status !== 'approved' || ! $online->verified_at) {
                $blockers[] = 'Confirma el pago pendiente antes de finalizar el pedido.';
            } elseif ((int) ($online->total_cents ?? $online->amount_cents) !== $grandTotal || $draft->sale_mode !== 'cash') {
                $blockers[] = 'El pedido pagado cambió de importe o modalidad. Concilia el pago antes de continuar.';
            }
        }
        if (! $items) {
            $blockers[] = 'Agrega al menos un artículo.';
        }

        return ['consignment_season_id' => $draft->consignment_season_id ?? null, 'required_authorizations' => $requiredAuthorizations, 'device_id' => $draft->device_id, 'created_at' => $draft->created_at, 'last_activity_at' => $draft->last_activity_at, 'uuid' => $draft->uuid, 'revision' => (int) $draft->revision, 'status' => $draft->status,
            'commercial_account_id' => $draft->season_id ? DB::table('commercial_seasons')->where('id', $draft->season_id)->value('account_id') : null,
            'total_weight_kg' => ($draft->total_weight_kg ?? null) === null ? null : Fixed::quantity(Fixed::parse((string) $draft->total_weight_kg, 3)),
            'preserve_cart' => (bool) $draft->preserve_cart,
            'client_type_id' => $draft->client_type_id, 'customer_id' => $draft->customer_id, 'season_id' => $draft->season_id, 'checkout_uuid' => $draft->status === 'confirmed' && DB::table('pos_checkouts')->where('draft_id', $draft->id)->exists() ? $draft->uuid : null, 'location_id' => $allowed ? (int) $draft->location_id : null, 'sale_date' => $draft->sale_date,
            'client_name' => $draft->client_name, 'client_address' => $draft->client_address,
            'client_phone' => $draft->client_phone, 'client_email' => $draft->client_email, 'client_permit' => $draft->client_permit,
            'pricing_status' => $pendingPrices === 0 ? 'valued' : ($pendingPrices === count($items) ? 'pending' : 'partial'), 'pending_prices' => $pendingPrices, 'sale_mode' => $draft->sale_mode, 'mode_amounts' => $amounts ?: (object) [], 'allocations' => $allocations, 'discounts' => $discounts ?: (object) [], 'discount_summary' => $discountSummary, 'manual_discount_summary' => $manualDiscountSummary, 'promotion_summary' => $promotionSummary, 'promotion_code_result' => $promotionCodeResult, 'promotion_code' => $draft->promotion_code ?? null, 'items' => $items, 'online_payment' => $online ? ['status' => $online->status, 'provider' => $online->provider ?? 'mercadopago', 'source_type' => $online->source_type ?? null, 'cash_due_cents' => $online->cash_due_cents ?? 0, 'transfer_due_cents' => $online->transfer_due_cents ?? 0, 'total_cents' => $online->total_cents ?? $online->amount_cents, 'amount_cents' => (int) $online->amount_cents] : null, 'shipping_cost' => Fixed::money($shipping), 'totals' => ['known_total_cents' => $grandTotal], 'blockers' => array_values(array_unique($blockers)),
            'can_confirm' => ! $blockers && in_array($draft->status, PosDraftService::EDITABLE, true),
            ...(! empty($draft->is_account) ? ['account' => ['uuid' => $draft->uuid, 'number' => $draft->account_number, 'alias' => $draft->label, 'color' => $draft->account_color, 'state' => PosAccountState::of($draft)->value, 'owner_id' => $draft->owner_id, 'opened_at' => $draft->created_at, 'ready_at' => $draft->ready_at, 'token' => DB::table('pos_account_tokens')->where('current_draft_id', $draft->id)->first(['id', 'number']), 'permissions' => collect(['edit', 'checkout', 'cancel', 'move', 'merge', 'split', 'transfer', 'tokens', 'audit'])->mapWithKeys(fn ($action) => [$action => app(PosAccountAccess::class)->allows($actor, $draft, $action)])->all()], 'last_save_id' => $draft->last_save_id] : []),
            'sale_id' => $draft->sale_id, 'confirmation' => $draft->payment_request ? json_decode(Crypt::decryptString($draft->payment_request), true, flags: JSON_THROW_ON_ERROR) : null];
    }
}
