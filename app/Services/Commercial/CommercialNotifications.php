<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\Mobile\MobileNotificationService;
use Illuminate\Support\Facades\DB;

class CommercialNotifications
{
    public function send(int $account, int $operation, string $action): void
    {
        $memberIds = DB::table('commercial_members')->where('account_id', $account)->where('active', true)->pluck('user_id');
        $staff = User::where('status', 'active')->where(function ($q) {
            $q->whereHas('role', fn ($r) => $r->whereIn('name', ['root', 'admin', 'finance']))->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['root', 'admin', 'finance']))->orWhereIn('id', DB::table('inventory_permissions')->where('permission', 'commercial.view_all')->select('user_id'));
        })->pluck('id');
        foreach (User::where('status', 'active')->whereIn('id', $memberIds->merge($staff)->unique())->get() as $user) {
            if (! app(CommercialAccess::class)->accounts($user)->where('id', $account)->exists()) {
                continue;
            }
            $uuid = \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'commercial:'.$account.':'.$operation.':'.$action.':'.$user->id)->toString();
            app(MobileNotificationService::class)->commercial($user, $uuid, $account, $operation, $action);
        }
    }
}
