<?php

namespace App\Services\Authorization;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Website\WebsitePlatformService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Reviews execute the same transactional rules, always rolled back before returning. */
class UserAccessEditor
{
    private function authorize(User $actor, ?User $target): void
    {
        app(AuthorizationService::class)->authorize($actor, $target ? 'users.update' : 'users.create');
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('access_invitations'), 503, 'Aplica la migración de accesos antes de editar concesiones.');
        if ($target) {
            app(AuthorizationAdmin::class)->assertCanManage($actor, $target);
        }
    }

    private function lock(?User $target): ?User
    {
        DB::table('roles')->orderBy('id')->lockForUpdate()->get();

        return $target ? User::whereKey($target->id)->lockForUpdate()->firstOrFail() : null;
    }

    private function payloadHash(array $input): string
    {
        unset($input['review_token']);

        return hash_hmac('sha256', json_encode($input, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function preview(User $actor, ?User $target, array $input): array
    {
        $this->authorize($actor, $target);
        DB::beginTransaction();
        try {
            $target = $this->lock($target);
            $revision = app(UserAccessView::class)->revision($actor, $target);
            $before = $target ? app(UserAccessView::class)->person($target, $actor) : null;
            $saved = $this->apply($actor, $target, $input);
            $after = app(UserAccessView::class)->person($saved, $actor);
            $result = ['before' => $before, 'after' => $after,
                'added_permissions' => array_values(array_diff($after['effective_permissions'], $before['effective_permissions'] ?? [])),
                'removed_permissions' => array_values(array_diff($before['effective_permissions'] ?? [], $after['effective_permissions'])),
                'credentials_changed' => ! empty($input['password']),
                'warning' => 'Los ámbitos se aplican por concesión. Los módulos pendientes de migrar pueden denegar concesiones acotadas. No se transfieren operaciones ni se fusionan cuentas.'];
        } finally {
            DB::rollBack();
        }
        $result['review_token'] = Crypt::encryptString(json_encode(['actor' => $actor->id, 'target' => $target?->id, 'revision' => $revision, 'payload' => $this->payloadHash($input), 'expires' => now()->addMinutes(15)->timestamp, 'nonce' => (string) Str::uuid()], JSON_THROW_ON_ERROR));

        return $result;
    }

    public function save(User $actor, ?User $target, array $input): array
    {
        app(AuthorizationService::class)->authorize($actor, $target ? 'users.update' : 'users.create');
        try {
            $review = json_decode(Crypt::decryptString($input['review_token'] ?? ''), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $e) {
            abort(422, 'Revisa los cambios antes de guardarlos.');
        }
        abort_unless(($review['actor'] ?? null) === $actor->id && ($review['target'] ?? null) === $target?->id && hash_equals($review['payload'] ?? '', $this->payloadHash($input)), 409, 'La revisión no corresponde a estos cambios.');

        return DB::transaction(function () use ($actor, $target, $input, $review) {
            $target = $this->lock($target);
            $previous = DB::table('inventory_audits')->where('action', 'authorization_access_applied')->where('actor_id', $actor->id)->where('request_id', $review['nonce'])->first();
            if ($previous) {
                return ['id' => $previous->entity_id, 'replayed' => true];
            }
            abort_unless($review['expires'] > now()->timestamp, 409, 'La revisión venció. Revisa nuevamente sin perder tus cambios.');
            $this->authorize($actor, $target);
            abort_unless(hash_equals($review['revision'], app(UserAccessView::class)->revision($actor, $target)), 409, 'Los accesos cambiaron desde la revisión. Revisa nuevamente antes de guardar.');
            $saved = $this->apply($actor, $target, $input);
            $requestId = request()->attributes->get('authorization_request_id');
            try {
                request()->attributes->set('authorization_request_id', $review['nonce']);
                app(AuditService::class)->record($actor->id, 'authorization_access_applied', 'user', $saved->id, ['payload_hash' => $review['payload'], 'reviewed' => true]);
            } finally {
                request()->attributes->set('authorization_request_id', $requestId);
            }

            return ['id' => $saved->id, 'replayed' => false];
        }, 3);
    }

    private function apply(User $actor, ?User $target, array $input): User
    {
        $this->authorize($actor, $target);
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255'], 'phone' => ['required', 'string', 'max:30'],
            'status' => ['required', 'in:active,inactive'], 'password' => ['nullable', 'string', 'min:12', 'max:200'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'], 'client_id' => ['sometimes', 'nullable', 'integer', 'exists:clients,id'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'activate_scoped' => ['sometimes', 'boolean'],
            'denials' => ['sometimes', 'array'], 'denials.*' => ['string', 'in:'.implode(',', array_keys(PermissionCatalog::all()))],
            'grants' => ['sometimes', 'array', 'max:100'], 'grants.*' => ['array'],
            'revoke' => ['sometimes', 'array', 'max:100'], 'revoke.*.kind' => ['required', 'in:role,permission'], 'revoke.*.id' => ['required', 'integer', 'min:1'],
        ])->validate();
        $profile = collect($data)->only(['name', 'email', 'phone', 'status', 'password', 'reason', 'employee_id'])->all();
        if (! $target) {
            $profile['password'] = $profile['password'] ?? Str::random(64);
        }
        if (array_key_exists('denials', $data)) {
            $profile['denials'] = $data['denials'];
        }
        $saved = app(AuthorizationAdmin::class)->user($actor, $profile, $target?->id);
        $user = User::findOrFail($saved['id']);
        if (array_key_exists('client_id', $data)) {
            $current = DB::table('website_customer_links')->where('user_id', $user->id)->value('client_id');
            if ((int) $current !== (int) $data['client_id']) {
                app(AuthorizationService::class)->authorize($actor, 'customers.manage');
                app(WebsitePlatformService::class)->setCustomerAccess($actor, ['user_id' => $user->id, 'client_id' => $data['client_id']]);
            }
        }
        $assignments = app(AssignmentAdministration::class);
        // Add replacements before revoking old grants; the final technical recovery path remains valid.
        foreach ($data['grants'] ?? [] as $grant) {
            $assignments->grant($actor, $user, array_replace($grant, ['reason' => $data['reason']]));
        }
        foreach ($data['revoke'] ?? [] as $revoke) {
            $assignments->revoke($actor, $user, $revoke['kind'], $revoke['id'], $data['reason']);
        }
        if ($data['activate_scoped'] ?? false) {
            $assignments->activate($actor, $user, $data['reason']);
        }

        return $user->fresh();
    }
}
