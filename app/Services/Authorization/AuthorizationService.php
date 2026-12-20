<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AuthorizationService
{
    public function scoped(User $user): bool
    {
        return (int) (DB::table('users')->where('id', $user->id)->first()->authorization_version ?? 1) === 2;
    }

    public function roles(User $user, bool $includeInactive = false)
    {
        if ($this->scoped($user)) {
            $ids = collect(app(AssignmentResolver::class)->assignments($user, $includeInactive))->where('kind', 'role')->map(fn ($entry) => $entry['assignment']->role_id);

            return DB::table('roles')->whereIn('id', $ids)->get();
        }

        return $this->legacyRoles($user, $includeInactive);
    }

    private function legacyRoles(User $user, bool $includeInactive)
    {
        return DB::table('roles')->when(! $includeInactive, fn ($q) => $q->where('active', true))->where(fn ($q) => $q->whereIn('id', DB::table('users')->where('id', $user->id)->select('role_id'))->orWhereIn('id', DB::table('user_role')->where('user_id', $user->id)->select('role_id')))->orderBy('id')->get();
    }

    public function effective(User $user): array
    {
        // No persistent/in-memory permission cache: a revocation applies on the next request.
        $identity = DB::table('users')->where('id', $user->id)->first();
        if (! $identity || $identity->status !== 'active') {
            return [];
        }

        if ((int) ($identity->authorization_version ?? 1) === 2) {
            $permissions = [];
            foreach (app(AssignmentResolver::class)->assignments($user) as $entry) {
                if ((new AccessContext)->coveredBy($entry['assignment'])) {
                    $permissions = array_merge($permissions, $entry['permissions']);
                }
            }

            return $this->filterPermissions($user, $permissions);
        }

        return $this->legacyPermissions($user, false);
    }

    // Used only to prevent reactivating an inactive privileged account above the actor's faculties.
    public function potential(User $user, bool $includeInactiveRoles = true): array
    {
        if ($this->scoped($user)) {
            return $this->filterPermissions($user, array_merge([], ...array_column(app(AssignmentResolver::class)->assignments($user, $includeInactiveRoles), 'permissions')));
        }

        return $this->legacyPermissions($user, $includeInactiveRoles);
    }

    private function legacyPermissions(User $user, bool $includeInactiveRoles): array
    {
        $permissions = [];
        foreach ($this->legacyRoles($user, $includeInactiveRoles) as $role) {
            $permissions = array_merge($permissions, $role->permissions_configured ? DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all() : PermissionCatalog::defaults($role->name));
        }
        $permissions = array_merge($permissions, DB::table('inventory_permissions')->where('user_id', $user->id)->pluck('permission')->all());

        return $this->filterPermissions($user, $permissions);
    }

    public function filterPermissions(User $user, array $permissions): array
    {
        $denied = DB::table('user_permission_denials')->where('user_id', $user->id)->pluck('permission')->all();
        $permissions = array_diff($permissions, $denied);
        foreach (PreparationPermissions::COMPATIBILITY as $permission => $legacy) {
            if (in_array($legacy, $denied, true)) {
                $permissions = array_diff($permissions, [$permission]);
            } elseif (in_array($legacy, $permissions, true)) {
                $permissions[] = $permission;
            }
        }
        $result = array_values(array_intersect(array_diff(array_unique($permissions), $denied), array_keys(PermissionCatalog::all())));
        sort($result);

        return $result;
    }

    public function allows(User $user, string $permission, ?AccessContext $context = null): bool
    {
        if ($context === null) {
            return in_array($permission, $this->effective($user), true);
        }
        // New contextual policies never fall back to a flat legacy permission set.
        if (! $this->scoped($user) || ! DB::table('users')->where('id', $user->id)->where('status', 'active')->exists()) {
            return false;
        }

        return app(AssignmentResolver::class)->decision($user, $permission, $context)['allowed'];
    }

    /** Same current grants and explicit denials, resolved in batches for people pickers. */
    public function usersWithPermission(string $permission)
    {
        abort_unless(isset(PermissionCatalog::all()[$permission]), 422);
        $configured = DB::table('role_permissions')->where('permission', $permission)->pluck('role_id')->all();
        $roles = DB::table('roles')->where('active', true)->get()->filter(fn ($role) => $role->permissions_configured ? in_array($role->id, $configured) : in_array($permission, PermissionCatalog::defaults($role->name), true))->pluck('id');

        $query = User::query()->where('users.status', 'active')->whereNotIn('users.id', DB::table('user_permission_denials')->where('permission', $permission)->select('user_id'))->where(fn ($q) => $q->whereIn('users.role_id', $roles)->orWhereIn('users.id', DB::table('user_role')->whereIn('role_id', $roles)->select('user_id'))->orWhereIn('users.id', DB::table('inventory_permissions')->where('permission', $permission)->select('user_id')));
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'authorization_version')) {
            $scoped = User::where('status', 'active')->where('authorization_version', 2)->get()->filter(fn ($u) => $this->allows($u, $permission))->pluck('id');
            $legacyIds = $query->where('authorization_version', 1)->select('users.id');
            $query = User::query()->where(fn ($q) => $q->whereIn('users.id', $legacyIds)->orWhereIn('users.id', $scoped));
        }

        return $query;
    }

    public function canViewCosts(User $user): bool
    {
        if ($this->scoped($user)) {
            return $this->allows($user, 'finance.costs.view');
        }

        return $this->allows($user, 'products.manage') || $this->allows($user, 'finance.reports.view') || $this->allows($user, 'purchases.view');
    }

    public function authorize(User $user, string $permission, ?AccessContext $context = null): void
    {
        abort_unless($this->allows($user, $permission, $context), 403, 'No tienes permiso para esta operación.');
    }

    public function isRoot(User $user): bool
    {
        return $this->roles($user)->contains(fn ($role) => ($role->canonical_key ?? $role->name) === 'root') && $this->allows($user, 'platform.admin');
    }

    public function recoverable(User $user): bool
    {
        $needed = ['users.update', 'roles.manage', 'permissions.assign', 'platform.admin'];
        if (array_diff($needed, $this->effective($user))) {
            return false;
        }
        if (! $this->scoped($user)) {
            return true;
        }
        foreach (app(AssignmentResolver::class)->assignments($user) as $entry) {
            $grant = $entry['assignment'];
            if (! $grant->expires_at && (new AccessContext)->coveredBy($grant) && ! array_diff($needed, $this->filterPermissions($user, $entry['permissions']))) {
                return true;
            }
        }

        return false;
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
        $accounts = app(\App\Services\Commercial\CommercialAccess::class)->accounts($user, true)->orderBy('id')->get(['id', 'name', 'type'])->all();
        $result = ['roles' => $roles, 'permissions' => $permissions, 'modules' => $this->modules($user, $permissions), 'commercial_accounts' => $accounts];
        $navigation = app(NavigationContext::class);
        $result['access_version'] = $this->scoped($user) ? 2 : 1;
        $result['contexts'] = $navigation->contexts($user);
        $result['workspaces'] = $navigation->workspaces($user, $result['contexts']);
        $result['active_context'] = $navigation->selected($user, $result['contexts'])['id'];
        $result['revision'] = hash('sha256', json_encode($this->scoped($user) ? [collect($result)->except('active_context')->all(), app(AssignmentResolver::class)->assignments($user)] : collect($result)->except('active_context')->all(), JSON_THROW_ON_ERROR));

        return $result;
    }
}
