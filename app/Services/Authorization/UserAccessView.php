<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Administrative projection; never part of the mobile or public session contract. */
class UserAccessView
{
    public function person(User $user, User $viewer): array
    {
        $auth = app(AuthorizationService::class);
        $user = $user->fresh();
        $assignments = [];
        if (Schema::hasTable('authorization_role_assignments')) {
            foreach (app(AssignmentResolver::class)->assignments($user, true) as $entry) {
                $a = $entry['assignment'];
                $role = $entry['kind'] === 'role' ? DB::table('roles')->find($a->role_id) : null;
                $assignments[] = [
                    'kind' => $entry['kind'], 'id' => $a->id, 'role_id' => $a->role_id ?? null, 'permission' => $a->permission ?? null,
                    'label' => $role?->description ?: ($role?->name ?? $a->permission ?? ''),
                    'scope_type' => $a->scope_type, 'scope_id' => $a->scope_id, 'starts_at' => $a->starts_at, 'expires_at' => $a->expires_at,
                    'limits' => json_decode($a->limits ?? '{}', true, flags: JSON_THROW_ON_ERROR), 'granted_by' => $a->granted_by,
                    'reason' => $a->reason, 'permissions' => $auth->filterPermissions($user, $entry['permissions']),
                    'valid_now' => $user->status === 'active' && (! $role || $role->active) && (! $a->starts_at || $a->starts_at <= now()->utc()->format('Y-m-d H:i:s')) && (! $a->expires_at || $a->expires_at > now()->utc()->format('Y-m-d H:i:s')),
                ];
            }
        }
        $canSeeCustomer = $auth->allows($viewer, 'customers.view') || $auth->allows($viewer, 'settings.manage');
        $roles = $auth->roles($user);

        return [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'status' => $user->status,
            'authorization_version' => (int) ($user->authorization_version ?? 1), 'role_ids' => $roles->pluck('id')->all(),
            'role_labels' => $roles->map(fn ($r) => $r->description ?: $r->name)->all(),
            'effective_permissions' => $auth->effective($user), 'assignments' => $assignments,
            'denials' => DB::table('user_permission_denials')->where('user_id', $user->id)->pluck('permission')->all(),
            'permissions' => DB::table('inventory_permissions')->where('user_id', $user->id)->pluck('permission')->all(),
            'scopes' => DB::table('authorization_scopes')->where('user_id', $user->id)->get()->all(),
            'employee_id' => DB::table('employees')->where('user_id', $user->id)->value('id'),
            'client_id' => $canSeeCustomer ? DB::table('website_customer_links')->where('user_id', $user->id)->value('client_id') : null,
            'last_access_at' => $user->last_login_at ?? null,
        ];
    }

    public function revision(User $actor, ?User $target): string
    {
        $auth = app(AuthorizationService::class);
        $state = ['actor' => DB::table('users')->find($actor->id), 'contract' => $auth->contract($actor),
            'roles' => DB::table('roles')->orderBy('id')->get(), 'role_permissions' => DB::table('role_permissions')->orderBy('id')->get()];
        if ($target) {
            $state['target'] = DB::table('users')->find($target->id);
            foreach (['user_role', 'inventory_permissions', 'user_permission_denials', 'authorization_scopes', 'authorization_role_assignments', 'authorization_permission_assignments', 'website_customer_links'] as $table) {
                $state[$table] = DB::table($table)->where('user_id', $target->id)->orderBy($table === 'user_role' ? 'role_id' : 'id')->get();
            }
            $state['employee'] = DB::table('employees')->where('user_id', $target->id)->get(['id', 'user_id']);
        }

        return hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config('app.key'));
    }
}
