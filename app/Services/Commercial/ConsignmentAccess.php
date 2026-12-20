<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\Authorization\AccessContext;
use App\Services\Authorization\AuthorizationService;
use App\Services\Authorization\NavigationContext;
use Illuminate\Support\Facades\DB;

final class ConsignmentAccess
{
    public const ACTIONS = ['view', 'create', 'deliver', 'restock', 'payment', 'payment.approve', 'overpay', 'return', 'return.approve', 'return.credit', 'price', 'price.pending', 'cut.partial', 'cut.final', 'refund.authorize', 'refund.execute', 'reverse', 'reopen', 'reports', 'audit'];

    public function allows(User $actor, string $action, object $account): bool
    {
        $auth = app(AuthorizationService::class);
        $context = app(NavigationContext::class)->key($actor);
        if ($context === 'personal' || str_starts_with($context ?? '', 'commercial_account:')) {
            return false; // Membership is read-only, never an internal write capability.
        }
        if (str_starts_with($context ?? '', 'sale_location:') && (int) substr($context, 14) !== (int) $account->pos_location_id) {
            return false;
        }
        $permission = 'consignments.'.$action;

        return $auth->scoped($actor)
            ? $auth->allows($actor, $permission, new AccessContext('sale_location', (int) $account->pos_location_id)) || ((int) $account->id > 0 && $auth->allows($actor, $permission, new AccessContext('commercial_account', (int) $account->id)))
            : $auth->allows($actor, $permission);
    }

    public function authorize(User $actor, string $action, object $account): void
    {
        abort_unless($this->allows($actor, $action, $account), 403, 'Falta la facultad consignments.'.$action.' en esta cuenta o sucursal.');
    }

    public function readable(User $actor, object $account): bool
    {
        if (DB::table('user_permission_denials')->where('user_id', $actor->id)->where('permission', 'consignments.view')->exists()) {
            return false;
        }
        if ($this->allows($actor, 'view', $account)) {
            return true;
        }
        if ($actor->status !== 'active') {
            return false;
        }
        $context = app(NavigationContext::class)->key($actor);
        if (str_starts_with($context ?? '', 'commercial_account:') && (int) substr($context, 19) !== (int) $account->id) {
            return false;
        }
        $client = app(\App\Services\Website\WebsitePlatformService::class)->clientId($actor);
        if ($context === 'personal') {
            return $client && (int) $account->client_id === $client;
        }

        return ($client && (int) $account->client_id === $client) || DB::table('commercial_members')->where('account_id', $account->id)->where('user_id', $actor->id)->where('active', true)->exists();
    }
}
