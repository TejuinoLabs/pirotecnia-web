<?php

namespace App\Services\Authorization;

use App\Models\User;
use App\Notifications\AccessInvitation;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AccessInvitations
{
    public function issue(User $actor, User $target, array $input): array
    {
        app(AuthorizationAdmin::class)->assertCanManage($actor, $target);
        $data = Validator::make($input, ['reason' => ['required', 'string', 'min:5', 'max:1000'], 'activate_on_accept' => ['required', 'boolean']])->validate();

        return DB::transaction(function () use ($actor, $target, $data) {
            DB::table('roles')->orderBy('id')->lockForUpdate()->get();
            $target = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            app(AuthorizationAdmin::class)->assertCanManage($actor, $target);
            if ($data['activate_on_accept']) {
                app(AuthorizationService::class)->authorize($actor, 'users.deactivate');
            }
            DB::table('access_invitations')->where('user_id', $target->id)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by' => $actor->id, 'updated_at' => now()]);
            $id = (string) Str::uuid();
            $token = Str::random(64);
            $expires = now()->utc()->addHours(48);
            DB::table('access_invitations')->insert(['id' => $id, 'user_id' => $target->id, 'invited_by' => $actor->id,
                'token_hash' => hash('sha256', $token), 'email_hash' => hash('sha256', mb_strtolower($target->email)), 'activate_on_accept' => $data['activate_on_accept'],
                'expires_at' => $expires, 'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'authorization_invitation_issued', 'user', $target->id, ['invitation_id' => $id, 'expires_at' => $expires->toIso8601String(), 'activate_on_accept' => $data['activate_on_accept'], 'reason' => $data['reason']]);
            $url = rtrim(config('app.url'), '/').route('access.invitation.show', ['invitation' => $id, 'token' => $token], false);
            DB::afterCommit(fn () => $target->notify(new AccessInvitation($url)));

            return ['id' => $id, 'expires_at' => $expires->toIso8601String(), 'delivery' => 'mail'];
        }, 3);
    }

    public function revoke(User $actor, User $target, string $id, string $reason): void
    {
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:5', 'max:1000']])->validate();
        DB::transaction(function () use ($actor, $target, $id, $reason) {
            DB::table('roles')->orderBy('id')->lockForUpdate()->get();
            User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            app(AuthorizationAdmin::class)->assertCanManage($actor, $target);
            $invitation = DB::table('access_invitations')->where('id', $id)->where('user_id', $target->id)->lockForUpdate()->first();
            abort_unless($invitation, 404);
            if ($invitation->accepted_at || $invitation->revoked_at) {
                return;
            }
            DB::table('access_invitations')->where('id', $id)->update(['revoked_at' => now(), 'revoked_by' => $actor->id, 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'authorization_invitation_revoked', 'user', $target->id, ['invitation_id' => $id, 'reason' => $reason]);
        }, 3);
    }

    private function valid(object $invitation, string $token, User $user): void
    {
        abort_unless(strlen($token) === 64 && hash_equals($invitation->token_hash, hash('sha256', $token)) && ! $invitation->accepted_at && ! $invitation->revoked_at
            && $invitation->expires_at > now()->utc()->format('Y-m-d H:i:s') && hash_equals($invitation->email_hash, hash('sha256', mb_strtolower($user->email))), 410, 'La invitación ya no está disponible. Solicita una nueva.');
    }

    public function inspect(string $id, string $token): array
    {
        $invitation = DB::table('access_invitations')->where('id', $id)->first();
        abort_unless($invitation, 410, 'La invitación ya no está disponible. Solicita una nueva.');
        $user = User::findOrFail($invitation->user_id);
        $this->valid($invitation, $token, $user);

        return ['name' => $user->name, 'id' => $id, 'token' => $token];
    }

    public function accept(string $id, array $input): User
    {
        $data = Validator::make($input, ['token' => ['required', 'string', 'size:64'], 'password' => ['required', 'string', 'min:12', 'max:200', 'confirmed']])->validate();

        return DB::transaction(function () use ($id, $data) {
            DB::table('roles')->orderBy('id')->lockForUpdate()->get();
            $reference = DB::table('access_invitations')->where('id', $id)->first();
            abort_unless($reference, 410, 'La invitación ya no está disponible.');
            $user = User::whereKey($reference->user_id)->lockForUpdate()->firstOrFail();
            $invitation = DB::table('access_invitations')->where('id', $id)->lockForUpdate()->first();
            $this->valid($invitation, $data['token'], $user);
            $actor = User::findOrFail($invitation->invited_by);
            app(AuthorizationAdmin::class)->assertCanManage($actor, $user);
            abort_unless($user->status === 'active' || $invitation->activate_on_accept, 403, 'Solicita al administrador la reactivación de tu cuenta.');
            if ($user->status !== 'active') {
                app(AuthorizationService::class)->authorize($actor, 'users.deactivate');
            }
            $before = ['status' => $user->status];
            $user->password = $data['password'];
            $user->forceFill(['status' => 'active', 'email_verified_at' => now()])->save();
            DB::table('access_invitations')->where('id', $id)->update(['accepted_at' => now(), 'updated_at' => now()]);
            app(SessionRevocation::class)->revoke($user);
            app(AuditService::class)->record($user->id, 'authorization_invitation_accepted', 'user', $user->id, ['invitation_id' => $id, 'authorized_by' => $actor->id, 'status' => 'active'], $before);

            return $user->fresh();
        }, 3);
    }
}
