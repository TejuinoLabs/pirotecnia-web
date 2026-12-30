<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Cashier\PosDraftPresenter;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;

final class PosPaymentSnapshot
{
    public function capture(User $actor, object $draft, bool $starting = false): array
    {
        $projection = app(PosDraftPresenter::class)->present($actor, $draft);
        if ($starting) {
            Data::assert($projection['can_confirm'] && $draft->sale_mode === 'cash' && empty($draft->consignment_season_id), implode(' ', $projection['blockers']) ?: 'El QR requiere una venta de contado lista para cobrar.');
        }
        $items = array_map(fn ($line) => [
            'line_uuid' => $line['line_uuid'], 'product_id' => (int) $line['product_id'], 'presentation_id' => $line['presentation_id'],
            'price_tier' => $line['price_tier'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'],
            'name' => $line['display_name'], 'presentation' => $line['presentation_label'],
            'net_cents' => (int) $projection['discount_summary']['net_lines'][$line['line_uuid']],
        ], $projection['items']);
        Data::assert(count($items) && ! $projection['pending_prices'], 'Completa productos y precios antes de cobrar con QR.');
        $total = (int) $projection['totals']['known_total_cents'];
        Data::assert($total > 0, 'El importe debe ser mayor que cero.');

        return [...(($draft->total_weight_kg ?? null) !== null ? ['total_weight_kg' => Fixed::quantity(Fixed::parse((string) $draft->total_weight_kg, 3))] : []), 'version' => 1, 'draft_uuid' => $draft->uuid, 'location_id' => (int) $draft->location_id, 'owner_id' => (int) $draft->owner_id,
            'customer_id' => $draft->customer_id, 'client_name' => $draft->client_name, 'client_phone' => $draft->client_phone, 'client_address' => $draft->client_address, 'client_permit' => $draft->client_permit, 'client_type_id' => $draft->client_type_id, 'sale_mode' => $draft->sale_mode,
            'discounts' => Data::json($draft->discounts), 'promotion_code' => $draft->promotion_code ?? null,
            'items' => $items, 'shipping_cents' => (int) ($draft->shipping_cents ?? 0), 'total_cents' => $total];
    }

    public function hash(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    public function items(array $snapshot, string $reference, int $electronic): array
    {
        if ($electronic !== $snapshot['total_cents']) {
            return [['title' => mb_substr('Pago parcial '.$reference.' · '.implode(', ', array_column($snapshot['items'], 'name')), 0, 250), 'quantity' => 1, 'unit_price' => Fixed::money($electronic)]];
        }
        $items = [];
        foreach ($snapshot['items'] as $line) {
            if ($line['net_cents'] > 0) {
                $items[] = ['title' => mb_substr($line['quantity'].' '.$line['presentation'].' '.$line['name'], 0, 250), 'quantity' => 1, 'unit_price' => Fixed::money($line['net_cents'])];
            }
        }
        if ($snapshot['shipping_cents']) {
            $items[] = ['title' => 'Servicio de envío', 'quantity' => 1, 'unit_price' => Fixed::money($snapshot['shipping_cents'])];
        }

        return $items;
    }
}
