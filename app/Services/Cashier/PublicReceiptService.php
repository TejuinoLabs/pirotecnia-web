<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;

/** A temporary signed, read-only link to the recorded receipt, never to internal sale APIs. */
final class PublicReceiptService
{
    public function share(User $actor, array $input): array
    {
        $v = Validator::make($input, ['type' => 'required|in:sale,checkout', 'id' => 'required|string|max:40'])->validate();
        if ($v['type'] === 'sale') {
            Data::assert(ctype_digit($v['id']), 'La venta no es válida.');
            $data = app(CashierService::class)->show($actor, (int) $v['id']);
        } else {
            $data = app(PosCheckoutService::class)->show($actor, $v['id']);
        }
        $reference = Crypt::encryptString(json_encode($v, JSON_THROW_ON_ERROR));
        $expires = now()->addDays(30);
        app(\App\Services\Inventory\AuditService::class)->record($actor->id, 'pos_receipt_shared', $v['type'] === 'sale' ? 'sale' : 'pos_checkout', $v['type'] === 'sale' ? (int) $v['id'] : (int) DB::table('pos_checkouts')->where('uuid', $v['id'])->value('id'), ['expires_at' => $expires->toIso8601String()]);

        return ['url' => URL::temporarySignedRoute('pos.public-receipt', $expires, ['reference' => $reference]), 'expires_at' => $expires->toIso8601String(), 'folio' => $data['receipt']['folio']];
    }

    public function read(string $reference): array
    {
        try {
            $v = json_decode(Crypt::decryptString($reference), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(404);
        }
        if (($v['type'] ?? '') === 'sale') {
            $row = DB::table('cashier_receipts')->where('sale_id', $v['id'])->first();
            abort_unless($row, 404);
            $receipt = Data::json($row->receipt);
            $status = DB::table('sales')->where('id', $v['id'])->value('status');
        } elseif (($v['type'] ?? '') === 'checkout') {
            $row = DB::table('pos_checkouts')->where('uuid', $v['id'])->first();
            abort_unless($row, 404);
            $receipt = json_decode(Crypt::decryptString($row->receipt), true, flags: JSON_THROW_ON_ERROR);
            $status = DB::table('pos_drafts')->where('id', $row->draft_id)->value('status');
            if ($row->cash_sale_id && DB::table('sales')->where('id', $row->cash_sale_id)->value('status') === 'cancelled') {
                $status = 'cancelled';
            }
        } else {
            abort(404);
        }

        // Explicit public projection: no internal notes, IDs, costs, authorizations or reconciliation records.
        return ['status' => $status, 'receipt' => array_intersect_key($receipt, array_flip(['folio', 'currency', 'date', 'received_at', 'amount_cents', 'cash_received_cents', 'transfer_received_cents', 'change_cents', 'method', 'discount_cents', 'totals_by_mode', 'delivery_value_cents', 'shipping_cents', 'other_cents', 'total_cents'])),
            'customer' => ['name' => $receipt['customer']['name'] ?? 'Público general'],
            'issuer' => array_replace(config('cashier_receipt.issuer'), $receipt['issuer'] ?? []),
            'lines' => array_map(fn ($l) => array_intersect_key((array) $l, array_flip(['product_name', 'presentation_label', 'unit', 'quantity', 'unit_price', 'subtotal', 'discount_cents'])), $receipt['items'] ?? [])];
    }
}
