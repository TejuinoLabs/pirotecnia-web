<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryException;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Ramsey\Uuid\Uuid;

/** Preview and commit execute the same existing quote/save engine. Preview rolls back every write. */
final class PosAccountTransferService
{
    public function __construct(private PosAccountService $accounts, private PosDraftService $drafts) {}

    public function execute(User $actor, array $input): array
    {
        $v = Validator::make($input, [
            'request_id' => 'required|uuid', 'operation' => 'required|in:move,split,merge',
            'sources' => 'required|array|min:1|max:50', 'sources.*.uuid' => 'required|uuid|distinct', 'sources.*.revision' => 'required|integer|min:0',
            'sources.*.lines' => 'sometimes|array', 'sources.*.lines.*' => 'integer|min:1|max:999999',
            'target_uuid' => 'required|uuid', 'target_revision' => 'nullable|integer|min:0', 'new_target' => 'required|boolean',
            'price_policy' => 'required|in:catalog,preserve', 'promotion_policy' => 'required|in:target,none',
            'reason' => 'required|string|min:5|max:1000', 'preview_hash' => 'nullable|string|size:64', 'preview' => 'required|boolean',
        ])->validate();
        if ($v['preview']) {
            try {
                app(InventoryTransaction::class)->run(function () use ($actor, $v) {
                    throw new PosAccountPreview($this->apply($actor, $v));
                });
            } catch (PosAccountPreview $preview) {
                return $preview->result;
            }
        }
        Data::assert(! empty($v['preview_hash']), 'Revisa los importes antes de confirmar.');

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'pos-account:'.$v['operation'], $v, fn () => $this->apply($actor, $v));
    }

    private function editable(User $actor, string $uuid, string $action, int $revision): object
    {
        $d = $this->accounts->get($actor, $uuid, $action, true);
        $this->accounts->assertRevision($d, $revision);
        if (PosAccountState::of($d) !== PosAccountState::Open || $d->payment_request) {
            throw new InventoryException('Vuelve las cuentas a selección y resuelve los cobros pendientes.', 'ACCOUNT_LOCKED', [], 409);
        }
        app(\App\Services\Payments\PosPaymentService::class)->assertUnencumbered($d->id);
        Data::assert(! $d->consignment_season_id, 'La cuenta vinculada a una entrega debe concluir su operación de consignación.');
        Data::assert(! DB::table('public_catalog_requests')->where('draft_id', $d->id)->exists(), 'Completa el pedido público antes de mover sus productos reservados.');

        return $d;
    }

    private function body(User $actor, object $d): array
    {
        $body = ['total_weight_kg' => null, 'shipping_cost' => Fixed::money($d->shipping_cents ?? 0), 'preserve_cart' => true, 'revision' => (int) $d->revision, 'date' => substr($d->sale_date ?: now()->toDateString(), 0, 10), 'items' => []];
        foreach (['location_id', 'client_type_id', 'customer_id', 'season_id', 'client_name', 'client_address', 'client_phone', 'client_email', 'client_permit', 'sale_mode', 'promotion_code'] as $key) {
            $body[$key] = $d->$key;
        }
        $body['mode_amounts'] = Data::json($d->mode_amounts);
        $body['discounts'] = ['lines' => []];
        $lines = DB::table('pos_draft_items')->where('draft_id', $d->id)->orderBy('position')->get()->map(fn ($l) => (array) $l)->all();
        // Freeze each line's allocated MANUAL discount. Promotions always run again on the resulting carts.
        $summary = app(PosDiscountService::class)->calculate($actor, $lines, Data::json($d->discounts));
        foreach ($lines as $line) {
            $item = array_intersect_key($line, array_flip(['line_uuid', 'product_id', 'presentation_id', 'price_tier', 'captured_name', 'display_name', 'presentation_label', 'unit_price', 'reference_price', 'price_state', 'notes', 'unit_weight_kg']));
            $item['quantity'] = (string) intdiv(Fixed::parse((string) $line['quantity'], 3), 1000);
            foreach (['unit_price', 'reference_price'] as $money) {
                if ($item[$money] !== null) {
                    $item[$money] = Fixed::money(Fixed::parse((string) $item[$money]));
                }
            }
            if ($item['unit_weight_kg'] !== null) {
                $item['unit_weight_kg'] = Fixed::quantity(Fixed::parse((string) $item['unit_weight_kg'], 3));
            }
            $body['items'][] = $item;
            if ($amount = $summary['lines'][$line['line_uuid']] ?? 0) {
                $body['discounts']['lines'][$line['line_uuid']] = ['type' => 'amount', 'value' => Fixed::money($amount)];
            }
        }

        return $body;
    }

    private function apply(User $actor, array $v): array
    {
        $sources = [];
        foreach ($v['sources'] as $source) {
            Data::assert($source['uuid'] !== $v['target_uuid'], 'Elige una cuenta de destino distinta.');
            $d = $this->editable($actor, $source['uuid'], $v['operation'], $source['revision']);
            $sources[] = [$d, $source, $this->body($actor, $d)];
        }
        $location = $sources[0][0]->location_id;
        Data::assert($location !== null, 'Selecciona primero el punto de venta.');
        if ($v['new_target']) {
            Data::assert(! DB::table('pos_drafts')->where('uuid', $v['target_uuid'])->exists(), 'La cuenta destino ya existe.');
            $this->accounts->create($actor, ['request_id' => $v['target_uuid'], 'uuid' => $v['target_uuid'], 'location_id' => $location]);
        }
        $target = $this->editable($actor, $v['target_uuid'], 'edit', $v['new_target'] ? 0 : ($v['target_revision'] ?? -1));
        Data::assert((int) $target->location_id === (int) $location, 'Las cuentas deben pertenecer al mismo punto de venta.');
        $body = $this->body($actor, $target);
        if ($v['new_target']) {
            foreach (['client_type_id', 'customer_id', 'season_id', 'client_name', 'client_address', 'client_phone', 'client_email', 'client_permit', 'sale_mode', 'mode_amounts'] as $key) {
                $body[$key] = $sources[0][2][$key];
            }
        }
        if ($v['promotion_policy'] === 'none') {
            $body['promotion_code'] = null;
        }
        if ($v['price_policy'] === 'preserve') {
            abort_unless(app(PosAccess::class)->at($actor, 'sales.price.override', (int) $location) || app(PosAccess::class)->at($actor, 'products.manage', (int) $location), 403, 'Conservar precios de otra cuenta requiere autorización para ajustar precios.');
        }
        $before = [['uuid' => $target->uuid, 'total_cents' => (int) $target->account_total_cents]];
        $results = [];
        foreach ($sources as [$d, $source, $sourceBody]) {
            Data::assert((int) $d->location_id === (int) $location, 'Las cuentas deben pertenecer a la misma sucursal.');
            $before[] = ['uuid' => $d->uuid, 'total_cents' => (int) $d->account_total_cents];
            $remaining = [];
            $moved = 0;
            $known = array_column($sourceBody['items'], 'line_uuid');
            Data::assert(! array_diff(array_keys($source['lines'] ?? []), $known), 'Una partida seleccionada ya no existe.');
            foreach ($sourceBody['items'] as $line) {
                $key = $line['line_uuid'];
                $count = (int) $line['quantity'];
                $take = $v['operation'] === 'merge' ? $count : (int) ($source['lines'][$key] ?? 0);
                Data::assert($take <= $count, 'La cantidad excede las unidades de '.$line['captured_name'].'.');
                if (! $take) {
                    $remaining[] = $line;

                    continue;
                }
                $moved += $take;
                $discount = Fixed::parse($sourceBody['discounts']['lines'][$key]['value'] ?? '0.00');
                $portion = PosDiscountService::proportion($discount, $take, $count);
                $copy = $line;
                $copy['quantity'] = (string) $take;
                $copy['line_uuid'] = Uuid::uuid5($v['request_id'], $d->uuid.':'.$key)->toString();
                if ($v['price_policy'] === 'catalog' && $line['product_id']) {
                    $offer = app(PosPriceService::class)->offer(Product::findOrFail($line['product_id']), $line['presentation_id'], $line['price_tier'], $body['client_type_id']);
                    $copy['unit_price'] = $copy['reference_price'] = ($offer['requires_price'] ?? false) ? null : $offer['unit_price'];
                    $copy['price_state'] = $copy['unit_price'] === null ? 'pending' : 'registered';
                } elseif ($copy['unit_price'] !== null) {
                    $copy['price_state'] = 'manual';
                }
                $body['items'][] = $copy;
                if ($portion) {
                    $body['discounts']['lines'][$copy['line_uuid']] = ['type' => 'amount', 'value' => Fixed::money($portion)];
                }
                unset($sourceBody['discounts']['lines'][$key]);
                if ($take < $count) {
                    $line['quantity'] = (string) ($count - $take);
                    $remaining[] = $line;
                    if ($discount - $portion) {
                        $sourceBody['discounts']['lines'][$key] = ['type' => 'amount', 'value' => Fixed::money($discount - $portion)];
                    }
                }
            }
            Data::assert($moved > 0, 'Selecciona al menos una unidad de cada cuenta origen.');
            if ($v['operation'] === 'merge') {
                $body['shipping_cost'] = Fixed::money(Fixed::parse($body['shipping_cost']) + (int) ($d->shipping_cents ?? 0));
                Data::update('pos_drafts', $d->id, ['status' => 'merged', 'merged_into_id' => $target->id, 'revision' => $d->revision + 1, 'last_activity_at' => now()]);
                $this->accounts->finished($d->id, $actor);
            } else {
                $sourceBody['items'] = $remaining;
                $sourceBody['request_id'] = Uuid::uuid5($v['request_id'], $d->uuid)->toString();
                $results[] = $this->drafts->save($actor, $d->uuid, $sourceBody);
            }
            Data::insert('pos_account_links', ['request_id' => $v['request_id'], 'operation' => $v['operation'], 'source_id' => $d->id, 'target_id' => $target->id, 'actor_id' => $actor->id, 'details' => ['units' => $moved, 'reason' => $v['reason'], 'price_policy' => $v['price_policy'], 'source_revision' => $d->revision, 'target_revision' => $target->revision]]);
            $this->accounts->audit($actor, $d, $v['operation'], ['target' => $target->uuid, 'units' => $moved, 'reason' => $v['reason'], 'request_id' => $v['request_id']], ['revision' => $d->revision, 'total_cents' => (int) $d->account_total_cents]);
        }
        $body['request_id'] = Uuid::uuid5($v['request_id'], $target->uuid)->toString();
        $results[] = $this->drafts->save($actor, $target->uuid, $body);
        $summary = array_map(fn ($r) => ['uuid' => $r['uuid'], 'customer' => $r['client_name'], 'client_type_id' => $r['client_type_id'], 'revision' => $r['revision'], 'total_cents' => $r['totals']['known_total_cents'], 'discount_cents' => $r['discount_summary']['discount_cents'], 'shipping_cost' => $r['shipping_cost'], 'blockers' => $r['blockers'], 'items' => array_map(fn ($l) => array_intersect_key($l, array_flip(['line_uuid', 'product_id', 'captured_name', 'quantity', 'unit_price', 'price_state'])), $r['items'])], $results);
        $hash = hash('sha256', json_encode($summary, JSON_THROW_ON_ERROR));
        if (! $v['preview'] && ! hash_equals($v['preview_hash'], $hash)) {
            throw new InventoryException('Los precios o condiciones cambiaron. Revisa otra vez la operación.', 'ACCOUNT_PREVIEW_CHANGED', [], 409);
        }

        return ['preview_hash' => $hash, 'before' => $before, 'after' => $summary, 'target_uuid' => $target->uuid, 'affected' => [...array_column($v['sources'], 'uuid'), $target->uuid], 'notice' => 'Se conservan cliente, tarifa y modalidad del destino. Al mover o dividir, el envío permanece en origen; al unir cuentas se suman sus envíos. Los descuentos manuales se distribuyen por partida, con redondeo en centavos; las promociones se recalculan. Revisa las distribuciones mixtas antes de cobrar.'];
    }
}
