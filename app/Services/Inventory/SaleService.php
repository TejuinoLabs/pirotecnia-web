<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Services\Commercial\Fixed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SaleService
{
    public function validate(array $payload, bool $cashier = false): array
    {
        return Validator::make($payload, [
            'date' => ['required', 'date'], 'client_id' => ['nullable', 'integer', 'exists:users,id'],
            'customer_id' => ['nullable', 'integer', 'exists:clients,id'],
            'client_type_id' => ['nullable', 'integer', 'exists:client_types,id'],
            'client_name' => ['required', 'string', 'max:255'], 'client_phone' => ['nullable', 'string', 'max:255'],
            'client_permit' => ['sometimes', 'nullable', 'string', 'max:100'],
            'client_email' => ['nullable', 'email', 'max:255'], 'client_address' => ['nullable', 'string', 'max:255'],
            'warehouse_location_id' => ['required_if:status,completed', 'nullable', 'integer', 'exists:inventory_locations,id'],
            'status' => ['required', 'in:draft,completed'], 'notes' => ['nullable', 'string', 'max:2000'],
            'shipping_cost' => ['sometimes', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'discount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'tax' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'items' => ['required', 'array', 'min:1'], 'items.*' => ['array:product_id,quantity,unit_price,price_tier,presentation_id'],
            'items.*.product_id' => $cashier ? ['required', 'integer', 'exists:products,id'] : ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.presentation_id' => ['sometimes', 'integer', 'exists:product_presentations,id'], 'items.*.price_tier' => ['sometimes', 'in:unit,package,wholesale_package,distributor'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ])->validate();
    }

    public function save(array $payload, int $actor, ?int $id = null, bool $allowUnrecordedStock = false, bool $administrativeCorrection = false): array
    {
        $data = $this->validate($payload, $allowUnrecordedStock);
        if ($administrativeCorrection) {
            app(\App\Services\Cashier\SaleCorrectionService::class)->authorize(\App\Models\User::findOrFail($actor));
        }

        return app(InventoryTransaction::class)->run(function () use ($data, $actor, $id, $allowUnrecordedStock, $administrativeCorrection) {
            $old = $id ? InventoryData::get('sales', $id, true) : null;
            if ($old) {
                if ($administrativeCorrection && app(\App\Services\Cashier\PosSaleReceivableService::class)->available()) {
                    InventoryData::assert(! DB::table('pos_sale_receivables')->where('sale_id', $id)->exists(), 'Una venta con deuda de envío conserva sus importes originales. Usa la cancelación autorizada para sustituirla; los datos de contacto se pueden actualizar desde su ficha.');
                }
                if (! $administrativeCorrection && DB::table('cashier_receipts')->where('sale_id', $id)->exists()) {
                    return app(\App\Services\Cashier\CashierCustomerService::class)->update(\App\Models\User::findOrFail($actor), $id, $data);
                }
                app(\App\Services\PublicCatalog\PublicRequestShipments::class)->assertSaleMutable($id);
                InventoryData::assert($old->uses_operational_inventory && in_array($old->status, ['draft', 'completed'], true), 'Esta venta no admite edición.');
                InventoryData::assert($old->status !== 'completed' || $data['status'] === 'completed', 'Una venta finalizada se cancela; no vuelve a borrador.');
            }
            if (! empty($data['customer_id'])) {
                $customer = DB::table('clients')->where('id', $data['customer_id'])->where('active', true)->lockForUpdate()->first();
                InventoryData::assert($customer && (int) $customer->client_type_id === (int) ($data['client_type_id'] ?? 0), 'El cliente registrado o su tipo cambió. Revisa la selección.');
            }
            $data['warehouse_location_id'] = $data['warehouse_location_id'] ?? null;
            $location = $data['warehouse_location_id'] ? InventoryData::get('inventory_locations', $data['warehouse_location_id']) : null;
            if ($location) {
                app(InventoryLocationService::class)->assertStorage($location);
            }
            if ($allowUnrecordedStock) {
                InventoryData::assert(($id === null || $administrativeCorrection) && $location && app(\App\Services\AuthorizationScopes\WarehouseScope::class)->saleLocation(\App\Models\User::findOrFail($actor), $location->id), 'La venta sin saldo registrado requiere un punto de venta autorizado.');
            }
            $ids = collect($data['items'])->pluck('product_id');
            if ($id) {
                $ids = $ids->merge(DB::table('operational_sale_items')->where('sale_id', $id)->pluck('product_id'));
            }
            $products = Product::whereIn('id', $ids->unique())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($old?->status === 'completed') {
                $this->restore($id, $actor, 'Corrección de venta #'.$id);
            }
            $subtotal = (int) collect($data['items'])->sum(fn ($item) => $this->lineCents($item));
            $discount = Fixed::parse($this->decimal($data['discount'] ?? 0));
            if ($discount > 0) {
                app(\App\Services\Cashier\PosDiscountService::class)->authorize(\App\Models\User::findOrFail($actor));
            }
            InventoryData::assert($discount <= $subtotal, 'El descuento no puede superar el subtotal.');
            $values = collect($data)->except(['items'])->all();
            $values['client_email'] = $values['client_email'] ?? '';
            $values['client_phone'] = $values['client_phone'] ?? '';
            $tax = Fixed::parse($this->decimal($data['tax'] ?? 0));
            $values['discount'] = Fixed::money($discount);
            $values['tax'] = Fixed::money($tax);
            $values['subtotal'] = Fixed::money($subtotal);
            $shipping = Fixed::parse((string) ($data['shipping_cost'] ?? $old?->shipping_cost ?? '0.00'));
            $values['shipping_cost'] = Fixed::money($shipping);
            $values['total'] = Fixed::money($subtotal - $discount + $tax + $shipping);
            $values['uses_operational_inventory'] = true;
            if ($id) {
                InventoryData::update('sales', $id, $values);
                InventoryData::update('sales', $id, ['edit_revision' => (int) $old->edit_revision + 1]);
            } else {
                $id = InventoryData::insert('sales', $values + ['created_by' => $actor]);
            }
            $presentationsReady = \Illuminate\Support\Facades\Schema::hasTable('pos_open_stock');
            foreach (collect($data['items'])->sortBy('product_id') as $item) {
                if (! $presentationsReady) {
                    unset($item['price_tier']);
                }
                $product = $products[$item['product_id']];
                InventoryData::assert((bool) $product->active && (bool) $product->is_sellable, 'El artículo '.$product->display_name.' no está disponible para venta.');
                $offer = $allowUnrecordedStock && $presentationsReady ? app(\App\Services\Products\ProductPresentationCatalog::class)->offer($product, isset($item['presentation_id']) ? (int) $item['presentation_id'] : null, $item['price_tier'] ?? 'unit') : null;
                $snapshot = $offer ? ['price_tier' => $offer['key'], 'presentation_label' => $offer['presentation'], 'presentation_units' => $offer['units'], 'inventory_pack_size' => max(1, (int) $product->inventory_pack_size), 'opens_package' => (bool) $product->tracks_inventory && (int) $product->inventory_pack_size > 1 && $offer['units'] % $product->inventory_pack_size !== 0] : [];
                $saleItemId = InventoryData::insert('operational_sale_items', ['sale_id' => $id, 'sale_revision' => $old ? (int) $old->edit_revision + 1 : 0, 'product_name' => $product->display_name, 'unit' => $offer ? $offer['label'] : $product->unit, 'subtotal' => Fixed::money($this->lineCents($item)), ...$item, ...$snapshot]);
                if ($data['status'] === 'completed' && $product->tracks_inventory) {
                    $cashier = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->saleLocation(\App\Models\User::findOrFail($actor), $location->id);
                    $stock = app(InventoryAvailabilityService::class)->stock($product, $location->id, context: app(InventoryAvailabilityService::class)->context($location->id, null, null, [$product->id], ! $cashier));
                    if ($offer) {
                        app(\App\Services\Cashier\ProductPresentationService::class)->fulfill($product, $location->id, $id, $saleItemId, (float) $item['quantity'], $offer, (float) $stock['available_stock'], $actor);

                        continue;
                    }
                    if (! $allowUnrecordedStock) {
                        InventoryData::assert($item['quantity'] <= $stock['available_stock'], 'Existencias disponibles insuficientes para '.$product->display_name.'.', 'INVENTORY_STOCK_INSUFFICIENT');
                    }
                    $deduct = round(min((float) $item['quantity'], (float) $stock['available_stock']), 3);
                    if ($deduct > 0) {
                        app(InventoryMovementService::class)->record($product->id, $deduct, $location->id, null, 'sale', $actor, 'Venta #'.$id, 'sale', $id, 'Venta #'.$id);
                    }
                    $pending = round((float) $item['quantity'] - $deduct, 3);
                    if ($pending > 0) {
                        $pendingId = InventoryData::insert('sale_stock_reconciliations', ['sale_item_id' => $saleItemId, 'product_id' => $product->id, 'location_id' => $location->id, 'quantity' => $pending, 'status' => 'pending']);
                        app(InventoryAlertService::class)->stock($product->id, $location->id, $actor);
                        app(AuditService::class)->record($actor, 'sale_stock_pending', 'sale_stock_reconciliation', $pendingId, ['sale_id' => $id, 'product_id' => $product->id, 'location_id' => $location->id, 'quantity' => $pending]);
                    }
                }
            }
            app(AuditService::class)->record($actor, $old ? 'sale_updated' : 'sale_created', 'sale', $id, $values, $old ? (array) $old : []);

            app(\App\Services\Promotions\PromotionRedemptionService::class)->purchase($id);

            return $this->show($id);
        });
    }

    // Existing legacy endpoints accept numeric JSON; all calculations use scaled integers.
    private function decimal(mixed $value, int $scale = 2): string
    {
        return is_float($value) ? number_format($value, $scale, '.', '') : (string) $value;
    }

    private function lineCents(array $item): int
    {
        return Fixed::line(Fixed::parse($this->decimal($item['quantity'], 3), 3), Fixed::parse($this->decimal($item['unit_price'])));
    }

    private function restore(int $id, int $actor, string $reason): void
    {
        $movements = DB::table('inventory_movements')->where('source_type', 'sale')->where('source_id', $id)->where('movement_type', 'sale')->orderBy('product_id')->get();
        foreach ($movements as $movement) {
            if (! DB::table('inventory_movements')->where('source_type', 'movement_correction')->where('source_id', $movement->id)->exists()) {
                app(InventoryMovementService::class)->reverse($movement->id, $actor, $reason, true);
            }
        }
        $sale = InventoryData::get('sales', $id);
        $presentationsReady = \Illuminate\Support\Facades\Schema::hasTable('pos_open_stock');
        foreach (($presentationsReady ? $this->items($id)->where('opens_package', true)->get() : []) as $looseItem) {
            app(\App\Services\Cashier\ProductPresentationService::class)->returnLoose($looseItem, $sale->warehouse_location_id, $actor);
        }
        foreach (DB::table('sale_stock_reconciliations')->whereIn('sale_item_id', DB::table('operational_sale_items')->where('sale_id', $id)->select('id'))->where('status', '!=', 'cancelled')->orderBy('product_id')->lockForUpdate()->get() as $pending) {
            $opened = $presentationsReady && DB::table('operational_sale_items')->where('id', $pending->sale_item_id)->value('opens_package');
            if ($opened) {
                continue;
            } // Opening remains consumed; cancellation returns loose units, never sealed packs.
            if ($pending->status === 'reconciled') {
                app(InventoryMovementService::class)->record($pending->product_id, (float) $pending->quantity, null, $pending->location_id, 'correction', $actor, $reason.' · devolución posterior al conteo físico', 'sale_pending_return', $pending->id);
            }
            InventoryData::update('sale_stock_reconciliations', $pending->id, ['status' => 'cancelled']);
            app(InventoryAlertService::class)->stock($pending->product_id, $pending->location_id, $actor);
        }

    }

    public function cancel(int $id, int $actor, ?int $cancellationRequest = null): array
    {
        return app(InventoryTransaction::class)->run(function () use ($id, $actor, $cancellationRequest) {
            $sale = InventoryData::get('sales', $id, true);
            app(\App\Services\PublicCatalog\PublicRequestShipments::class)->assertSaleMutable($id);
            if (DB::table('cashier_receipts')->where('sale_id', $id)->exists()) {
                $approval = $cancellationRequest ? DB::table('sale_cancellation_requests')->where('id', $cancellationRequest)->where('sale_id', $id)->lockForUpdate()->first() : null;
                InventoryData::assert($approval && $approval->status === 'approved' && $approval->reviewed_by === $actor && $approval->requested_by !== $actor && $sale->created_by !== $actor, 'La venta de caja requiere una solicitud y autorización independiente.');
            }
            InventoryData::assert((bool) $sale->uses_operational_inventory, 'La venta anterior requiere conciliación manual.');
            if ($sale->status === 'cancelled') {
                app(\App\Services\Promotions\PromotionRedemptionService::class)->purchase($id);

                return $this->show($id);
            }
            InventoryData::assert(in_array($sale->status, ['draft', 'completed'], true), 'La venta no admite cancelación.');
            DB::table('products')->whereIn('id', DB::table('operational_sale_items')->where('sale_id', $id)->select('product_id'))->orderBy('id')->lockForUpdate()->get();
            if ($sale->status === 'completed') {
                $this->restore($id, $actor, 'Cancelación de venta #'.$id);
            }
            InventoryData::update('sales', $id, ['status' => 'cancelled']);
            app(AuditService::class)->record($actor, 'sale_cancelled', 'sale', $id, [], (array) $sale);

            app(\App\Services\Promotions\PromotionRedemptionService::class)->purchase($id);

            return $this->show($id);
        });
    }

    public function items(int $id): \Illuminate\Database\Query\Builder
    {
        return DB::table('operational_sale_items')->where('sale_id', $id)->where('sale_revision', DB::table('sales')->where('id', $id)->value('edit_revision'));
    }

    public function show(int $id): array
    {
        $receipt = DB::table('cashier_receipts')->where('sale_id', $id)->first();
        $customer = $receipt ? InventoryData::json($receipt->receipt) : [];

        return ['is_cashier' => $receipt !== null, 'receipt_customer_revision' => $customer['customer_revision'] ?? 0, 'registered_payment_cents' => $receipt ? (int) (($customer['method'] ?? '') === 'pending' ? app(\App\Services\Cashier\PosSaleReceivableService::class)->receipt($id, $customer)['amount_cents'] : $receipt->amount_cents) : null, 'sale' => array_merge((array) InventoryData::get('sales', $id), ['client_permit' => $customer['customer']['permit'] ?? InventoryData::get('sales', $id)->client_permit ?? '']), 'stock_reconciliation' => DB::table('sale_stock_reconciliations')->whereIn('sale_item_id', DB::table('operational_sale_items')->where('sale_id', $id)->select('id'))->get()->toArray(), 'items' => $this->items($id)->orderBy('id')->get()->toArray()];
    }
}
