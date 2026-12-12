<?php

namespace App\Services\Website;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class WebsiteCommunity
{
    public function grant(User $actor, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
        $data = Validator::make($input, ['client_id' => ['required', 'integer', 'exists:clients,id'], 'level' => ['required', Rule::in(app(WebsiteSettings::class)->read()['configuration']['recognition_levels'])], 'service_benefit' => ['required', 'string', 'max:2000'], 'criteria_reference' => ['required', 'string', 'max:2000'], 'starts_on' => ['required', 'date_format:Y-m-d'], 'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'], 'service_only_confirmed' => ['required', 'accepted']])->validate();
        DB::transaction(function () use ($actor, $data) {
            DB::table('clients')->where('id', $data['client_id'])->lockForUpdate()->firstOrFail();
            $id = DB::table('website_recognitions')->insertGetId(collect($data)->except('service_only_confirmed')->all() + ['approved_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'website.community.granted', 'website_recognition', $id, ['client_id' => $data['client_id'], 'level' => $data['level'], 'starts_on' => $data['starts_on'], 'expires_on' => $data['expires_on'] ?? null]);
            app(WebsiteNotifications::class)->customer($data['client_id'], 'benefit:'.$id, 'benefit', 'Tienes un reconocimiento autorizado', '/mi-cuenta?section=benefits');
        });
    }

    public function revoke(User $actor, int $id): void
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
        DB::transaction(function () use ($actor, $id) {
            $row = DB::table('website_recognitions')->where('id', $id)->lockForUpdate()->firstOrFail();
            DB::table('website_recognitions')->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'website.community.revoked', 'website_recognition', $id, ['client_id' => $row->client_id]);
        });
    }

    public function own(User $user)
    {
        $date = now(config('public-website.timezone'))->toDateString();

        return DB::table('website_recognitions')->where('client_id', app(WebsitePlatformService::class)->clientId($user) ?? 0)->whereNull('revoked_at')->where('starts_on', '<=', $date)->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', $date))->orderByDesc('id')->get(['level', 'service_benefit', 'starts_on', 'expires_on']);
    }
}
