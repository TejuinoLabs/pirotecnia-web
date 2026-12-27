<?php

namespace App\Services\Payments;

use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;
use Carbon\Carbon;

/** Verification of the authenticated order resource, never of a buyer return or webhook body. */
final class MercadoPagoOrderState
{
    public function verify(array $data, string $order, string $reference, int $amount, ?string $knownOrder = null, ?string $seller = null): array
    {
        Data::assert(($data['id'] ?? null) === $order && (! $knownOrder || $knownOrder === $order)
            && ($data['external_reference'] ?? null) === $reference && (string) ($data['user_id'] ?? '') === (string) ($seller ?? config('mercadopago.seller_id'))
            && ($data['currency'] ?? '') === 'MXN', 'El pago no corresponde a la orden, referencia o cuenta receptora.', 'MP_IDENTITY_MISMATCH');
        Data::assert(Fixed::parse((string) ($data['total_amount'] ?? '-1')) === $amount, 'El importe del proveedor no coincide con el pedido.', 'MP_AMOUNT_MISMATCH');
        Data::assert(isset($data['last_updated_date']), 'Falta la fecha de actualización del proveedor.', 'MP_TIMESTAMP_MISSING');
        $status = $data['status'] ?? 'unknown';
        $detail = $data['status_detail'] ?? '';
        $paid = Fixed::parse((string) ($data['total_paid_amount'] ?? '0'));
        $state = match (true) {
            in_array($status, ['charged_back', 'chargeback']) || ! empty($data['transactions']['chargebacks']) => 'charged_back',
            $status === 'processed' && $detail === 'accredited' && $paid === $amount => 'approved',
            $status === 'refunded' => 'refunded',
            $detail === 'partially_refunded' => 'partially_refunded',
            in_array($status, ['canceled', 'cancelled']) && $paid === 0 => 'cancelled',
            $status === 'expired' && $paid === 0 => 'expired',
            $paid > 0 => 'reconciliation_required',
            in_array($status, ['created', 'processing', 'action_required', 'failed']) => $status,
            default => 'unknown',
        };
        $payment = $data['transactions']['payments'][0] ?? [];

        return ['status' => $state, 'provider_status' => substr((string) $status, 0, 40), 'provider_status_detail' => substr((string) $detail, 0, 80),
            'provider_updated_at' => Carbon::parse($data['last_updated_date'])->utc(), 'provider_payment_id' => isset($payment['id']) ? substr((string) $payment['id'], 0, 80) : null];
    }

    public function verifyPoint(array $data, object $intent, ?string $queriedOrder = null): array
    {
        $account = app(PaymentProviderAccounts::class)->account($intent->provider_account_id);
        $terminal = \Illuminate\Support\Facades\DB::table('payment_terminals')->where('id', $intent->terminal_id)->firstOrFail();
        $payments = $data['transactions']['payments'] ?? [];
        Data::assert(($data['type'] ?? '') === 'point' && ($data['config']['point']['terminal_id'] ?? '') === $terminal->external_id && count($payments) === 1, 'La respuesta no corresponde a la terminal original.', 'MP_IDENTITY_MISMATCH');
        $payment = $payments[0];
        Data::assert(Fixed::parse((string) ($payment['amount'] ?? '-1')) === (int) $intent->amount_cents, 'El importe de la terminal no coincide.', 'MP_AMOUNT_MISMATCH');
        $originalStatus = $data['status'] ?? 'unknown';
        $originalDetail = $data['status_detail'] ?? '';
        $accredited = $originalStatus === 'processed' && in_array($originalDetail, ['processed', 'accredited'], true) && ($payment['status'] ?? '') === 'processed' && ($payment['status_detail'] ?? '') === 'accredited';
        $data['total_amount'] = $payment['amount'];
        $data['total_paid_amount'] = ($payment['status'] ?? '') === 'processed' && ($payment['status_detail'] ?? '') === 'accredited' ? $payment['amount'] : '0.00';
        if ($accredited) {
            $data['status_detail'] = 'accredited';
        }
        if ($originalStatus === 'at_terminal') {
            $data['status'] = 'processing';
        }
        $result = $this->verify($data, $queriedOrder ?? $intent->provider_order_id ?? '', $intent->external_reference, (int) $intent->amount_cents, $intent->provider_order_id, $account->external_user_id);
        $result['provider_status'] = substr((string) $originalStatus, 0, 40);
        $result['provider_status_detail'] = substr((string) $originalDetail, 0, 80);

        return $result;
    }
}
