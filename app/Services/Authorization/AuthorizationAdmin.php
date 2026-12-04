<?php

namespace App\Services\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthorizationAdmin
{
    private function lock(): void
    {
        DB::table('roles')->orderBy('id')->lockForUpdate()->get();
    }

    private function subset(User $actor, array $permissions): void
    {
        abort_if(array_diff($permissions, app(AuthorizationService::class)->effective($actor)), 403, 'No puedes conceder facultades superiores a las tuyas.');
    }

    private function lastAdmin(): void
    {
        $users = User::where('status', 'active')->orderBy('id')->get();
        $needed = ['users.update', 'roles.manage', 'permissions.assign'];
        foreach ($users as $user) {
            if (app(AuthorizationService::class)->roles($user)->whereIn('name', ['root', 'admin'])->isNotEmpty() && ! array_diff($needed, app(AuthorizationService::class)->effective($user))) {
                return;
            }
        }
        throw ValidationException::withMessages(['authorization' => 'Debe permanecer al menos un administrador activo con facultades de autorización.']);
    }

    public function role(User $actor, array $input, ?int $id = null): array
    {
        app(AuthorizationService::class)->authorize($actor, 'roles.manage');
        $data = Validator::make($input, ['name' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,60}$/', Rule::unique('roles', 'name')->ignore($id)], 'description' => ['nullable', 'string', 'max:255'], 'active' => ['required', 'boolean'], 'permissions' => ['present', 'array'], 'permissions.*' => ['string', Rule::in(array_keys(PermissionCatalog::all()))], 'reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();
        $this->subset($actor, $data['permissions']);

        return DB::transaction(function () use ($actor, $data, $id) {
            $this->lock();
            $role = $id ? Role::findOrFail($id) : new Role;
            $before = $role->exists ? $role->toArray() : [];
            abort_if(in_array($role->name, ['root', 'admin']) || in_array($data['name'], ['root', 'admin']), 422, 'Los perfiles administrativos esenciales están protegidos.');
            $role->fill(collect($data)->only(['name', 'description', 'active'])->all() + ['permissions_configured' => true])->save();
            foreach (PermissionCatalog::all() as $entry) {
                DB::table('permissions')->insertOrIgnore($entry);
            }
            DB::table('role_permissions')->where('role_id', $role->id)->delete();
            foreach (array_unique($data['permissions']) as $p) {
                DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $p]);
            }
            $this->lastAdmin();
            app(AuditService::class)->record($actor->id, 'authorization_role_saved', 'role', $role->id, collect($data)->except(['name'])->all(), $before);

            return $role->toArray();
        }, 3);
    }

    public function user(User $actor, array $input, ?int $id = null): array
    {
        $auth = app(AuthorizationService::class);
        $auth->authorize($actor, $id ? 'users.update' : 'users.create');
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)], 'phone' => ['required', 'string', 'max:30'], 'status' => ['required', 'in:active,inactive'], 'password' => [$id ? 'nullable' : 'required', 'string', 'min:8', 'max:255'], 'roles' => ['sometimes', 'array'], 'roles.*' => ['integer', 'exists:roles,id'], 'permissions' => ['sometimes', 'array'], 'permissions.*' => ['string', Rule::in(array_keys(PermissionCatalog::all()))], 'denials' => ['sometimes', 'array'], 'denials.*' => ['string', Rule::in(array_keys(PermissionCatalog::all()))], 'employee_id' => ['nullable', 'integer', 'exists:employees,id'], 'scopes' => ['sometimes', 'array'], 'scopes.*.kind' => ['required', 'in:warehouse,sale_location'], 'scopes.*.resource_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();
        $sensitive = array_intersect(array_keys($data), ['roles', 'permissions', 'denials', 'scopes']);
        if ($sensitive) {
            $auth->authorize($actor, 'permissions.assign');
        }
        if (($data['status'] ?? 'active') === 'inactive') {
            $auth->authorize($actor, 'users.deactivate');
        }

        return DB::transaction(function () use ($actor, $data, $id, $auth) {
            $this->lock();
            $auth->authorize($actor, $id ? 'users.update' : 'users.create');
            $actorPermissions = $auth->effective($actor);
            $user = $id ? User::whereKey($id)->lockForUpdate()->firstOrFail() : new User;
            if ($user->exists && $auth->roles($user, true)->contains('name', 'root')) {
                abort_unless($auth->roles($actor)->contains('name', 'root'), 403, 'Solo root puede modificar una cuenta root.');
            }
            if ($user->exists) {
                $this->subset($actor, $auth->potential($user));
            }
            $wasRoot = $user->exists && $auth->roles($user, true)->contains('name', 'root');
            $old = ['name' => $user->name, 'status' => $user->status, 'roles' => $user->exists ? $auth->roles($user)->pluck('id')->all() : [], 'permissions' => $user->exists ? $auth->effective($user) : []];
            if (array_key_exists('roles', $data)) {
                foreach (Role::whereIn('id', $data['roles'])->get() as $role) {
                    $this->subset($actor, $role->permissions_configured ? DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all() : PermissionCatalog::defaults($role->name));
                    abort_if($role->name === 'root' && ! $auth->roles($actor)->contains('name', 'root'), 403, 'Solo root puede asignar root.');
                }
            }
            if (isset($data['permissions'])) {
                $this->subset($actor, $data['permissions']);
            }
            $user->fill(collect($data)->only(['name', 'email', 'phone'])->all());
            $user->status = $data['status'];
            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }
            if (array_key_exists('roles', $data)) {
                $user->role_id = in_array($user->role_id, $data['roles']) ? $user->role_id : ($data['roles'][0] ?? null);
            }
            $user->save();
            if (array_key_exists('roles', $data)) {
                $user->roles()->sync(array_unique($data['roles']));
            }
            foreach (['permissions' => 'inventory_permissions', 'denials' => 'user_permission_denials'] as $key => $table) {
                if (array_key_exists($key, $data)) {
                    DB::table($table)->where('user_id', $user->id)->delete();
                    foreach (array_unique($data[$key]) as $p) {
                        DB::table($table)->insert(['user_id' => $user->id, 'permission' => $p]);
                    }
                }
            }
            if (array_key_exists('scopes', $data)) {
                DB::table('authorization_scopes')->where('user_id', $user->id)->delete();
                foreach ($data['scopes'] as $scope) {
                    DB::table('authorization_scopes')->insertOrIgnore(['user_id' => $user->id] + $scope);
                }
            }
            if (array_key_exists('employee_id', $data)) {
                DB::table('employees')->where('user_id', $user->id)->update(['user_id' => null]);
                if ($data['employee_id']) {
                    $employee = DB::table('employees')->where('id', $data['employee_id'])->lockForUpdate()->first();
                    abort_if($employee->user_id && $employee->user_id !== $user->id, 422, 'El empleado ya pertenece a otro usuario.');
                    DB::table('employees')->where('id', $employee->id)->update(['user_id' => $user->id]);
                }
            }
            abort_if(array_diff($auth->potential($user), $actorPermissions), 403, 'El resultado concedería facultades superiores a las del actor.');
            $this->lastAdmin();
            if ($wasRoot) {
                $rootRemains = User::where('status', 'active')->get()->contains(fn ($candidate) => $auth->roles($candidate)->contains('name', 'root') && ! array_diff(['users.update', 'roles.manage', 'permissions.assign'], $auth->effective($candidate)));
                if (! $rootRemains) {
                    throw ValidationException::withMessages(['authorization' => 'Debe conservarse una cuenta root activa y administrable.']);
                }
            }
            if ($user->status !== 'active') {
                if (Schema::hasTable('oauth_access_tokens')) {
                    $tokens = DB::table('oauth_access_tokens')->where('user_id', $user->id)->pluck('id');
                    DB::table('oauth_access_tokens')->whereIn('id', $tokens)->update(['revoked' => true]);
                    if (Schema::hasTable('oauth_refresh_tokens')) {
                        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens)->update(['revoked' => true]);
                    }
                }
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }
            }
            $after = ['name' => $user->name, 'status' => $user->status, 'roles' => $auth->roles($user)->pluck('id')->all(), 'permissions' => $auth->effective($user), 'reason' => $data['reason']];
            app(AuditService::class)->record($actor->id, 'authorization_user_saved', 'user', $user->id, $after, $old);

            return ['id' => $user->id] + $after;
        }, 3);
    }
}
