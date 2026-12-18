<?php

namespace App\Services\Authorization;

use App\Models\User;
use App\Services\Inventory\AuditService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Assignment lifecycle only; no consolidation, invitations or account creation. */
class AssignmentAdministration
{
    private function authorize(User $actor): void
    {
        app(AuthorizationService::class)->authorize($actor, 'users.update');
        app(AuthorizationService::class)->authorize($actor, 'permissions.assign');
        $auth = app(AuthorizationService::class);
        abort_unless($auth->scoped($actor) || $auth->roles($actor)->whereIn('name', ['root', 'admin'])->isNotEmpty(), 403, 'Un administrador delegado requiere concesiones con ámbito antes de delegar.');
        abort_unless(Schema::hasTable('authorization_role_assignments'), 503, 'Aplica la migración de autorización antes de administrar concesiones.');
    }

    private function lock(User $target): User
    {
        DB::table('roles')->orderBy('id')->lockForUpdate()->get();

        return User::whereKey($target->id)->lockForUpdate()->firstOrFail();
    }

    public function assertDelegable(User $actor, array $permissions, AccessContext $context, array $validity = []): void
    {
        $auth = app(AuthorizationService::class);
        if (array_intersect($permissions, CanonicalRoles::RESERVED)) {
            abort_unless($auth->isRoot($actor) && $context->scopeType === 'global' && ! $context->requiredLimits, 403, 'Las facultades técnicas reservadas requieren Root y una concesión global explícita.');
        }
        foreach ($permissions as $permission) {
            $auth->authorize($actor, $permission, $auth->scoped($actor) ? $context : null);
            if ($auth->scoped($actor)) {
                $covered = collect(app(AssignmentResolver::class)->assignments($actor))->contains(function ($entry) use ($actor, $permission, $context, $validity) {
                    $grant = $entry['assignment'];
                    if (! in_array($permission, app(AuthorizationService::class)->filterPermissions($actor, $entry['permissions']), true) || ! $context->coveredBy($grant)) {
                        return false;
                    }
                    $start = $validity['starts_at'] ?? now()->utc()->format('Y-m-d H:i:s');
                    $end = $validity['expires_at'] ?? null;

                    return (! $grant->starts_at || $grant->starts_at <= $start) && (! $grant->expires_at || ($end && $end <= $grant->expires_at));
                });
                abort_unless($covered, 403, 'La concesión excede la vigencia autorizada.');
            }
        }
    }

    public function grant(User $actor, User $target, array $input): array
    {
        $this->authorize($actor);
        $data = Validator::make($input, [
            'kind' => ['required', 'in:role,permission'], 'role_id' => ['required_if:kind,role', 'prohibited_unless:kind,role', 'integer', 'exists:roles,id'],
            'permission' => ['required_if:kind,permission', 'prohibited_unless:kind,permission', 'string', Rule::in(array_keys(PermissionCatalog::all()))],
            'scope_type' => ['required', Rule::in(AccessContext::SCOPES)], 'scope_id' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'date'], 'expires_at' => ['nullable', 'date', ...(! empty($input['starts_at']) ? ['after:starts_at'] : [])],
            'limits' => ['sometimes', 'array'], 'limits.*' => ['integer', 'min:0'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'request_id' => ['required', 'uuid'],
        ])->validate();
        abort_unless(($data['scope_type'] === 'global') === empty($data['scope_id']), 422, 'El ámbito global no lleva recurso; los demás requieren un recurso.');
        foreach ($data['limits'] ?? [] as $key => $value) {
            abort_unless(is_string($key) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key), 422, 'Nombre de límite inválido.');
        }
        $limits = array_map(fn ($value) => (int) $value, $data['limits'] ?? []);
        $context = $data['scope_type'] === 'global' ? new AccessContext(requiredLimits: $limits) : AccessContext::resource($data['scope_type'], (int) $data['scope_id'], $limits);
        foreach (['starts_at', 'expires_at'] as $date) {
            $data[$date] = empty($data[$date]) ? null : CarbonImmutable::parse($data[$date])->utc()->format('Y-m-d H:i:s');
        }
        abort_if($data['expires_at'] && $data['expires_at'] <= now()->utc()->format('Y-m-d H:i:s'), 422, 'La concesión ya venció.');

        return DB::transaction(function () use ($actor, $target, $data, $limits, $context) {
            $target = $this->lock($target);
            $this->authorize($actor);
            $auth = app(AuthorizationService::class);
            abort_if($auth->roles($target, true)->contains(fn ($role) => ($role->canonical_key ?? $role->name) === 'root') && ! $auth->isRoot($actor), 403);
            $role = isset($data['role_id']) ? DB::table('roles')->find($data['role_id']) : null;
            abort_if($role && ! $role->active, 422, 'El rol está inactivo.');
            abort_if($role && ($role->canonical_key ?? $role->name) === 'root' && ! $auth->isRoot($actor), 403, 'Solo Root puede asignar Root.');
            $permissions = $role ? app(AssignmentResolver::class)->rolePermissions($role) : [$data['permission']];
            $this->assertDelegable($actor, $permissions, $context, $data);
            $table = 'authorization_'.$data['kind'].'_assignments';
            $values = collect($data)->except(['kind', 'limits'])->all() + ['user_id' => $target->id, 'granted_by' => $actor->id];
            $values['scope_id'] = $context->scopeId;
            $values['limits'] = json_encode($limits, JSON_THROW_ON_ERROR);
            $hash = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
            $otherTable = 'authorization_'.($data['kind'] === 'role' ? 'permission' : 'role').'_assignments';
            abort_if(DB::table($otherTable)->where('user_id', $target->id)->where('request_id', $data['request_id'])->exists(), 409, 'El identificador pertenece a otra clase de concesión.');
            $existing = DB::table($table)->where('user_id', $target->id)->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'El identificador pertenece a otra concesión.');

                return (array) $existing;
            }
            $id = DB::table($table)->insertGetId($values + ['payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);
            $saved = (array) DB::table($table)->find($id);
            app(AuditService::class)->record($actor->id, 'authorization_assignment_granted', $table, $id, $saved);

            return $saved;
        }, 3);
    }

    public function activate(User $actor, User $target, string $reason): array
    {
        $this->authorize($actor);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();

        return DB::transaction(function () use ($actor, $target, $reason) {
            $target = $this->lock($target);
            $this->authorize($actor);
            $auth = app(AuthorizationService::class);
            abort_if($auth->roles($target, true)->contains(fn ($role) => ($role->canonical_key ?? $role->name) === 'root') && ! $auth->isRoot($actor), 403);
            // A lesser operator cannot use activation to reconfigure a superior identity.
            foreach ($auth->potential($target) as $permission) {
                $auth->authorize($actor, $permission);
            }
            foreach (app(AssignmentResolver::class)->assignments($target, true) as $entry) {
                $a = $entry['assignment'];
                $this->assertDelegable($actor, $entry['permissions'], new AccessContext($a->scope_type, $a->scope_id === null ? null : (int) $a->scope_id, json_decode($a->limits ?? '{}', true, flags: JSON_THROW_ON_ERROR)), ['starts_at' => $a->starts_at, 'expires_at' => $a->expires_at]);
            }
            $preserveRoot = $auth->isRoot($target);
            $before = ['authorization_version' => (int) ($target->authorization_version ?? 1), 'permissions' => $auth->effective($target)];
            if ($before['authorization_version'] === 2) {
                return $before;
            }
            DB::table('users')->where('id', $target->id)->update(['authorization_version' => 2]);
            app(AuthorizationAdmin::class)->assertRecovery($preserveRoot);
            $after = ['authorization_version' => 2, 'permissions' => $auth->effective($target), 'reason' => $reason];
            app(AuditService::class)->record($actor->id, 'authorization_scoped_activated', 'user', $target->id, $after, $before);

            return $after;
        }, 3);
    }

    public function revoke(User $actor, User $target, string $kind, int $id, string $reason): array
    {
        $this->authorize($actor);
        abort_unless(in_array($kind, ['role', 'permission'], true), 404);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();

        return DB::transaction(function () use ($actor, $target, $kind, $id, $reason) {
            $this->lock($target);
            $this->authorize($actor);
            $auth = app(AuthorizationService::class);
            abort_if($auth->roles($target, true)->contains(fn ($role) => ($role->canonical_key ?? $role->name) === 'root') && ! $auth->isRoot($actor), 403);
            $table = 'authorization_'.$kind.'_assignments';
            $before = DB::table($table)->where('user_id', $target->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($before, 404);
            $role = $kind === 'role' ? DB::table('roles')->find($before->role_id) : null;
            $this->assertDelegable($actor, $role ? app(AssignmentResolver::class)->rolePermissions($role) : [$before->permission], new AccessContext($before->scope_type, $before->scope_id === null ? null : (int) $before->scope_id, json_decode($before->limits ?? '{}', true, flags: JSON_THROW_ON_ERROR)), ['starts_at' => now()->utc()->format('Y-m-d H:i:s'), 'expires_at' => $before->expires_at]);
            if ($before->revoked_at) {
                return (array) $before;
            }
            DB::table($table)->where('id', $id)->update(['revoked_at' => now(), 'revoked_by' => $actor->id, 'revocation_reason' => $reason, 'updated_at' => now()]);
            app(AuthorizationAdmin::class)->assertRecovery();
            $after = (array) DB::table($table)->find($id);
            app(AuditService::class)->record($actor->id, 'authorization_assignment_revoked', $table, $id, $after, (array) $before);

            return $after;
        }, 3);
    }
}
