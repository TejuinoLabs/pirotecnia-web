<?php

namespace App\Services\Inventory;

use App\Models\Inventory;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class InventoryMovementService
{
    public const TYPES = ['purchase_receipt', 'event_dispatch', 'event_return', 'sale', 'transfer', 'adjustment_in', 'adjustment_out', 'damage', 'loss', 'correction', 'stand_transfer', 'stand_return', 'consumption'];

    public function record(int $productId, float $quantity, ?int $from, ?int $to, string $type, int $actor, string $notes, ?string $source = null, ?int $sourceId = null, ?string $reference = null, ?int $assetId = null): int
    {
        $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
        $cashierSale = in_array($source, ['sale', 'sale_open_package'], true) && $type === 'sale' && $from && ! $to && $scope->saleLocation(\App\Models\User::findOrFail($actor), $from) && DB::table('sales')->where('id', $sourceId)->where('created_by', $actor)->where('warehouse_location_id', $from)->exists();
        $hybrid = $source === 'hybrid_consignment' && $sourceId && app(\App\Services\Commercial\ConsignmentService::class)->movementAllowed(\App\Models\User::findOrFail($actor), $sourceId, $from, $to);
        if (! $cashierSale && ! $hybrid) {
            $scope->movement($actor, $from, $to);
        }
        InventoryData::assert($quantity > 0 && round($quantity, 3) === $quantity, 'Cantidad inválida; máximo tres decimales.');
        InventoryData::assert(in_array($type, self::TYPES, true) && (trim($notes) !== '' || $source === 'inventory_count') && ($from || $to) && $from !== $to, 'Movimiento inválido.');

        return app(InventoryTransaction::class)->run(function () use ($productId, $quantity, $from, $to, $type, $actor, $notes, $source, $sourceId, $reference, $cashierSale, $assetId) {
            $product = Product::whereKey($productId)->lockForUpdate()->firstOrFail();
            $identifiedEvent = false;
            if ($product->tracks_individual_assets && in_array($source, ['event_dispatch', 'event_return'], true)) {
                $table = $source === 'event_dispatch' ? 'event_dispatch_items' : 'event_return_items';
                $foreign = $source === 'event_dispatch' ? 'event_dispatch_id' : 'event_return_id';
                $identifiedEvent = $quantity === 1.0 && DB::table($table)->where($foreign, $sourceId)->where('product_id', $productId)->whereNotNull('serial_number')->exists();
            }
            $identifiedTransfer = false;
            if ($product->tracks_individual_assets && $source === 'event_intake') {
                $identifiedEvent = $quantity === 1.0 && DB::table('event_intake_items')->where('intake_id', $sourceId)->where('product_id', $productId)->whereNotNull('serial_number')->exists();
            }
            if ($product->tracks_individual_assets && $source === 'event_custody_adjustment') {
                $identifiedEvent = $quantity === 1.0 && DB::table('event_custody_adjustment_items')->where('adjustment_id', $sourceId)->where('product_id', $productId)->whereNotNull('serial_number')->exists();
            }
            if (($product->tracks_individual_assets || $product->hybrid_asset_tracking) && in_array($source, ['inventory_transfer_send', 'inventory_transfer_receive'], true)) {
                $item = DB::table('inventory_transfer_items')->where('transfer_id', $sourceId)->where('product_id', $productId)->first();
                $identifiedTransfer = $item && count(InventoryData::json($item->asset_ids)) == $quantity;
            }
            InventoryData::assert(! $product->tracks_individual_assets || $identifiedEvent || $identifiedTransfer || ($assetId && $source === 'asset_maintenance' && $quantity === 1.0) || in_array($source, ['intelligent_capture', 'intelligent_capture_correction'], true), 'Los activos individuales requieren identificación de cada unidad.');
            InventoryData::assert((bool) $product->tracks_inventory, 'El artículo no controla inventario.');
            if ($product->hybrid_asset_tracking && $from) {
                $identified = DB::table('inventory_assets')->where('product_id', $productId)->where('location_id', $from)->lockForUpdate()->get();
                if ($assetId) {
                    InventoryData::assert($quantity === 1.0 && DB::table('inventory_assets')->where('id', $assetId)->where('product_id', $productId)->whereIn('location_id', array_filter([$from, $to]))->exists() && in_array($source, ['event_dispatch', 'event_intake', 'event_custody_adjustment', 'asset_maintenance'], true), 'La identidad no corresponde al movimiento autorizado.');
                } elseif (! $identifiedTransfer) {
                    $physical = DB::table('inventory_balances')->where('product_id', $productId)->where('location_id', $from)->value('quantity') ?? 0;
                    InventoryData::assert(\App\Services\Mobile\MobileContract::milli($physical) - $identified->count() * 1000 >= \App\Services\Mobile\MobileContract::milli($quantity), 'La cantidad genérica libre no alcanza. Selecciona las unidades identificadas por su código.');
                }
            }
            $snapshots = [];
            foreach (array_filter([$from, $to]) as $locationId) {
                $location = InventoryData::get('inventory_locations', $locationId);
                InventoryData::assert((bool) $location->active, 'Ubicación inactiva.');
                if ($locationId === $to && in_array($location->type, ['warehouse', 'stand'], true)) {
                    app(InventoryLocationService::class)->assertStorage($location);
                }
                $balance = DB::table('inventory_balances')->where('product_id', $productId)->where('location_id', $locationId)->lockForUpdate()->first();
                if ($locationId === $from && in_array($location->type, ['warehouse', 'stand'], true) && ! in_array($source, ['inventory_count', 'movement_correction', 'intelligent_capture_correction'], true) && ! in_array($type, ['event_dispatch', 'damage', 'loss'], true)) {
                    $stock = app(InventoryAvailabilityService::class)->stock($product, $locationId, demandProjection: [], context: app(InventoryAvailabilityService::class)->context($locationId, null, null, [$productId], ! $cashierSale));
                    InventoryData::assert($quantity <= $stock['available_stock'], 'La salida excede el inventario disponible; se respetan reservas y protección.', 'INVENTORY_STOCK_INSUFFICIENT');
                }
                $delta = $locationId === $from ? -$quantity : $quantity;
                $new = round((float) ($balance->quantity ?? 0) + $delta, 3);
                if ($new < 0) {
                    throw new InventoryException('Stock insuficiente.', 'INVENTORY_STOCK_INSUFFICIENT', ['product_id' => ['Disponible: '.($balance->quantity ?? 0).', solicitado: '.$quantity]]);
                }
                if ($balance) {
                    InventoryData::update('inventory_balances', $balance->id, ['quantity' => $new]);
                } else {
                    InventoryData::insert('inventory_balances', ['product_id' => $productId, 'location_id' => $locationId, 'quantity' => $new, 'initial_balance_pending' => in_array($source, ['catalog_receipt', 'purchase_receipt'], true)]);
                }
                $snapshots[$locationId] = ['before' => (float) ($balance->quantity ?? 0), 'after' => $new];
                app(InventoryTransaction::class)->stock($productId, $locationId, $actor);
                if ($location->legacy_inventory_id) {
                    $inventory = Inventory::findOrFail($location->legacy_inventory_id);
                    $pivot = $inventory->products()->where('products.id', $productId)->first();
                    if ($pivot) {
                        $inventory->products()->updateExistingPivot($productId, ['quantity' => $new]);
                    } else {
                        $inventory->products()->attach($productId, ['quantity' => $new, 'price' => $product->purchase_cost ?? 0]);
                    }
                }
            }
            $id = InventoryData::insert('inventory_movements', [
                'product_id' => $productId, 'quantity' => $quantity, 'from_location_id' => $from, 'to_location_id' => $to,
                'movement_type' => $type, 'created_by' => $actor, 'notes' => $notes,
                'source_type' => $source, 'source_id' => $sourceId, 'reference' => $reference, 'metadata' => ['balances' => $snapshots, 'product_name' => $product->display_name, 'unit' => $product->unit], 'occurred_at' => now(), 'recorded_at' => now(),
            ]);
            app(AuditService::class)->record($actor, $type, 'inventory_movement', $id, ['product_id' => $productId, 'quantity' => $quantity, 'from' => $from, 'to' => $to, 'notes' => $notes]);

            return $id;
        });
    }

    public function count(array $data, int $actor, bool $commercial = false): array
    {
        $data['notes'] = $data['notes'] ?? '';

        return app(InventoryTransaction::class)->run(function () use ($data, $actor, $commercial) {
            $product = Product::whereKey($data['product_id'])->lockForUpdate()->firstOrFail();
            $location = InventoryData::get('inventory_locations', $data['location_id']);
            InventoryData::assert((bool) $product->tracks_inventory, 'El artículo no controla inventario.');
            if ($commercial) {
                InventoryData::assert($location->active && $location->type === 'commercial', 'Ubicación comercial inválida.');
                app(InventoryAccess::class)->authorize(\App\Models\User::findOrFail($actor), 'inventory.adjust');
                $account = DB::table('commercial_accounts')->where('location_id', $location->id)->first();
                abort_unless($account, 404);
                app(\App\Services\Commercial\CommercialAccess::class)->authorize(\App\Models\User::findOrFail($actor), $account->id, 'finance');
            } else {
                app(InventoryLocationService::class)->assertStorage($location);
            }
            $balance = DB::table('inventory_balances')->where('product_id', $product->id)->where('location_id', $location->id)->lockForUpdate()->first();
            if (! $commercial) {
                app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert(\App\Models\User::findOrFail($actor), $location->id);
            }
            $before = (float) ($balance->quantity ?? 0);
            if (isset($data['expected_version']) && ! hash_equals(app(PhysicalCountContext::class)->version($product, $balance, (int) $location->id), $data['expected_version'])) {
                throw new InventoryException('El saldo o la referencia cambió desde tu revisión. Consulta el saldo actualizado y revisa el conteo capturado.', 'INVENTORY_COUNT_CONFLICT', [], 409);
            }
            if ($before !== (float) $data['expected_quantity']) {
                throw new InventoryException('Las existencias cambiaron. Consulta el saldo y vuelve a capturar el conteo.', 'INVENTORY_COUNT_CONFLICT', [], 409);
            }
            if ($data['purpose'] === 'initial') {
                InventoryData::assert(! DB::table('inventory_movements')->where('product_id', $product->id)->where(fn ($q) => $q->where('from_location_id', $location->id)->orWhere('to_location_id', $location->id))->exists(), 'El artículo ya tiene movimientos en este almacén. Usa Corrección por conteo físico.');
            }
            if (isset($data['loose_quantity'])) {
                InventoryData::assert((int) $product->inventory_pack_size > 1, 'El producto no tiene fraccionamiento de paquetes configurado.');
                $looseBefore = (float) (DB::table('pos_open_stock')->where('product_id', $product->id)->where('location_id', $location->id)->value('quantity') ?? 0);
                DB::table('pos_open_stock')->updateOrInsert(['product_id' => $product->id, 'location_id' => $location->id], ['quantity' => $data['loose_quantity'], 'created_at' => now(), 'updated_at' => now()]);
                app(AuditService::class)->record($actor, 'pos_loose_count', 'product', $product->id, ['location_id' => $location->id, 'before' => $looseBefore, 'after' => $data['loose_quantity']]);
            }
            $delta = round((float) $data['quantity'] - $before, 3);
            if (! $balance && $delta == 0) {
                // An authorized physical count of zero is evidence, not a fictitious movement.
                InventoryData::insert('inventory_balances', ['product_id' => $product->id, 'location_id' => $location->id, 'quantity' => 0]);
            }
            $movement = $delta == 0 ? null : $this->record($product->id, abs($delta), $delta < 0 ? $location->id : null, $delta > 0 ? $location->id : null, $delta < 0 ? 'adjustment_out' : 'adjustment_in', $actor, $data['notes'], 'inventory_count', null, $data['purpose'] === 'initial' ? 'Carga inicial' : 'Conteo físico');
            DB::table('inventory_balances')->where('product_id', $product->id)->where('location_id', $location->id)->update(['initial_balance_pending' => false]);
            $affected = app(InventorySupplyService::class)->rebalance($product->id, $location->id, $actor);
            foreach ($affected as $event) {
                app(InventoryAlertService::class)->event($event);
            }
            app(InventoryTransaction::class)->flushStock();
            app(AuditService::class)->record($actor, 'inventory_count', 'product', $product->id, $data + ['previous_quantity' => $before, 'movement_id' => $movement]);

            // The counted quantity is real on-hand AFTER prior sales; do not subtract them twice.
            $pendingSales = DB::table('sale_stock_reconciliations')->where('product_id', $product->id)->where('location_id', $location->id)->where('status', 'pending')->orderBy('id')->lockForUpdate()->get();
            foreach ($pendingSales as $pendingSale) {
                InventoryData::update('sale_stock_reconciliations', $pendingSale->id, ['status' => 'reconciled', 'reconciled_by' => $actor, 'reconciled_at' => now()]);
                app(AuditService::class)->record($actor, 'sale_stock_reconciled_by_count', 'sale_stock_reconciliation', $pendingSale->id, ['quantity' => $pendingSale->quantity, 'physical_quantity' => (float) $data['quantity']]);
            }

            $pendingCommercial = DB::table('commercial_stock_reconciliations')->where('product_id', $product->id)->where('status', 'pending')->where(fn ($q) => $q->where('source_location_id', $location->id)->orWhere('destination_location_id', $location->id))->lockForUpdate()->get();
            foreach ($pendingCommercial as $pending) {
                $column = $pending->source_location_id === $location->id ? 'source_counted_at' : 'destination_counted_at';
                $values = [$column => now()];
                if (($column === 'source_counted_at' && $pending->destination_counted_at) || ($column === 'destination_counted_at' && $pending->source_counted_at)) {
                    $values['status'] = 'reconciled';
                }
                InventoryData::update('commercial_stock_reconciliations', $pending->id, $values);
                app(InventoryAlertService::class)->stock($product->id, $pending->source_location_id, $actor);
                app(AuditService::class)->record($actor, 'commercial_stock_counted', 'commercial_stock_reconciliation', $pending->id, ['location_id' => $location->id, 'column' => $column]);
            }

            app(InventoryAlertService::class)->stock($product->id, $location->id, $actor);

            return ['reconciled_sale_lines' => $pendingSales->count(), 'product_id' => $product->id, 'location_id' => $location->id, 'previous_quantity' => $before, 'quantity' => (float) $data['quantity'], 'difference' => $delta, 'movement_id' => $movement, 'affected_events' => array_map(function ($id) use ($actor) {
                $s = app(InventorySupplyService::class)->event($id);
                if (! app(InventoryAccess::class)->allows(\App\Models\User::findOrFail($actor), 'events.view')) {
                    unset($s['client_name']);
                }

                return $s;
            }, $affected)];
        });
    }

    public function adopt(int $locationId, int $actor): array
    {
        return app(InventoryTransaction::class)->run(function () use ($locationId, $actor) {
            $location = InventoryData::get('inventory_locations', $locationId, true);
            InventoryData::assert($location->legacy_inventory_id && ! $location->adopted_at, 'Ubicación sin inventario anterior o ya importada.');
            InventoryData::assert(! DB::table('inventory_balances')->where('location_id', $locationId)->exists(), 'La ubicación ya tiene movimientos.');
            $inventory = Inventory::with('products')->findOrFail($location->legacy_inventory_id);
            foreach ($inventory->products->sortBy('id') as $product) {
                $quantity = (float) $product->pivot->quantity;
                InventoryData::assert($quantity >= 0, 'Saldo anterior negativo; conciliar antes de importar.');
                if ($quantity > 0) {
                    $this->record($product->id, $quantity, null, $locationId, 'adjustment_in', $actor, 'Saldo de apertura del inventario anterior', 'legacy_inventory', $inventory->id);
                }
            }
            InventoryData::update('inventory_locations', $locationId, ['adopted_at' => now()]);

            return ['location_id' => $locationId, 'imported' => true];
        });
    }

    public function reverse(int $id, int $actor, string $reason, bool $domain = false): int
    {
        return app(InventoryTransaction::class)->run(function () use ($id, $actor, $reason, $domain) {
            $movement = InventoryData::get('inventory_movements', $id, true);
            InventoryData::assert($domain || ! in_array($movement->source_type, ['sale', 'event_dispatch', 'event_return', 'event_intake', 'event_custody_adjustment', 'asset_maintenance', 'purchase_receipt', 'inventory_transfer_send', 'inventory_transfer_receive'], true), 'Usa la cancelación o devolución del módulo de origen para conservar su trazabilidad.');
            InventoryData::assert(! \Illuminate\Support\Facades\DB::table('commercial_lines')->where('inventory_movement_id', $id)->exists(), 'El movimiento tiene una operación comercial confirmada; requiere conciliación autorizada.');
            InventoryData::assert(! in_array($movement->source_type, ['intelligent_capture', 'intelligent_capture_correction'], true), 'Solicita conciliación autorizada de la captura para conservar activos y custodia.');
            InventoryData::assert(! DB::table('inventory_movements')->where('source_type', 'movement_correction')->where('source_id', $id)->exists(), 'Movimiento ya corregido.');

            return $this->record($movement->product_id, (float) $movement->quantity, $movement->to_location_id, $movement->from_location_id, 'correction', $actor, $reason, 'movement_correction', $id);
        });
    }
}
