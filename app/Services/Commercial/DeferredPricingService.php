<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Valuation only: never changes inventory, receipts, payments or the company price matrix. */
class DeferredPricingService
{
    public function assign(User $actor, int $account, int $operation, array $input): array
    {
        Data::assert(DB::table('commercial_accounts')->where('id', $account)->value('consignment_model') !== 'hybrid', 'Asigna precios desde la cuenta de consignación del POS.');
        app(CommercialAccess::class)->authorize($actor, $account, 'prices');
        $data = Validator::make($input, [
            'request_id' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:5', 'max:500'], 'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.unit_price' => ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'commercial:valuation:'.$operation, $data, function () use ($actor, $account, $operation, $data) {
            app(CommercialAccess::class)->account($actor, $account, true);
            $op = DB::table('commercial_operations')->where('id', $operation)->where('account_id', $account)->lockForUpdate()->first();
            abort_unless($op, 404);
            Data::assert($op->type === 'delivery' && $op->mode === 'consignment' && $op->status === 'confirmed', 'Solo se valoran entregas confirmadas en consignación.');
            app(OperationService::class)->openDate($account, $op->business_date);
            app(SeasonService::class)->validate($account, $op->season_id, $op->business_date);
            Data::assert($op->pricing_revision === $data['revision'], 'La valoración cambió. Recarga antes de guardar.', 'PRICING_REVISION_CONFLICT');
            foreach ($data['items'] as $item) {
                $line = DB::table('commercial_lines')->where('id', $item['id'])->where('operation_id', $operation)->lockForUpdate()->first();
                abort_unless($line, 404);
                Data::assert($line->unit_price_cents === null, 'La partida ya tiene precio. Su corrección requiere revisión independiente.');
                $price = Fixed::parse($item['unit_price']);
                if ($price === 0) {
                    abort_unless(app(InventoryAccess::class)->allows($actor, 'sales.price.override') || app(InventoryAccess::class)->allows($actor, 'products.manage'), 403, 'El precio en cero requiere autorización.');
                }
                // The captured quantity is a physical presentation of this exact inventory identity.
                $amount = Fixed::line((int) $line->quantity_milli, $price);
                Data::update('commercial_lines', $line->id, ['unit_price_cents' => $price, 'amount_cents' => $amount]);
                app(AuditService::class)->record($actor->id, 'consignment_price_assigned', 'commercial_operation', $operation, ['line_id' => $line->id, 'previous_unit_price' => null, 'unit_price_cents' => $price, 'amount_cents' => $amount, 'reason' => $data['reason'], 'scope' => 'operation_only']);
            }
            $lines = DB::table('commercial_lines')->where('operation_id', $operation)->get();
            $pending = $lines->whereNull('unit_price_cents')->count();
            Data::update('commercial_operations', $operation, ['amount_cents' => (int) $lines->sum('amount_cents'), 'pricing_status' => $pending === 0 ? 'valued' : ($pending === $lines->count() ? 'pending' : 'partial'), 'pricing_revision' => $op->pricing_revision + 1]);

            return app(OperationService::class)->present(app(OperationService::class)->load($account, $operation, $actor));
        });
    }
}
