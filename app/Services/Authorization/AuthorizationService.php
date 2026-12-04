<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AuthorizationService
{
    public function roles(User $user, bool $includeInactive = false)
    {
        return DB::table('roles')->when(! $includeInactive, fn ($q) => $q->where('active', true))->where(fn ($q) => $q->where('id', DB::table('users')->where('id', $user->id)->value('role_id'))->orWhereIn('id', DB::table('user_role')->where('user_id', $user->id)->select('role_id')))->orderBy('id')->get();
    }

    public function effective(User $user): array
    {
        // No persistent/in-memory permission cache: a revocation applies on the next request.
        if (! DB::table('users')->where('id', $user->id)->where('status', 'active')->exists()) {
            return [];
        }

        return $this->potential($user, false);
    }

    // Used only to prevent reactivating an inactive privileged account above the actor's faculties.
    public function potential(User $user, bool $includeInactiveRoles = true): array
    {
        $permissions = [];
        foreach ($this->roles($user, $includeInactiveRoles) as $role) {
            $permissions = array_merge($permissions, $role->permissions_configured ? DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all() : PermissionCatalog::defaults($role->name));
        }
        $permissions = array_merge($permissions, DB::table('inventory_permissions')->where('user_id', $user->id)->pluck('permission')->all());
        $denied = DB::table('user_permission_denials')->where('user_id', $user->id)->pluck('permission')->all();
        $result = array_values(array_intersect(array_diff(array_unique($permissions), $denied), array_keys(PermissionCatalog::all())));
        sort($result);

        return $result;
    }

    public function allows(User $user, string $permission): bool
    {
        return in_array($permission, $this->effective($user), true);
    }

    public function authorize(User $user, string $permission): void
    {
        abort_unless($this->allows($user, $permission), 403, 'No tienes permiso para esta operación.');
    }

    public function modules(User $user, ?array $permissions = null): array
    {
        $permissions ??= $this->effective($user);
        $result = [];
        foreach (config('authorization.navigation') as $entry) {
            if (! array_intersect($entry['permissions'], $permissions)) {
                continue;
            }
            $result[] = $entry;
        }
        if (DB::table('commercial_members')->where('user_id', $user->id)->where('active', true)->exists() && ! collect($result)->contains('id', 'commercial')) {
            $result[] = config('authorization.navigation.commercial');
        }

        return array_values($result);
    }

    public function contract(User $user): array
    {
        $permissions = $this->effective($user);
        $roles = $this->roles($user)->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'description' => $r->description])->all();
        $accounts = app(\App\Services\Commercial\CommercialAccess::class)->accounts($user)->orderBy('id')->get(['id', 'name', 'type'])->all();
        $result = ['roles' => $roles, 'permissions' => $permissions, 'modules' => $this->modules($user, $permissions), 'commercial_accounts' => $accounts];
        $result['revision'] = hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));

        return $result;
    }
}
