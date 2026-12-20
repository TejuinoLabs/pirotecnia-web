<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Call inside an authorized user transaction; works with every web session driver. */
class SessionRevocation
{
    public function revoke(User $user): array
    {
        $changes = ['remember_token' => Str::random(60)];
        if (Schema::hasColumn('users', 'session_version')) {
            $changes['session_version'] = DB::raw('session_version + 1');
        }
        DB::table('users')->where('id', $user->id)->update($changes);
        $tokens = collect();
        if (Schema::hasTable('oauth_access_tokens')) {
            $tokens = DB::table('oauth_access_tokens')->where('user_id', $user->id)->pluck('id');
            DB::table('oauth_access_tokens')->whereIn('id', $tokens)->update(['revoked' => true]);
            if (Schema::hasTable('oauth_refresh_tokens')) {
                DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens)->update(['revoked' => true]);
            }
        }
        $sessions = Schema::hasTable('sessions') ? DB::table('sessions')->where('user_id', $user->id)->delete() : 0;
        if (Schema::hasTable('access_invitations')) {
            DB::table('access_invitations')->where('user_id', $user->id)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        }

        return ['tokens_revoked' => $tokens->count(), 'stored_sessions_deleted' => $sessions];
    }
}
