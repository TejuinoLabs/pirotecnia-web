<?php

namespace App\Services\PublicCatalog;

use App\Models\User;
use App\Services\Cashier\PosAccess;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** A verified deposit is an advance against one order, not another sale. */
final class RequestTransferPayment
{
    public function approve(User $actor, int $id, array $input): array
    {
        app(PosAccess::class)->authorize($actor, 'sales.payment.approve');
        abort_unless(Schema::hasColumn('public_request_payments', 'provider'), 503, 'Actualiza la migración de pagos antes de aprobar transferencias.');
        $v = Validator::make($input, ['request_id' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:0'], 'amount' => ['required', 'string', 'regex:/^[0-9]{1,9}(?:\.[0-9]{1,2})?$/D'], 'reference' => ['required', 'string', 'min:3', 'max:150'], 'verified' => ['required', 'accepted']])->validate();

        return DB::transaction(function () use ($actor, $id, $v) {
            $r = DB::table('public_catalog_requests')->where('id', $id)->lockForUpdate()->firstOrFail();
            $customer = json_decode(Crypt::decryptString($r->customer), true, flags: JSON_THROW_ON_ERROR);
            Data::assert(($customer['payment_method'] ?? 'cash') === 'transfer', 'La solicitud no eligió transferencia.');
            $old = app(MercadoPagoCheckout::class)->payment($id);
            if ($old) {
                Data::assert(($old->provider ?? 'mercadopago') === 'transfer' && $old->uuid === $v['request_id'] && (int) $old->approved_by === $actor->id && $old->status === 'approved' && $old->verified_at && (int) $old->amount_cents === Fixed::parse($v['amount']) && $old->transfer_reference === $v['reference'], 'Este pedido ya tiene un pago registrado; recarga y revisa su estado.');

                return app(PublicCatalogService::class)->detail($actor, $id);
            }
            Data::assert((int) $r->revision === $v['revision'], 'La solicitud cambió. Recarga antes de aprobar el pago.');
            Data::assert(! in_array($r->status, ['cancelled', 'rejected', 'completed']), 'La solicitud ya está cerrada.');
            if ($r->draft_id) {
                $draft = DB::table('pos_drafts')->where('id', $r->draft_id)->lockForUpdate()->firstOrFail();
                Data::assert(! in_array($draft->status, ['confirmed', 'consigned', 'cancelled', 'merged', 'payment_pending']), 'La venta ya se cobró o se encuentra en proceso de cobro.');
            }
            $snapshot = app(MercadoPagoCheckout::class)->snapshot($r);
            $amount = Fixed::parse($v['amount']);
            Data::assert($amount === $snapshot['amount_cents'], 'El importe recibido debe coincidir con el total del pedido, incluido el envío.');
            if (isset($draft)) {
                $projection = app(\App\Services\Cashier\PosDraftPresenter::class)->present($actor, $draft);
                Data::assert($projection['pending_prices'] === 0 && $projection['totals']['known_total_cents'] === $amount && $draft->sale_mode === 'cash', 'El carrito cambió; concilia productos, precios y envío antes de aprobar la transferencia.');
            }
            DB::table('public_request_payments')->insert(['request_id' => $id, 'uuid' => $v['request_id'], 'provider' => 'transfer', 'status' => 'approved', 'amount_cents' => $amount, 'currency' => 'MXN', 'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)), 'provider_request' => Crypt::encryptString('{}'), 'approved_by' => $actor->id, 'transfer_reference' => $v['reference'], 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            Data::update('public_catalog_requests', $id, ['revision' => $r->revision + 1]);
            app(\App\Services\Inventory\AuditService::class)->record($actor->id, 'public_request_transfer_approved', 'public_catalog_request', $id, ['payment_uuid' => $v['request_id'], 'amount_cents' => $amount]);

            return app(PublicCatalogService::class)->detail($actor, $id);
        });
    }
}
