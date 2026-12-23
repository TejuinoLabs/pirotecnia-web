<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryTransaction;
use App\Services\Inventory\SaleService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SaleCorrectionService
{
    public function authorize(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.manage');
        app(InventoryAccess::class)->authorize($actor, 'sales.view');
        app(InventoryAccess::class)->authorize($actor, 'sales.correct');
        if (app(PosAccess::class)->scoped($actor)) {
            app(PosAccess::class)->authorize($actor, 'finance.amounts.edit');
        }
    }

    private function decimal(mixed $value, int $scale = 2): string
    {
        return is_float($value) ? number_format($value, $scale, '.', '') : (string) $value;
    }

    public function context(User $actor, int $id): array
    {
        $this->authorize($actor);
        $data = app(SaleService::class)->show($id);
        Data::assert($data['sale']['uses_operational_inventory'] && in_array($data['sale']['status'], ['draft', 'completed']), 'La venta no está activa o requiere conciliación histórica.');
        $data['products'] = Product::where(fn ($q) => $q->where(fn ($active) => $active->where('active', true)->where('is_sellable', true)->where('tracks_individual_assets', false))->orWhereIn('id', collect($data['items'])->pluck('product_id')))->orderBy('name')->get(['id', 'name', 'sale_price', 'catalog_parent_id', 'inventory_pack_size', 'sku']);
        $ids = $data['products']->pluck('id');
        $registeredPresentations = collect($data['items'])->pluck('presentation_id')->filter()->unique();
        $data['presentations'] = DB::table('product_presentations')->whereIn('inventory_product_id', $ids)
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $registeredPresentations))
            ->orderBy('name')->get(['id', 'product_id', 'inventory_product_id', 'name', 'is_active']);
        $data['pending_cancellation'] = DB::table('sale_cancellation_requests')->where('sale_id', $id)->where('status', 'pending')->exists();
        $data['prices'] = $data['sale']['client_type_id'] ? DB::table('price_list_items')->where('client_type_id', $data['sale']['client_type_id'])->where('currency', 'MXN')->whereIn('product_presentetion_id', $data['presentations']->pluck('id'))->get()->map(fn ($p) => ['presentation_id' => $p->product_presentetion_id, 'price' => Fixed::money((int) $p->price)]) : [];
        $data['history'] = DB::table('sale_revisions as r')->leftJoin('users as u', 'u.id', '=', 'r.actor_id')->where('sale_id', $id)->orderByDesc('revision')->get(['r.revision', 'r.created_at', 'r.reason', 'u.name as actor']);

        return $data;
    }

    public function validate(array $input): array
    {
        return Validator::make($input, [
            'expected_revision' => ['required', 'integer', 'min:0'], 'physical_stock_confirmed' => ['sometimes', 'boolean'], 'reason' => ['nullable', 'string', 'max:1000'],
            'client_name' => ['required', 'string', 'max:255'], 'client_phone' => ['nullable', 'string', 'max:100'], 'client_email' => ['nullable', 'email', 'max:255'], 'client_address' => ['nullable', 'string', 'max:255'], 'client_permit' => ['nullable', 'string', 'max:100'],
            'discount' => ['required', 'numeric', 'min:0', 'decimal:0,2'], 'tax' => ['required', 'numeric', 'min:0', 'decimal:0,2'], 'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:50'], 'items.*' => ['array:product_id,presentation_id,price_tier,quantity,unit_price'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'], 'items.*.presentation_id' => ['nullable', 'integer', 'exists:product_presentations,id'], 'items.*.price_tier' => ['sometimes', 'in:unit,package,wholesale_package,distributor'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'], 'items.*.unit_price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();
    }

    public function save(User $actor, int $id, array $data): array
    {
        $this->authorize($actor);

        // Empty contact inputs arrive as null; legacy sales require non-null phone/email.
        // Normalize after idempotency hashing so existing retry payloads remain compatible.
        foreach (['client_phone', 'client_email', 'client_address', 'client_permit'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = (string) ($data[$field] ?? '');
            }
        }

        return app(InventoryTransaction::class)->run(function () use ($actor, $id, $data) {
            $sale = Data::get('sales', $id, true);
            Data::assert((int) $sale->edit_revision === (int) $data['expected_revision'], 'La venta cambió. Recarga antes de guardar.', 'SALE_REVISION_CONFLICT');
            Data::assert($sale->uses_operational_inventory && in_array($sale->status, ['draft', 'completed']), 'La venta no permite esta edición.');
            Data::assert(! DB::table('sale_cancellation_requests')->where('sale_id', $id)->where('status', 'pending')->exists(), 'Resuelve la solicitud de cancelación pendiente antes de editar esta venta.');
            $record = DB::table('cashier_receipts')->where('sale_id', $id)->lockForUpdate()->first();
            $before = app(SaleService::class)->show($id);
            $receipt = $record ? Data::json($record->receipt) : null;
            $items = [];
            foreach ($data['items'] as $line) {
                $line['quantity'] = $this->decimal($line['quantity'], 3);
                $line['unit_price'] = $this->decimal($line['unit_price']);
                if (empty($line['presentation_id'])) {
                    unset($line['presentation_id']);
                }
                $items[] = $line;
            }
            $pairs = array_map(fn ($l) => $l['product_id'].':'.($l['price_tier'] ?? 'unit'), $items);
            Data::assert(count($pairs) === count(array_unique($pairs)), 'Combina las cantidades de una misma presentación en una sola partida.');
            $gross = array_sum(array_map(fn ($l) => Fixed::line(Fixed::parse($l['quantity'], 3), Fixed::parse($l['unit_price'])), $items));
            $total = $gross - Fixed::parse($this->decimal($data['discount'])) + Fixed::parse($this->decimal($data['tax'])) + Fixed::parse((string) ($sale->shipping_cost ?? '0.00'));
            $payload = array_intersect_key($data, array_flip(['client_name', 'client_phone', 'client_email', 'client_address', 'client_permit', 'discount', 'tax', 'notes']));
            $payload += ['shipping_cost' => (string) ($sale->shipping_cost ?? '0.00'), 'date' => $sale->date, 'status' => $sale->status, 'warehouse_location_id' => $sale->warehouse_location_id, 'client_id' => $sale->client_id, 'customer_id' => $sale->customer_id ?? null, 'client_type_id' => $sale->client_type_id, 'items' => $items];
            $normalize = fn ($rows) => collect($rows)->map(fn ($l) => [(int) $l['product_id'], (int) ($l['presentation_id'] ?? 0), $l['price_tier'] ?? 'unit', Fixed::parse($this->decimal($l['quantity'], 3), 3), Fixed::parse($this->decimal($l['unit_price']))])->sortBy(fn ($l) => json_encode($l))->values()->all();
            $normalized = $normalize($items);
            $previousNormalized = $normalize(array_map(fn ($l) => (array) $l, $before['items']));
            $goodsChanged = $normalized !== $previousNormalized;
            $stockChanged = array_map(fn ($l) => array_slice($l, 0, 4), $normalized) !== array_map(fn ($l) => array_slice($l, 0, 4), $previousNormalized);
            Data::assert(Fixed::parse($this->decimal($data['discount'])) <= $gross, 'El descuento no puede superar el subtotal.');
            $amountsChanged = Fixed::parse($this->decimal($sale->discount)) !== Fixed::parse($this->decimal($data['discount'])) || Fixed::parse($this->decimal($sale->tax)) !== Fixed::parse($this->decimal($data['tax']));
            Data::assert(empty($receipt['online_payment_reference']) || (! $goodsChanged && ! $amountsChanged), 'La venta tiene un pago de pedido registrado. Concilia el pago antes de cambiar sus importes.');
            if (! $stockChanged) {
                if ($record) {
                    app(CashierCustomerService::class)->update($actor, $id, array_intersect_key($data, array_flip(['client_name', 'client_phone', 'client_email', 'client_address', 'client_permit'])));
                    $receipt = Data::json(DB::table('cashier_receipts')->where('id', $record->id)->value('receipt'));
                }
                $revision = (int) $sale->edit_revision + 1;
                if ($goodsChanged || $amountsChanged) {
                    $previousItems = collect($before['items'])->keyBy(fn ($l) => $l->product_id.':'.($l->price_tier ?? 'unit'));
                    foreach ($items as $line) {
                        $copy = (array) $previousItems[$line['product_id'].':'.($line['price_tier'] ?? 'unit')];
                        unset($copy['id'], $copy['created_at'], $copy['updated_at']);
                        Data::insert('operational_sale_items', array_replace($copy, ['sale_revision' => $revision, 'unit_price' => $line['unit_price'], 'subtotal' => Fixed::money(Fixed::line(Fixed::parse($line['quantity'], 3), Fixed::parse($line['unit_price'])))]));
                    }
                } else {
                    app(SaleService::class)->items($id)->update(['sale_revision' => $revision]);
                }
                Data::update('sales', $id, array_intersect_key($data, array_flip(['client_name', 'client_phone', 'client_email', 'client_address', 'client_permit', 'notes'])) + ['edit_revision' => $revision, 'subtotal' => Fixed::money($gross), 'total' => Fixed::money($total), 'discount' => Fixed::money(Fixed::parse($this->decimal($data['discount']))), 'tax' => Fixed::money(Fixed::parse($this->decimal($data['tax'])))]);
                $updated = app(SaleService::class)->show($id);
            } else {
                $updated = app(SaleService::class)->save($payload, $actor->id, $id, $record !== null, true);
            }
            if ($record && $stockChanged) {
                $hasPending = DB::table('sale_stock_reconciliations')->whereIn('sale_item_id', app(SaleService::class)->items($id)->select('id'))->where('status', 'pending')->exists();
                Data::assert(! $hasPending || ($data['physical_stock_confirmed'] ?? false), 'Confirma que la mercancía de la venta corregida existe físicamente antes de registrar el faltante administrativo.', 'PHYSICAL_STOCK_CONFIRMATION_REQUIRED');
            }
            if ($record) {
                if ($goodsChanged || $amountsChanged) {
                    $previousLines = collect($receipt['items'])->keyBy(fn ($l) => $l['product_id'].':'.($l['price_tier'] ?? 'unit'));
                    $lines = [];
                    $typeName = $sale->client_type_id ? DB::table('client_types')->where('id', $sale->client_type_id)->value('name') : null;
                    $remainingDiscount = Fixed::parse($this->decimal($data['discount']));
                    $remainingGross = $gross;
                    foreach ($updated['items'] as $line) {
                        $row = (array) $line;
                        $lineGross = Fixed::parse($this->decimal($row['subtotal']));
                        $discount = $remainingGross > 0 ? PosDiscountService::proportion($remainingDiscount, $lineGross, $remainingGross) : 0;
                        $remainingDiscount -= $discount;
                        $remainingGross -= $lineGross;
                        $previous = $previousLines[$row['product_id'].':'.($row['price_tier'] ?? 'unit')] ?? [];
                        $row['reference_unit_price'] = $previous['reference_unit_price'] ?? $row['unit_price'];
                        $row['discount_cents'] = $discount;
                        $row['gross_subtotal'] = Fixed::money($lineGross);
                        $row['subtotal'] = Fixed::money($lineGross - $discount);
                        if (isset($previous['unit_weight_kg']) && (int) ($previous['presentation_id'] ?? 0) === (int) ($row['presentation_id'] ?? 0)) {
                            $row['unit_weight_kg'] = $previous['unit_weight_kg'];
                            $row['total_weight_kg'] = Fixed::quantity(intdiv(Fixed::parse($this->decimal($row['quantity'], 3), 3) * Fixed::parse((string) $row['unit_weight_kg'], 3) + 500, 1000));
                        }
                        Data::update('operational_sale_items', $row['id'], ['discount_cents' => $discount, 'client_type_id' => $sale->client_type_id, 'client_type_name' => $typeName, 'reference_unit_price' => $row['reference_unit_price'], 'price_origin' => 'admin_correction']);
                        $lines[] = $row;
                    }
                    $receipt['items'] = $lines;
                }
                $receipt['discount_cents'] = Fixed::parse($this->decimal($data['discount']));
                $receipt['tax_cents'] = Fixed::parse($this->decimal($data['tax']));
                $receipt['customer'] = array_replace($receipt['customer'] ?? [], ['name' => $data['client_name'], 'address' => $data['client_address'] ?? '', 'phone' => $data['client_phone'] ?? '', 'permit' => $data['client_permit'] ?? '']);
                $receipt['total_cents'] = $total;
                $receipt['sale_revision'] = (int) $updated['sale']['edit_revision'];
                $receipt['correction_physical_stock_confirmed'] = (bool) ($data['physical_stock_confirmed'] ?? false);
                $receipt['corrected_at'] = now()->toIso8601String();
                Data::update('cashier_receipts', $record->id, ['receipt' => $receipt]);
            }
            $updated = app(SaleService::class)->show($id);
            $snapshot = ['before' => $before, 'receipt_before' => $record ? Data::json($record->receipt) : null, 'after' => $updated, 'receipt_after' => $receipt];
            Data::insert('sale_revisions', ['sale_id' => $id, 'revision' => $updated['sale']['edit_revision'], 'actor_id' => $actor->id, 'snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), 'reason' => $data['reason'] ?? null]);
            app(AuditService::class)->record($actor->id, 'sale_administratively_corrected', 'sale', $id, ['revision' => $updated['sale']['edit_revision'], 'previous_total' => $sale->total, 'total' => $updated['sale']['total']]);

            return $this->context($actor, $id);
        });
    }
}
