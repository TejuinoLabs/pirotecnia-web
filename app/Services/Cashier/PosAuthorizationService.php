<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Reuses the saved cart; approvals are invalid after any commercial change. */
class PosAuthorizationService
{
    public const EXCEPTIONS = ['sales.price.override', 'sales.price.capture', 'sales.customer_type.change', 'sales.discounts.authorize', 'sales.bonus', 'sales.credit', 'sales.consignment', 'sales.stock.exception'];

    public function draft(): ?object
    {
        if (! request()->is('*cashier/drafts/*', '*cashier/accounts/*')) {
            return null;
        }
        $uuid = request()->route('uuid');

        return $uuid ? DB::table('pos_drafts')->where('uuid', $uuid)->first() : null;
    }

    public function fingerprint(object $draft): string
    {
        $content = [];
        foreach (['location_id', 'customer_id', 'client_type_id', 'season_id'] as $key) {
            $content[$key] = $draft->$key === null ? null : (int) $draft->$key;
        }
        foreach (['sale_mode', 'sale_date', 'client_name', 'client_address', 'client_phone', 'client_email', 'client_permit', 'promotion_code'] as $key) {
            $content[$key] = $draft->$key ?? null;
        }
        $content['discounts'] = \App\Services\Inventory\InventoryData::json($draft->discounts);
        $content['mode_amounts'] = \App\Services\Inventory\InventoryData::json($draft->mode_amounts);
        $content['items'] = DB::table('pos_draft_items')->where('draft_id', $draft->id)->orderBy('position')->orderBy('id')->get()->map(function ($line) {
            $item = [];
            foreach (['line_uuid', 'product_id', 'presentation_id', 'price_tier', 'price_state', 'commercial_mode', 'captured_name', 'display_name', 'notes'] as $key) {
                $item[$key] = $line->$key;
            }
            foreach (['unit_price', 'reference_price'] as $key) {
                $item[$key] = $line->$key === null ? null : Fixed::money(Fixed::parse((string) $line->$key));
            }
            $item['quantity'] = Fixed::quantity(Fixed::parse((string) $line->quantity, 3));
            $item['unit_weight_kg'] = $line->unit_weight_kg === null ? null : Fixed::quantity(Fixed::parse((string) $line->unit_weight_kg, 3));

            return $item;
        })->all();

        return hash('sha256', json_encode([$draft->id, $content], JSON_THROW_ON_ERROR));
    }

    public function approval(User $user, object $draft, string $permission): ?object
    {
        if ((! empty($draft->is_account) ? ! app(PosAccountAccess::class)->allows($user, $draft, 'checkout') : (int) $draft->owner_id !== $user->id) || ! $draft->location_id) {
            return null;
        }
        $rows = DB::table('pos_authorizations')->where('draft_id', $draft->id)->where('permission', $permission)->where('fingerprint', $this->fingerprint($draft))->where('status', 'approved')->get();
        foreach ($rows as $row) {
            if ((int) $row->requested_by !== $user->id || (int) $row->reviewed_by === $user->id) {
                continue;
            }
            $reviewer = User::find($row->reviewed_by);
            if ($reviewer && app(PosAccess::class)->at($reviewer, $permission, $draft->location_id, json_decode($row->limits, true))) {
                return $row;
            }
        }

        return null;
    }

    public function approved(User $user, object $draft, string $permission): bool
    {
        return $this->approval($user, $draft, $permission) !== null;
    }

    public function discountAuthorizer(User $user): int
    {
        if (! app(PosAccess::class)->scoped($user)) {
            return $user->id;
        }
        $draft = $this->draft();

        return $draft ? (int) ($this->approval($user, $draft, 'sales.discounts.authorize')->reviewed_by ?? $user->id) : $user->id;
    }

    public function allowed(User $user, object $draft, string $permission): bool
    {
        return $draft->location_id && (app(PosAccess::class)->at($user, $permission, $draft->location_id) || $this->approved($user, $draft, $permission));
    }

    public function discountLimits(array $summary): array
    {
        $gross = (int) $summary['gross_cents'];
        $discount = (int) $summary['discount_cents'];

        return ['discount_cents' => $discount, 'discount_bps' => $gross > 0 ? $this->basisPoints($gross, $discount) : 0];
    }

    private function basisPoints(int $gross, int $discount): int
    {
        $lo = 0;
        $hi = 10000;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if (PosDiscountService::proportion($gross, $mid, 10000) >= $discount) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }

        return $lo;
    }

    public function requirements(User $user, object $draft, array $items, array $summary): array
    {
        if (! app(PosAccess::class)->scoped($user) || ! $draft->location_id) {
            return [];
        }
        $needs = [];
        $need = function (string $permission, string $label, array $limits = []) use (&$needs, $draft, $user) {
            if (! $this->allowed($user, $draft, $permission)) {
                $needs[$permission] = ['permission' => $permission, 'label' => $label, 'limits' => $limits];
            }
        };
        foreach ($items as $line) {
            if ($line['unit_price'] !== null && ($line['catalog_price'] === null || Fixed::parse($line['unit_price']) !== Fixed::parse($line['catalog_price']))) {
                $need($line['catalog_price'] === null ? 'sales.price.capture' : 'sales.price.override', 'Autorizar precio de la venta');
            }
            if ($line['unit_price'] !== null && Fixed::parse($line['unit_price']) === 0) {
                $need('sales.price.override', 'Autorizar precio explícito en cero');
                $need('sales.bonus', 'Autorizar bonificación');
            }
            $option = $line['product']['price_options'][0] ?? [];
            if (($option['tracks_inventory'] ?? false) && ($option['available_units'] ?? 0) < (float) $line['quantity'] * (float) ($option['units'] ?? 1)) {
                $need('sales.stock.exception', 'Autorizar excepción por existencia digital');
            }
        }
        $amounts = \App\Services\Inventory\InventoryData::json($draft->mode_amounts);
        if ($draft->sale_mode === 'credit' || ($draft->sale_mode === 'mixed' && Fixed::parse((string) ($amounts['credit'] ?? '0')) > 0)) {
            $need('sales.credit', 'Autorizar crédito');
        }
        if ($draft->sale_mode === 'consignment' || ($draft->sale_mode === 'mixed' && Fixed::parse((string) ($amounts['consignment'] ?? '0')) > 0)) {
            $need('sales.consignment', 'Autorizar consignación');
        }
        if (! $draft->customer_id && $draft->client_type_id && (int) $draft->client_type_id !== (int) app(PosPriceService::class)->defaultClientTypeId()) {
            $need('sales.customer_type.change', 'Autorizar tipo comercial para la venta');
        }
        if ($summary['discount_cents'] && ! $this->canDiscount($user, $draft, $summary)) {
            $needs['sales.discounts.authorize'] = ['permission' => 'sales.discounts.authorize', 'label' => 'Autorizar descuento fuera de límite', 'limits' => $this->discountLimits($summary)];
        }
        $rules = \App\Services\Inventory\InventoryData::json($draft->discounts);
        if (str_contains(json_encode($rules), 'bonus')) {
            $need('sales.bonus', 'Autorizar bonificación');
        }

        return array_values($needs);
    }

    public function canDiscount(User $user, object $draft, array $summary): bool
    {
        if (! $summary['discount_cents']) {
            return true;
        }

        return $draft->location_id && (app(PosAccess::class)->limited($user, 'sales.discounts.apply', $draft->location_id, $this->discountLimits($summary)) || $this->approved($user, $draft, 'sales.discounts.authorize'));
    }

    public function request(User $user, string $uuid, array $input): array
    {
        $data = Validator::make($input, ['uuid' => 'required|uuid', 'permission' => ['required', \Illuminate\Validation\Rule::in(self::EXCEPTIONS)], 'reason' => 'required|string|min:5|max:2000'])->validate();

        app(PosDraftService::class)->show($user, $uuid); // Preserve the existing device/owner boundary.

        return DB::transaction(function () use ($user, $uuid, $data) {
            $draft = DB::table('pos_drafts')->where('uuid', $uuid)->lockForUpdate()->first();
            if ($draft && ! empty($draft->is_account)) app(PosAccountAccess::class)->authorize($user, $draft, 'checkout');
            else abort_unless($draft && (int) $draft->owner_id === (int) $user->id, 404);
            abort_unless($draft && $draft->location_id && in_array($draft->status, ['open', 'suspended']), 404);
            abort_unless(app(PosAccess::class)->at($user, 'sales.record_own', $draft->location_id), 403);
            if ($data['permission'] === 'sales.discounts.authorize') {
                abort_unless(app(PosAccess::class)->at($user, 'sales.discounts.request', $draft->location_id), 403);
            }
            $view = app(PosDraftPresenter::class)->present($user, $draft);
            $requirement = collect($view['required_authorizations'])->firstWhere('permission', $data['permission']);
            abort_unless($requirement, 422, 'Esta venta no requiere esa autorización.');
            $fingerprint = $this->fingerprint($draft);
            $old = DB::table('pos_authorizations')->where('uuid', $data['uuid'])->first();
            if ($old) {
                abort_unless($old->requested_by === $user->id && $old->draft_id === $draft->id && $old->fingerprint === $fingerprint && $old->permission === $data['permission'] && $old->reason === $data['reason'], 409);

                return (array) $old;
            }
            $id = DB::table('pos_authorizations')->insertGetId(['uuid' => $data['uuid'], 'draft_id' => $draft->id, 'location_id' => $draft->location_id, 'requested_by' => $user->id, 'permission' => $data['permission'], 'fingerprint' => $fingerprint, 'limits' => json_encode($requirement['limits']), 'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($user->id, 'pos_authorization_requested', 'pos_draft', $draft->id, ['authorization_id' => $id, 'permission' => $data['permission'], 'reason' => $data['reason'], 'location_id' => $draft->location_id]);

            return (array) DB::table('pos_authorizations')->find($id);
        }, 3);
    }

    public function pending(User $user): array
    {
        return DB::table('pos_authorizations')->where('status', 'pending')->where('requested_by', '!=', $user->id)->orderBy('id')->limit(200)->get()->filter(fn ($r) => app(PosAccess::class)->at($user, $r->permission, $r->location_id, json_decode($r->limits, true)))->values()->map(fn ($r) => (array) $r + ['label' => match ($r->permission) {
            'sales.price.override' => 'Precio de venta', 'sales.price.capture' => 'Precio faltante', 'sales.customer_type.change' => 'Tipo comercial', 'sales.discounts.authorize' => 'Descuento fuera de límite', 'sales.bonus' => 'Bonificación', 'sales.credit' => 'Venta a crédito', 'sales.consignment' => 'Consignación', 'sales.stock.exception' => 'Excepción por existencia digital', default => 'Autorización de venta'
        }])->all();
    }

    public function decide(User $user, int $id, array $input): array
    {
        $data = Validator::make($input, ['decision' => 'required|in:approve,reject', 'reason' => 'required|string|min:5|max:2000'])->validate();
        $hint = DB::table('pos_authorizations')->find($id);
        abort_unless($hint, 404);

        return DB::transaction(function () use ($user, $id, $data, $hint) {
            $draft = DB::table('pos_drafts')->where('id', $hint->draft_id)->lockForUpdate()->first();
            $row = DB::table('pos_authorizations')->where('id', $id)->lockForUpdate()->first();
            abort_if($row->requested_by === $user->id || $draft->owner_id === $user->id, 403, 'Se requiere otra persona autorizada.');
            abort_unless(app(PosAccess::class)->at($user, $row->permission, $row->location_id, json_decode($row->limits, true)), 403);
            abort_unless(in_array($draft->status, ['open', 'suspended']) && hash_equals($row->fingerprint, $this->fingerprint($draft)), 409, 'La venta cambió. Solicita nuevamente la autorización.');
            if ($row->status !== 'pending') {
                abort_unless($row->reviewed_by === $user->id && $row->status === ($data['decision'] === 'approve' ? 'approved' : 'rejected'), 409);

                return (array) $row;
            }
            DB::table('pos_authorizations')->where('id', $id)->update(['status' => $data['decision'] === 'approve' ? 'approved' : 'rejected', 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'decision_reason' => $data['reason'], 'updated_at' => now()]);
            app(AuditService::class)->record($user->id, 'pos_authorization_reviewed', 'pos_draft', $draft->id, ['authorization_id' => $id, 'decision' => $data['decision'], 'reason' => $data['reason'], 'location_id' => $row->location_id]);

            return (array) DB::table('pos_authorizations')->find($id);
        }, 3);
    }
}
