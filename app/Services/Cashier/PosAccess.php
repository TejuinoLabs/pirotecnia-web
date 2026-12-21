<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Authorization\AccessContext;
use App\Services\Authorization\AssignmentResolver;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Support\Facades\DB;

/** POS-only adapter; a complete grant must cover action, branch and all limits. */
class PosAccess
{
    private const DISCOVERY = ['sales.record_own', 'sales.view_own', 'sales.view', 'prices.view', 'sales.cancel.approve', 'sales.customers.create', 'sales.discounts.request', 'finance.cash.view', 'sales.registers.manage'];

    public function scoped(User $user): bool
    {
        return app(AuthorizationService::class)->scoped($user);
    }

    public function internal(User $user): bool
    {
        $key = app(\App\Services\Authorization\NavigationContext::class)->key($user);

        return $key !== 'personal' && ! str_starts_with($key ?? '', 'commercial_account:');
    }

    public function at(User $user, string $permission, int $location, array $limits = []): bool
    {
        $selected = app(\App\Services\Authorization\NavigationContext::class)->key($user);
        if (str_starts_with($selected ?? '', 'sale_location:') && (int) substr($selected, 14) !== $location) {
            return false;
        }
        if (! $this->internal($user) || ! DB::table('inventory_locations')->where('id', $location)->where('active', true)->whereIn('type', ['warehouse', 'stand'])->exists()) {
            return false;
        }

        return app(AuthorizationService::class)->allows($user, $permission, $this->scoped($user) ? new AccessContext('sale_location', $location, $limits) : null);
    }

    public function location(): ?int
    {
        $r = request();
        if ($r->attributes->has('pos_location')) {
            return (int) $r->attributes->get('pos_location');
        }
        $uuid = $r->route('uuid');
        if ($uuid && ($r->is('*cashier/drafts/*') || $r->is('*cashier/accounts/*'))) {
            return DB::table('pos_drafts')->where('uuid', $uuid)->value('location_id');
        }
        if ($uuid && $r->is('*cashier/checkouts/*')) {
            return DB::table('pos_checkouts')->where('uuid', $uuid)->value('location_id');
        }
        if ($r->route('id') && $r->is('*sales/*')) {
            return DB::table('sales')->where('id', $r->route('id'))->value('warehouse_location_id');
        }
        if ($sale = $r->route('sale')) {
            return DB::table('sales')->where('id', $sale)->value('warehouse_location_id');
        }
        if ($id = $r->route('cancellation')) {
            return DB::table('sale_cancellation_requests as r')->join('sales as s', 's.id', '=', 'r.sale_id')->where('r.id', $id)->value('s.warehouse_location_id');
        }
        $value = $r->input('warehouse_location_id', $r->input('location_id'));

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    public function allows(User $user, string $permission): bool
    {
        if (! $this->internal($user)) {
            return false;
        }
        $auth = app(AuthorizationService::class);
        if (! $this->scoped($user)) {
            return app(\App\Services\Inventory\InventoryAccess::class)->allows($user, $permission);
        }
        // Global catalog/identity edits must never be inferred from a branch grant.
        if (! str_starts_with($permission, 'sales.') && $permission !== 'prices.view' && ! str_starts_with($permission, 'finance.')) {
            return $auth->allows($user, $permission);
        }
        if ($location = $this->location()) {
            if ($this->at($user, $permission, $location)) {
                return true;
            }
            if (in_array($permission, PosAuthorizationService::EXCEPTIONS, true)) {
                $draft = app(PosAuthorizationService::class)->draft();

                return $draft && (int) $draft->location_id === $location && app(PosAuthorizationService::class)->approved($user, $draft, $permission);
            }

            return false;
        }
        if ($auth->allows($user, $permission)) {
            return true;
        }

        return in_array($permission, self::DISCOVERY, true) && $this->ids($user, $permission) !== [];
    }

    public function authorize(User $user, string $permission): void
    {
        abort_unless($this->allows($user, $permission), 403, 'Falta la facultad '.$permission.' en esta sucursal.');
    }

    public function ids(User $user, string $permission): array
    {
        $ids = DB::table('inventory_locations')->where('active', true)->whereIn('type', ['warehouse', 'stand'])->pluck('id');

        return $ids->filter(fn ($id) => $this->at($user, $permission, (int) $id))->map(fn ($id) => (int) $id)->all();
    }

    public function limited(User $user, string $permission, int $location, array $limits): bool
    {
        if (! $this->scoped($user) || ! DB::table('users')->where('id', $user->id)->where('status', 'active')->exists()) {
            return false;
        }
        $auth = app(AuthorizationService::class);
        foreach (app(AssignmentResolver::class)->assignments($user) as $entry) {
            $grant = $entry['assignment'];
            if (in_array($permission, $auth->filterPermissions($user, $entry['permissions']), true)
                && json_decode($grant->limits ?? '{}', true)
                && (new AccessContext('sale_location', $location, $limits))->coveredBy($grant)) {
                return $this->internal($user);
            }
        }

        return false;
    }
}
