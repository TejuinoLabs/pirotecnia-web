<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AdjustmentRequestService
{
    public function visible(User $actor)
    {
        $access = app(InventoryAccess::class);
        abort_unless($access->allows($actor, 'inventory.adjustments.request') || $access->allows($actor, 'inventory.adjustments.approve'), 403);

        return DB::table('inventory_adjustment_requests')->when(app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($actor), fn ($q) => $q->whereIn('location_id', app(\App\Services\AuthorizationScopes\WarehouseScope::class)->ids($actor)))->when(! $access->allows($actor, 'inventory.adjustments.approve'), fn ($q) => $q->where('requested_by', $actor->id));
    }

    public function create(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.adjustments.request');
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'product_id' => ['required', 'integer', 'exists:products,id'], 'location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'quantity' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'], 'expected_quantity' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'], 'purpose' => ['required', 'in:initial,correction'], 'notes' => ['required', 'string', 'min:5', 'max:2000']])->validate();
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, (int) $data['location_id']);
        foreach (['quantity', 'expected_quantity'] as $field) {
            $data[$field] = number_format((float) $data[$field], 3, '.', '');
        }
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return app(InventoryTransaction::class)->run(function () use ($actor, $data, $fingerprint) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $old = DB::table('inventory_adjustment_requests')->where('requested_by', $actor->id)->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($old) {
                InventoryData::assert($old->fingerprint === $fingerprint, 'La solicitud ya contiene otro conteo.', 'IDEMPOTENCY_KEY_CONFLICT');

                return $this->present($old);
            }
            $product = Product::findOrFail($data['product_id']);
            InventoryData::assert($product->active && $product->tracks_inventory && ! $product->tracks_individual_assets, 'El artículo no admite un ajuste por conteo sin identificación individual.');
            app(InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $data['location_id']));
            $id = InventoryData::insert('inventory_adjustment_requests', $data + ['fingerprint' => $fingerprint, 'requested_by' => $actor->id]);
            app(AuditService::class)->record($actor->id, 'inventory_adjustment_requested', 'inventory_adjustment_request', $id, $data);

            return $this->present(InventoryData::get('inventory_adjustment_requests', $id));
        }, 3);
    }

    public function decide(User $actor, int $id, string $decision, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.adjustments.approve');
        $data = Validator::make($input, ['version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:2000']])->validate();
        InventoryData::assert(in_array($decision, ['approve', 'reject']), 'Decisión inválida.');

        return app(InventoryTransaction::class)->run(function () use ($actor, $id, $decision, $data) {
            $request = $this->visible($actor)->where('id', $id)->lockForUpdate()->first();
            abort_unless($request, 404);
            InventoryData::assert($request->requested_by !== $actor->id, 'Otra persona debe revisar tu solicitud, aunque tengas varios roles.', 'INDEPENDENT_REVIEW_REQUIRED');
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, (int) $request->location_id);
            $status = $decision === 'approve' ? 'approved' : 'rejected';
            if ($request->status === $status) {
                return $this->present($request);
            }
            InventoryData::assert($request->status === 'pending' && $request->version === $data['version'], 'La solicitud cambió o ya fue revisada.', 'ADJUSTMENT_REQUEST_CONFLICT');
            $result = null;
            if ($decision === 'approve') {
                $result = app(InventoryMovementService::class)->count(['product_id' => $request->product_id, 'location_id' => $request->location_id, 'quantity' => $request->quantity, 'expected_quantity' => $request->expected_quantity, 'purpose' => $request->purpose, 'notes' => $request->notes.' | Revisión: '.$data['reason']], $actor->id);
            }
            InventoryData::update('inventory_adjustment_requests', $id, ['status' => $status, 'version' => $request->version + 1, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'reason' => $data['reason'], 'result' => $result]);
            app(AuditService::class)->record($actor->id, 'inventory_adjustment_'.$status, 'inventory_adjustment_request', $id, ['reason' => $data['reason'], 'result' => $result], (array) $request);

            return $this->present(InventoryData::get('inventory_adjustment_requests', $id));
        }, 3);
    }

    public function present(object $request): array
    {
        $data = (array) $request;
        unset($data['fingerprint']);
        $data['result'] = $request->result ? InventoryData::json($request->result) : null;

        return $data;
    }
}
