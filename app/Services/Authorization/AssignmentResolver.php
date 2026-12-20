<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Scoped extension of the same role catalog; one complete grant must cover the action. */
class AssignmentResolver
{
    public function assignments(User $user, bool $includeInactiveRoles = false): array
    {
        $result = [];
        foreach (['role', 'permission'] as $kind) {
            $query = DB::table('authorization_'.$kind.'_assignments')->where('user_id', $user->id)->whereNull('revoked_at');
            if (! $includeInactiveRoles) {
                $query->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()->utc()))
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()->utc()));
            }
            foreach ($query->orderBy('id')->get() as $assignment) {
                if ($kind === 'role') {
                    $role = DB::table('roles')->find($assignment->role_id);
                    if (! $role || (! $includeInactiveRoles && ! $role->active)) {
                        continue;
                    }
                    $permissions = $this->rolePermissions($role);
                } else {
                    $permissions = [$assignment->permission];
                }
                $result[] = ['kind' => $kind, 'assignment' => $assignment, 'permissions' => $permissions];
            }
        }

        return $result;
    }

    public function rolePermissions(object $role): array
    {
        $permissions = $role->permissions_configured ? DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all() : PermissionCatalog::defaults($role->name);
        $canonical = CanonicalRoles::definitions()[$role->canonical_key ?? ''] ?? null;
        // Existing broader profiles stay compatible in legacy mode, not in a new scoped assignment.
        if ($canonical) {
            $permissions = array_values(array_intersect($permissions, $canonical['permissions']));
        }

        return $permissions;
    }

    public function decision(User $user, string $permission, AccessContext $context): array
    {
        foreach ($this->assignments($user) as $entry) {
            $permissions = app(AuthorizationService::class)->filterPermissions($user, $entry['permissions']);
            if (in_array($permission, $permissions, true) && $context->coveredBy($entry['assignment'])) {
                return ['allowed' => true, 'source' => $entry['kind'], 'assignment_id' => $entry['assignment']->id];
            }
        }

        return ['allowed' => false, 'source' => null, 'assignment_id' => null];
    }
}
