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

    private function contactFingerprints(User $user): array
    {
        return ['email' => hash_hmac('sha256', mb_strtolower((string) $user->email), config('app.key')), 'phone' => hash_hmac('sha256', (string) $user->phone, config('app.key'))];
    }

    public function assertCanManage(User $actor, User $target): void
    {
        $auth = app(AuthorizationService::class);
        $auth->authorize($actor, 'users.update');
        abort_if($auth->roles($target, true)->contains('name', 'root') && ! $auth->isRoot($actor), 403, 'Solo Root puede modificar esta cuenta.');
        if (! $auth->scoped($target)) {
            $this->subset($actor, $auth->potential($target));

            return;
        }
        foreach (app(AssignmentResolver::class)->assignments($target, true) as $entry) {
            $grant = $entry['assignment'];
            app(AssignmentAdministration::class)->assertDelegable($actor, $entry['permissions'], new AccessContext($grant->scope_type, $grant->scope_id === null ? null : (int) $grant->scope_id, json_decode($grant->limits ?? '{}', true, flags: JSON_THROW_ON_ERROR)), ['starts_at' => $grant->starts_at, 'expires_at' => $grant->expires_at]);
        }
    }

    public function assertRecovery(bool $preserveRoot = false): void
    {
        $users = User::where('status', 'active')->orderBy('id')->get();
        $needed = ['users.update', 'roles.manage', 'permissions.assign', 'platform.admin'];
        $rootAssigned = Schema::hasTable('authorization_role_assignments') && DB::table('authorization_role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')->where('r.name', 'root')->exists();
        if (($rootAssigned || $preserveRoot) && ! $users->contains(fn ($candidate) => app(AuthorizationService::class)->isRoot($candidate) && app(AuthorizationService::class)->recoverable($candidate))) {
            throw ValidationException::withMessages(['authorization' => 'Debe conservarse una cuenta Root activa y administrable.']);
        }
        foreach ($users as $user) {
            if (app(AuthorizationService::class)->roles($user)->whereIn('name', ['root', 'admin'])->isNotEmpty() && app(AuthorizationService::class)->recoverable($user)) {
                return;
            }
        }
        throw ValidationException::withMessages(['authorization' => 'Debe permanecer al menos un administrador activo con facultades de autorización.']);
    }

    public function roleRevision(Role $role): string
    {
        return hash_hmac('sha256', json_encode([$role->toArray(), DB::table('role_permissions')->where('role_id', $role->id)->orderBy('permission')->pluck('permission')->all()], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function role(User $actor, array $input, ?int $id = null): array
    {
        app(AuthorizationService::class)->authorize($actor, 'roles.manage');
        $data = Validator::make($input, ['name' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,60}$/', Rule::unique('roles', 'name')->ignore($id)], 'description' => ['nullable', 'string', 'max:255'], 'active' => ['required', 'boolean'], 'permissions' => ['present', 'array'], 'permissions.*' => ['string', Rule::in(array_keys(PermissionCatalog::all()))], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'expected_revision' => ['sometimes', 'string', 'size:64']])->validate();
        $this->subset($actor, $data['permissions']);
        abort_if(array_intersect($data['permissions'], CanonicalRoles::RESERVED) && ! app(AuthorizationService::class)->isRoot($actor), 403, 'Las facultades técnicas reservadas requieren Root.');

        return DB::transaction(function () use ($actor, $data, $id) {
            $this->lock();
            $role = $id ? Role::findOrFail($id) : new Role;
            abort_if(in_array($role->name, ['root', 'admin']) || in_array($data['name'], ['root', 'admin']), 422, 'Los perfiles administrativos esenciales están protegidos.');
            if ($id && isset($data['expected_revision'])) {
                abort_unless(hash_equals($this->roleRevision($role), $data['expected_revision']), 409, 'El rol cambió. Recarga antes de guardar.');
            }
            app(AuthorizationService::class)->authorize($actor, 'roles.manage');
            $before = $role->exists ? $role->toArray() : [];
            $before['permissions'] = $role->exists ? ($role->permissions_configured ? DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all() : PermissionCatalog::defaults($role->name)) : [];
            app(AssignmentAdministration::class)->assertDelegable($actor, array_unique([...$before['permissions'], ...$data['permissions']]), new AccessContext);
            abort_if($role->exists && $role->canonical_key && $data['name'] !== $role->name, 422, 'Conserva el identificador del rol canónico.');
            $ceiling = CanonicalRoles::definitions()[$role->canonical_key ?? '']['permissions'] ?? null;
            abort_if($ceiling !== null && array_diff(array_diff($data['permissions'], $ceiling), $before['permissions']), 422, 'Las facultades extra requieren otra concesión; no amplíes el perfil base.');
            $role->fill(collect($data)->only(['name', 'description', 'active'])->all() + ['permissions_configured' => true])->save();
            foreach (PermissionCatalog::all() as $entry) {
                DB::table('permissions')->insertOrIgnore($entry);
            }
            DB::table('role_permissions')->where('role_id', $role->id)->delete();
            foreach (array_unique($data['permissions']) as $p) {
                DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $p]);
            }
            $this->assertRecovery();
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
            if ($user->exists) {
                $this->assertCanManage($actor, $user);
            }
            $wasRoot = $user->exists && $auth->roles($user, true)->contains('name', 'root');
            $credentialsChanged = $user->exists && (! empty($data['password']) || $data['email'] !== $user->email);
            $statusChanged = $user->exists && $user->status !== $data['status'];
            if ($statusChanged) {
                $auth->authorize($actor, 'users.deactivate');
            }
            $old = ['name' => $user->name, 'status' => $user->status, 'roles' => $user->exists ? $auth->roles($user)->pluck('id')->all() : [], 'permissions' => $user->exists ? $auth->effective($user) : []];
            $old['contact_fingerprints'] = $user->exists ? $this->contactFingerprints($user) : [];
            $old['scopes'] = $user->exists ? DB::table('authorization_scopes')->where('user_id', $user->id)->get()->all() : [];
            $old['denials'] = $user->exists ? DB::table('user_permission_denials')->where('user_id', $user->id)->pluck('permission')->all() : [];
            $old['employee_id'] = $user->exists ? DB::table('employees')->where('user_id', $user->id)->value('id') : null;
            if (array_key_exists('roles', $data)) {
                foreach (Role::whereIn('id', $data['roles'])->get() as $role) {
                    app(AssignmentAdministration::class)->assertDelegable($actor, $role->permissions_configured ? DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all() : PermissionCatalog::defaults($role->name), new AccessContext);
                    abort_if($role->name === 'root' && ! $auth->roles($actor)->contains('name', 'root'), 403, 'Solo root puede asignar root.');
                }
            }
            abort_if($user->exists && $auth->scoped($user) && array_intersect(array_keys($data), ['roles', 'permissions', 'scopes']), 422, 'Utiliza el ciclo de concesiones para cuentas con autorización por ámbito.');
            if (isset($data['permissions'])) {
                abort_if(array_intersect($data['permissions'], CanonicalRoles::RESERVED) && ! $auth->isRoot($actor), 403);
                $this->subset($actor, $data['permissions']);
            }
            if ($user->exists && $data['email'] !== $user->email) {
                $user->email_verified_at = null;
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
            if ($actor->id !== $user->id) {
                if ($id) {
                    $this->assertCanManage($actor, $user);
                } else {
                    $this->subset($actor, $auth->potential($user));
                }
            }
            abort_if($actor->id === $user->id && array_diff($auth->potential($user), $actorPermissions), 403, 'No puedes ampliar tus propias facultades.');
            $this->assertRecovery();
            if ($wasRoot) {
                $rootRemains = User::where('status', 'active')->get()->contains(fn ($candidate) => $auth->roles($candidate)->contains('name', 'root') && $auth->recoverable($candidate));
                if (! $rootRemains) {
                    throw ValidationException::withMessages(['authorization' => 'Debe conservarse una cuenta root activa y administrable.']);
                }
            }
            if ($user->status !== 'active' || $credentialsChanged || $statusChanged) {
                app(SessionRevocation::class)->revoke($user);
            }
            $after = ['name' => $user->name, 'status' => $user->status, 'roles' => $auth->roles($user)->pluck('id')->all(), 'permissions' => $auth->effective($user), 'reason' => $data['reason']];
            $after['scopes'] = DB::table('authorization_scopes')->where('user_id', $user->id)->get()->all();
            $after['denials'] = DB::table('user_permission_denials')->where('user_id', $user->id)->pluck('permission')->all();
            $after['employee_id'] = DB::table('employees')->where('user_id', $user->id)->value('id');
            app(AuditService::class)->record($actor->id, 'authorization_user_saved', 'user', $user->id, $after + ['contact_fingerprints' => $this->contactFingerprints($user)], $old);

            return ['id' => $user->id] + $after;
        }, 3);
    }
}
