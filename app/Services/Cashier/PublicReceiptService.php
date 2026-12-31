<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** A temporary signed, read-only link to the recorded receipt, never to internal sale APIs. */
final class PublicReceiptService
{
    public function share(User $actor, array $input): array
    {
        $v = Validator::make($input, ['type' => 'required|in:sale,checkout,account', 'id' => 'required|string|max:40'])->validate();
        if ($v['type'] === 'account') {
            return $this->shareAccount($actor, $v['id']);
        }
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

    private function shareAccount(User $actor, string $uuid): array
    {
        Validator::make(['id' => $uuid], ['id' => ['required', 'uuid']])->validate();
        abort_unless(Schema::hasTable('pos_receipt_shares'), 503, 'La función de compartir cuentas pendientes requiere actualizar el panel.');

        return DB::transaction(function () use ($actor, $uuid) {
            $draft = app(PosAccountService::class)->get($actor, $uuid, 'view', true);
            $data = app(PosAccountService::class)->receipt($actor, $uuid);
            $receipt = $data['receipt'];
            $receipt['customer'] = $data['customer'];
            $snapshot = $this->projection($receipt, 'pending');
            $payment = app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->forDraft($draft->id);
            $snapshot['payment_received'] = $payment && $payment->status === 'approved' && (bool) $payment->verified_at;
            $id = (string) Str::uuid();
            $expires = now()->addDays(30);
            DB::table('pos_receipt_shares')->insert(['id' => $id, 'draft_id' => $draft->id, 'draft_revision' => $draft->revision, 'created_by' => $actor->id, 'snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);
            $reference = Crypt::encryptString(json_encode(['type' => 'account', 'id' => $id], JSON_THROW_ON_ERROR));
            app(\App\Services\Inventory\AuditService::class)->record($actor->id, 'pos_pending_receipt_shared', 'pos_draft', $draft->id, ['share_id' => $id, 'revision' => $draft->revision, 'expires_at' => $expires->toIso8601String()]);

            return ['url' => URL::temporarySignedRoute('pos.public-receipt', $expires, ['reference' => $reference]), 'expires_at' => $expires->toIso8601String(), 'folio' => $receipt['folio'], 'pending' => true, 'paid' => (bool) $snapshot['payment_received']];
        });
    }

    public function read(string $reference): array
    {
        try {
            $v = json_decode(Crypt::decryptString($reference), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(404);
        }
        if (($v['type'] ?? '') === 'account') {
            abort_unless(Schema::hasTable('pos_receipt_shares'), 404);
            $share = DB::table('pos_receipt_shares')->where('id', $v['id'])->where('expires_at', '>', now())->first();
            abort_unless($share, 404);
            $draft = DB::table('pos_drafts')->where('id', $share->draft_id)->first();
            abort_unless($draft, 404);
            $snapshot = json_decode(Crypt::decryptString($share->snapshot), true, flags: JSON_THROW_ON_ERROR);
            $snapshot['status'] = in_array($draft->status, ['cancelled', 'merged']) ? 'cancelled' : 'pending';
            $snapshot['source_notice'] = in_array($draft->status, ['confirmed', 'consigned']) ? 'La cuenta fue finalizada después de emitir esta copia. Solicita la nota definitiva de la operación.' : ((int) $draft->revision !== (int) $share->draft_revision ? 'La cuenta cambió después de compartir esta copia. Solicita una nota actualizada antes de pagar.' : (! empty($snapshot['payment_received']) ? 'El pago ya estaba confirmado al emitir esta copia. No realices un segundo pago; la venta aún debe finalizarse en el POS.' : 'Esta nota pendiente no acredita un pago ni confirma una venta.'));

            return $snapshot;
        }

        return $this->readRecorded($v);
    }

    /** The tracking capability grants only the receipt attached to this request. */
    public function forRequest(object $order): ?array
    {
        app(\App\Services\PublicCatalog\CustomerCatalogAccess::class)->assertViewer($order);
        $draft = $order->draft_id ? DB::table('pos_drafts')->where('id', $order->draft_id)->whereIn('status', ['confirmed', 'consigned'])->first() : null;
        if (! $draft) {
            return null;
        }
        $checkout = DB::table('pos_checkouts')->where('draft_id', $draft->id)->value('uuid');
        if ($checkout) {
            return $this->readRecorded(['type' => 'checkout', 'id' => $checkout]);
        }
        if (! $draft->sale_id || ! DB::table('cashier_receipts')->where('sale_id', $draft->sale_id)->exists()) {
            return null;
        }

        return $this->readRecorded(['type' => 'sale', 'id' => $draft->sale_id]);
    }

    private function readRecorded(array $v): array
    {
        if (($v['type'] ?? '') === 'sale') {
            $row = DB::table('cashier_receipts')->where('sale_id', $v['id'])->first();
            abort_unless($row, 404);
            $receipt = Data::json($row->receipt);
            $receipt = app(PosSaleReceivableService::class)->receipt((int) $v['id'], $receipt);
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

        return $this->projection($receipt, $status);
    }

    private function projection(array $receipt, ?string $status): array
    {
        // Explicit public projection: no internal notes, IDs, costs, authorizations or reconciliation records.
        return ['status' => $status, 'receipt' => array_intersect_key($receipt, array_flip(['total_weight_kg', 'folio', 'currency', 'date', 'received_at', 'amount_cents', 'cash_received_cents', 'transfer_received_cents', 'change_cents', 'method', 'discount_cents', 'totals_by_mode', 'delivery_value_cents', 'shipping_cents', 'other_cents', 'total_cents', 'payment_reference', 'payment_status', 'payment_breakdown', 'balance_due_cents', 'deferred_delivery_payment'])),
            'customer' => ['name' => $receipt['customer']['name'] ?? 'Público general'],
            'issuer' => array_replace(config('cashier_receipt.issuer'), $receipt['issuer'] ?? []),
            'lines' => array_map(fn ($l) => array_intersect_key((array) $l, array_flip(['product_name', 'presentation_label', 'unit', 'quantity', 'unit_price', 'subtotal', 'discount_cents'])), $receipt['items'] ?? [])];
    }
}
