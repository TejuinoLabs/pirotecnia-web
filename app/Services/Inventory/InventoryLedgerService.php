<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class InventoryLedgerService
{
    public const ORIGINS = [
        'sale' => ['sale', 'sale_open_package', 'sale_pending_return'],
        'event' => ['event_dispatch', 'event_return'],
        'purchase' => ['purchase_receipt'],
        'transfer' => ['inventory_transfer_send', 'inventory_transfer_receive'],
        'count' => ['inventory_count'],
        'adjustment' => ['inventory_quick', 'inventory_adjustment', 'movement_correction'],
        'commercial' => ['commercial_delivery', 'commercial_return', 'commercial_adjustment', 'commercial_sale'],
        'capture' => ['intelligent_capture', 'intelligent_capture_correction'],
        'legacy' => ['legacy_inventory'],
    ];

    public const SOURCE_LABELS = [
        'sale' => 'Venta', 'sale_open_package' => 'Venta con apertura', 'sale_pending_return' => 'Devolución de venta conciliada',
        'event_dispatch' => 'Salida de evento', 'event_return' => 'Devolución de evento', 'purchase_receipt' => 'Recepción de compra',
        'inventory_transfer_send' => 'Envío de traslado', 'inventory_transfer_receive' => 'Recepción de traslado',
        'inventory_count' => 'Conteo físico', 'inventory_quick' => 'Movimiento manual', 'inventory_adjustment' => 'Ajuste', 'movement_correction' => 'Corrección de movimiento',
        'commercial_delivery' => 'Entrega comercial', 'commercial_return' => 'Devolución comercial', 'commercial_adjustment' => 'Ajuste comercial', 'commercial_sale' => 'Liquidación comercial',
        'intelligent_capture' => 'Captura revisada', 'intelligent_capture_correction' => 'Corrección de captura', 'legacy_inventory' => 'Apertura histórica',
    ];

    public function query(User $actor, array $input)
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.view');
        $data = Validator::make($input, ['product_id' => ['nullable', 'integer'], 'category_id' => ['nullable', 'integer'], 'location_id' => ['nullable', 'integer'], 'movement_type' => ['nullable', Rule::in(InventoryMovementService::TYPES)], 'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date'], 'event_id' => ['nullable', 'integer'], 'purchase_id' => ['nullable', 'integer'], 'created_by' => ['nullable', 'integer'], 'origin' => ['nullable', Rule::in(array_keys(self::ORIGINS))], 'sale_id' => ['nullable', 'integer', 'min:1'], 'transfer_id' => ['nullable', 'integer', 'min:1'], 'commercial_operation_id' => ['nullable', 'integer', 'min:1']])->validate();
        $location = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->location($actor, isset($data['location_id']) ? (int) $data['location_id'] : null);
        $q = DB::table('inventory_movements')->join('products', 'products.id', '=', 'product_id')->leftJoin('inventory_locations as origin', 'origin.id', '=', 'from_location_id')->leftJoin('inventory_locations as destination', 'destination.id', '=', 'to_location_id')->join('users', 'users.id', '=', 'created_by');
        foreach (['product_id', 'movement_type', 'created_by'] as $field) {
            if (isset($data[$field])) {
                $q->where('inventory_movements.'.$field, $data[$field]);
            }
        }
        if (isset($data['category_id'])) {
            $q->where('products.category_id', $data['category_id']);
        }
        if ($location) {
            $q->where(fn ($q) => $q->where('from_location_id', $location)->orWhere('to_location_id', $location));
        }
        if (isset($data['date_from'])) {
            $q->where('occurred_at', '>=', $data['date_from'].' 00:00:00');
        }
        if (isset($data['date_to'])) {
            $q->where('occurred_at', '<', \Carbon\CarbonImmutable::parse($data['date_to'])->addDay()->startOfDay());
        }
        if (isset($data['event_id'])) {
            $q->where(fn ($q) => $q->where(fn ($q) => $q->where('source_type', 'event_dispatch')->whereIn('source_id', DB::table('event_dispatches')->where('event_id', $data['event_id'])->select('id')))->orWhere(fn ($q) => $q->where('source_type', 'event_return')->whereIn('source_id', DB::table('event_returns')->where('event_id', $data['event_id'])->select('id'))));
        }
        if (isset($data['purchase_id'])) {
            $q->where('source_type', 'purchase_receipt')->whereIn('source_id', DB::table('purchase_receipts')->where('purchase_id', $data['purchase_id'])->select('id'));
        }
        if (isset($data['origin'])) {
            $q->where(function ($q) use ($data) {
                $q->whereIn('inventory_movements.source_type', self::ORIGINS[$data['origin']]);
                if ($data['origin'] === 'adjustment') {
                    $q->orWhere(fn ($q) => $q->whereNull('inventory_movements.source_type')->whereIn('inventory_movements.movement_type', ['adjustment_in', 'adjustment_out', 'damage', 'loss']));
                }
            });
        }
        if (isset($data['sale_id'])) {
            $sale = $data['sale_id'];
            $q->where(function ($q) use ($sale) {
                $q->where(fn ($q) => $q->whereIn('inventory_movements.source_type', ['sale', 'sale_open_package'])->where('inventory_movements.source_id', $sale))
                    ->orWhere(fn ($q) => $q->where('inventory_movements.source_type', 'movement_correction')->whereIn('inventory_movements.source_id', DB::table('inventory_movements')->whereIn('source_type', ['sale', 'sale_open_package'])->where('source_id', $sale)->select('id')))
                    ->orWhere(fn ($q) => $q->where('inventory_movements.source_type', 'sale_pending_return')->whereIn('inventory_movements.source_id', DB::table('sale_stock_reconciliations as r')->join('operational_sale_items as i', 'i.id', '=', 'r.sale_item_id')->where('i.sale_id', $sale)->select('r.id')));
            });
        }
        if (isset($data['transfer_id'])) {
            $q->whereIn('inventory_movements.source_type', self::ORIGINS['transfer'])->where('inventory_movements.source_id', $data['transfer_id']);
        }
        if (isset($data['commercial_operation_id'])) {
            $q->whereIn('inventory_movements.source_type', self::ORIGINS['commercial'])->where('inventory_movements.source_id', $data['commercial_operation_id']);
        }
        $case = $location ? '(CASE WHEN ledger.to_location_id = ? THEN ledger.quantity ELSE 0 END - CASE WHEN ledger.from_location_id = ? THEN ledger.quantity ELSE 0 END)' : '(CASE WHEN ledger.to_location_id IS NOT NULL THEN ledger.quantity ELSE 0 END - CASE WHEN ledger.from_location_id IS NOT NULL THEN ledger.quantity ELSE 0 END)';

        return $q->select('inventory_movements.*', 'products.name as product_name', 'products.caliber as product_caliber', 'origin.name as origin', 'destination.name as destination', 'users.name as actor')->selectRaw('(SELECT COALESCE(SUM('.$case.'),0) FROM inventory_movements ledger WHERE ledger.product_id = inventory_movements.product_id AND ledger.id <= inventory_movements.id) as balance', $location ? [$location, $location] : []);
    }

    public function present(object $movement): object
    {
        $movement->source_label = self::SOURCE_LABELS[$movement->source_type] ?? ($movement->source_type ?: 'Movimiento manual sin documento');
        $movement->source_document = $movement->source_label.($movement->source_id !== null ? ' #'.$movement->source_id : '');
        $metadata = InventoryData::json($movement->metadata);
        $movement->product_name = $metadata['product_name'] ?? (new Product(['name' => $movement->product_name, 'caliber' => $movement->product_caliber]))->display_name;
        $movement->balance = (float) $movement->balance;
        $movement->balances = $metadata['balances'] ?? [];
        $movement->balance_changes = collect($movement->balances)->map(fn ($b, $id) => ['location_id' => (int) $id, 'location' => (int) $id === $movement->from_location_id ? $movement->origin : ((int) $id === $movement->to_location_id ? $movement->destination : '#'.$id), 'before' => $b['before'], 'after' => $b['after']])->values()->all();
        unset($movement->product_caliber);

        return $movement;
    }
}
