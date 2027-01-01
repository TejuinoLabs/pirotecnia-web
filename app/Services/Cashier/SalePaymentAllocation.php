<?php

namespace App\Services\Cashier;

use App\Services\Inventory\InventoryData as Data;

/** Money already received. This operation never contacts or charges a provider. */
final class SalePaymentAllocation
{
    public static function rules(): array
    {
        return [
            'cash_received_cents' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'transfer_received_cents' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'card_received_cents' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'transfer_reference' => ['nullable', 'string', 'max:255'],
            'card_reference' => ['nullable', 'string', 'max:150'],
            'card_payment_confirmed' => ['sometimes', 'boolean'],
        ];
    }

    public function receipt(array $input, int $total, int $verifiedElectronic = 0): array
    {
        $cash = (int) $input['cash_received_cents'];
        $bank = (int) $input['transfer_received_cents'];
        $card = (int) $input['card_received_cents'];
        Data::assert($card === 0 || (($input['card_payment_confirmed'] ?? false) && trim($input['card_reference'] ?? '') !== ''), 'Confirma el pago ya aprobado en la terminal externa e indica su referencia. No captures números de tarjeta.');
        $nonCash = $bank + $card + $verifiedElectronic;
        Data::assert($total >= 0 && $nonCash <= $total && $cash + $nonCash >= $total, 'Los pagos deben cubrir el total. Solo el efectivo puede generar cambio.', 'CASH_INSUFFICIENT');
        $appliedCash = $total - $nonCash;
        $methods = array_filter(['cash' => $appliedCash, 'transfer' => $bank, 'card' => $card, 'mercadopago' => $verifiedElectronic]);

        return ['method' => count($methods) > 1 ? 'mixed' : (array_key_first($methods) ?? 'cash'),
            'amount_cents' => $total, 'total_cents' => $total, 'cash_received_cents' => $cash,
            'transfer_received_cents' => $bank, 'card_cents' => $card, 'other_cents' => $verifiedElectronic,
            'transfer_reference' => $input['transfer_reference'] ?? null, 'card_reference' => $card > 0 ? trim($input['card_reference']) : null,
            'change_cents' => $cash + $nonCash - $total, 'payment_recorded' => true,
            'payment_breakdown' => ['cash_cents' => $appliedCash, 'transfer_cents' => $bank, 'card_cents' => $card, 'mercadopago_cents' => $verifiedElectronic]];
    }
}
