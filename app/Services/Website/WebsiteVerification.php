<?php

namespace App\Services\Website;

use App\Jobs\Website\SendVerificationCode;
use App\Models\User;
use App\Models\WebsiteEventRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WebsiteVerification
{
    public function identity(string $value): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($value)), config('app.key'));
    }

    public function issue(string $purpose, string $email, ?string $reference = null, ?User $user = null): string
    {
        abort_unless(in_array($purpose, ['guest_tracking', 'email_verification', 'promotion_identity'], true), 422);
        $email = mb_strtolower(trim($email));
        $identity = $this->identity($purpose.'|'.$email.'|'.($reference ?? $user?->id));

        return DB::transaction(function () use ($purpose, $email, $reference, $user, $identity) {
            // Serialize per identity without relying on an in-memory cooldown.
            DB::table('website_verification_cooldowns')->insertOrIgnore(['identity_hash' => $identity, 'next_allowed_at' => now()]);
            $limit = DB::table('website_verification_cooldowns')->where('identity_hash', $identity)->lockForUpdate()->first();
            if ($limit->challenge_id && now()->lt($limit->next_allowed_at)) {
                return $limit->challenge_id;
            }
            $request = null;
            $valid = false;
            if ($purpose === 'guest_tracking' && preg_match('/^EVT-0*([1-9][0-9]*)$/Di', trim($reference ?? ''), $match)) {
                $request = WebsiteEventRequest::find((int) $match[1]);
                $valid = $request && ! empty($request->contact['email']) && hash_equals($this->identity($request->contact['email']), $this->identity($email));
            } elseif ($purpose === 'promotion_identity') {
                $valid = true;
            } elseif ($purpose === 'email_verification') {
                $valid = $user && ! $user->email_verified_at && hash_equals($this->identity($user->email), $this->identity($email));
            }
            $id = (string) Str::uuid();
            $code = (string) random_int(100000, 999999);
            DB::table('website_verifications')->insert([
                'id' => $id, 'purpose' => $purpose, 'identity_hash' => $identity,
                'request_id' => $valid ? $request?->id : null, 'user_id' => $valid ? $user?->id : null,
                'delivery' => $valid ? Crypt::encryptString(json_encode(['email' => $email, 'code' => $code], JSON_THROW_ON_ERROR)) : null,
                'secret_hash' => $this->identity($id.'|'.$purpose.'|'.$code), 'attempts' => 0,
                'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('website_verification_cooldowns')->where('identity_hash', $identity)->update(['challenge_id' => $id, 'next_allowed_at' => now()->addSeconds(60)]);
            if ($valid) {
                SendVerificationCode::dispatch($id)->afterCommit();
            }

            return $id;
        }, 3);
    }

    public function consume(string $id, string $code, string $purpose): ?object
    {
        return DB::transaction(function () use ($id, $code, $purpose) {
            $row = DB::table('website_verifications')->where('id', $id)->lockForUpdate()->first();
            if (! $row || $row->purpose !== $purpose || $row->used_at || now()->gte($row->expires_at) || $row->attempts >= 5) {
                return null;
            }
            DB::table('website_verifications')->where('id', $id)->increment('attempts');
            if (! preg_match('/^[0-9]{6}$/D', $code) || ! hash_equals($row->secret_hash, $this->identity($id.'|'.$purpose.'|'.$code)) || (! $row->request_id && ! $row->user_id && $purpose !== 'promotion_identity')) {
                return null;
            }
            DB::table('website_verifications')->where('id', $id)->update(['used_at' => now(), 'delivery' => null, 'updated_at' => now()]);

            return $row;
        });
    }
}
