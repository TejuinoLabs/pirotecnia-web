<?php

namespace App\Services\Inventory;

use App\Models\User;

class InventoryAccess
{
    public function allows(User $user, string $permission, ?\App\Services\Authorization\AccessContext $context = null): bool
    {
        $auth = app(\App\Services\Authorization\AuthorizationService::class);
        if ($context !== null) {
            return $auth->allows($user, $permission, $context);
        }

        return $auth->allows($user, $permission) || app(\App\Services\Authorization\EventAccess::class)->inferred($user, $permission);
    }

    public const OPERATIONS = ['inventory.entries.record', 'inventory.quantities.change', 'inventory.loss.record', 'inventory.transfers.manage', 'inventory.kits.manage', 'inventory.identities.manage', 'inventory.import'];

    public function warehouseIds(User $user, string $permission = 'inventory.view'): array
    {
        $auth = app(\App\Services\Authorization\AuthorizationService::class);
        $query = \Illuminate\Support\Facades\DB::table('inventory_locations')->where('active', true);
        $selected = app(\App\Services\Authorization\NavigationContext::class)->key($user);
        if (str_starts_with($selected ?? '', 'warehouse:')) {
            $query->where('id', (int) substr($selected, 10));
        }
        if (str_starts_with($selected ?? '', 'event:')) {
            $event = \Illuminate\Support\Facades\DB::table('events')->find((int) substr($selected, 6));
            $location = $event?->inventory_location_id ?? \Illuminate\Support\Facades\DB::table('inventory_locations')->where('type', 'warehouse')->where('active', true)->min('id');
            $query->where('id', $location ?? 0);
        }
        if ($selected === 'personal' || str_starts_with($selected ?? '', 'commercial_account:')) {
            return [];
        }

        return $query->pluck('id')->filter(fn ($id) => $auth->allows($user, $permission, $auth->scoped($user) ? new \App\Services\Authorization\AccessContext('warehouse', (int) $id) : null))->map(fn ($id) => (int) $id)->all();
    }

    public function operation(User $user, string $permission, string $legacy, ?int $warehouse = null): bool
    {
        $auth = app(\App\Services\Authorization\AuthorizationService::class);
        if (! $auth->scoped($user)) {
            return $auth->allows($user, $legacy);
        }

        $selected = app(\App\Services\Authorization\NavigationContext::class)->key($user);
        if ($selected === 'personal' || str_starts_with($selected ?? '', 'commercial_account:')) {
            return false;
        }
        if (str_starts_with($selected ?? '', 'warehouse:') && $warehouse !== (int) substr($selected, 10)) {
            return false;
        }
        if (str_starts_with($selected ?? '', 'event:')) {
            $event = \Illuminate\Support\Facades\DB::table('events')->find((int) substr($selected, 6));
            $location = $event?->inventory_location_id ?? \Illuminate\Support\Facades\DB::table('inventory_locations')->where('type', 'warehouse')->where('active', true)->min('id');
            if (! $warehouse || $warehouse !== (int) $location) {
                return false;
            }
        }

        return $auth->allows($user, $permission, $warehouse ? new \App\Services\Authorization\AccessContext('warehouse', $warehouse) : null);
    }

    public function authorizeOperation(User $user, string $permission, string $legacy, ?int $warehouse = null): void
    {
        abort_unless($this->operation($user, $permission, $legacy, $warehouse), 403, 'Falta la facultad '.$permission.' en el almacén.');
    }

    public function allowsEvent(User $user, string $permission, int $event): bool
    {
        return app(\App\Services\Authorization\EventAccess::class)->allows($user, $permission, $event);
    }

    public function authorizeEvent(User $user, string $permission, int $event): void
    {
        abort_unless($this->allowsEvent($user, $permission, $event), 403, 'No tienes permiso para esta operación en el evento.');
    }

    public function authorize(User $user, string $permission, ?\App\Services\Authorization\AccessContext $context = null): void
    {
        abort_unless($this->allows($user, $permission, $context), 403, 'No tienes permiso para esta operación.');
    }
}
