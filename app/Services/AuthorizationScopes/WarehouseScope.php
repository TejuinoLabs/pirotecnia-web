<?php

namespace App\Services\AuthorizationScopes;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Support\Facades\DB;

class WarehouseScope
{
    public function restricted(User $u, bool $includeNavigation = true): bool
    {
        $key = $includeNavigation ? app(\App\Services\Authorization\NavigationContext::class)->key($u) : null;
        if (str_starts_with($key ?? '', 'warehouse:') || str_starts_with($key ?? '', 'sale_location:')) {
            return true;
        }
        $roles = app(AuthorizationService::class)->roles($u)->pluck('name')->all();

        $restricted = in_array('warehouse_manager', $roles) && ! array_intersect($roles, ['root', 'admin', 'warehouse', 'supervisor', 'management', 'purchasing', 'sales']);
        if ($restricted && app(AuthorizationService::class)->scoped($u)) {
            return ! app(AuthorizationService::class)->allows($u, 'inventory.view');
        }

        return $restricted;
    }

    public function ids(User $u, bool $includeNavigation = true): array
    {
        $navigation = app(\App\Services\Authorization\NavigationContext::class);
        $key = $includeNavigation ? $navigation->key($u) : null;
        if (str_starts_with($key ?? '', 'warehouse:') || str_starts_with($key ?? '', 'sale_location:')) {
            return [$navigation->select($u, $key)['scope_id']];
        }
        if (app(AuthorizationService::class)->scoped($u)) {
            if (app(AuthorizationService::class)->allows($u, 'inventory.view')) {
                return DB::table('inventory_locations')->where('active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            return collect(app(\App\Services\Authorization\AssignmentResolver::class)->assignments($u))->filter(fn ($entry) => $entry['assignment']->scope_type === 'warehouse' && in_array('inventory.view', app(AuthorizationService::class)->filterPermissions($u, $entry['permissions']), true))->map(fn ($entry) => (int) $entry['assignment']->scope_id)->unique()->values()->all();
        }

        return DB::table('authorization_scopes')->where('user_id', $u->id)->where('kind', 'warehouse')->pluck('resource_id')->map(fn ($i) => (int) $i)->all();
    }

    public function assert(User $u, int $id): void
    {
        if ($this->restricted($u)) {
            abort_unless(in_array($id, $this->ids($u)), 404);
        }
    }

    public function location(User $u, ?int $id): ?int
    {
        if (! $this->restricted($u)) {
            return $id;
        }
        $id ??= $this->ids($u)[0] ?? null;
        abort_unless($id, 403, 'Asigna primero un almacén autorizado.');
        $this->assert($u, $id);

        return $id;
    }

    public function locations(User $u, $query)
    {
        return $query->when($this->restricted($u), fn ($q) => $q->whereIn('id', $this->ids($u)));
    }

    public function event(User $user, int $event): void
    {
        $selected = app(\App\Services\Authorization\NavigationContext::class)->key($user);
        if (str_starts_with($selected ?? '', 'event:')) {
            abort_unless((int) substr($selected, 6) === $event, 404);
        }
        if (app(AuthorizationService::class)->scoped($user)) {
            $access = app(\App\Services\Authorization\EventAccess::class);
            $visible = false;
            foreach (['events.view', 'events.preparation.view', 'events.view_assigned', 'events.supervise'] as $permission) {
                if ($access->allows($user, $permission, $event)) {
                    $visible = true;
                    break;
                }
            }
            abort_unless($visible, 404);
            if (str_starts_with($selected ?? '', 'warehouse:')) {
                $location = DB::table('events')->where('id', $event)->value('inventory_location_id');
                $location ??= DB::table('inventory_locations')->where('type', 'warehouse')->where('active', true)->min('id');
                abort_unless((int) $location === (int) substr($selected, 10), 404);
            }

            return;
        }

        if (! $this->restricted($user)) {
            return;
        }
        $ids = $this->ids($user);
        $target = DB::table('events')->where('id', $event)->first(['inventory_location_id']);
        abort_unless($target, 404);
        if ($target->inventory_location_id !== null) {
            $this->assert($user, (int) $target->inventory_location_id);

            return;
        }
        $held = DB::table('requirement_allocations as a')->join('event_requirements as r', 'r.id', '=', 'a.event_requirement_id')->where('r.event_id', $event)->whereIn('a.status', ['reserved', 'picked', 'dispatched', 'returned']);
        if ((clone $held)->whereIn('warehouse_location_id', $ids)->exists()) {
            return;
        }
        $default = (int) DB::table('inventory_locations')->where('active', true)->where('type', 'warehouse')->min('id');
        abort_unless(in_array($default, $ids, true), 404);
    }

    public function saleLocation(User $user, int $location): bool
    {
        return app(\App\Services\Cashier\PosAccess::class)->allows($user, 'sales.record_own') && app(\App\Services\Cashier\CashierService::class)->locations($user)->where('id', $location)->exists();
    }

    public function movement(int $actor, ?int $from, ?int $to): void
    {
        $u = User::findOrFail($actor);
        if (! $this->restricted($u)) {
            return;
        }
        foreach (array_filter([$from, $to]) as $id) {
            if (in_array(DB::table('inventory_locations')->where('id', $id)->value('type'), ['warehouse', 'stand'])) {
                $this->assert($u, (int) $id);
            }
        }
    }
}
