<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Cashier\PosAccess;

final class PaymentIntegrationAccess
{
    public const PERMISSIONS = ['payments.accounts.link', 'payments.accounts.disconnect', 'payments.accounts.switch', 'payments.terminals.manage', 'payments.terminals.assign', 'payments.transactions.view', 'payments.initiate', 'payments.cancel', 'payments.refunds.authorize', 'payments.reconcile'];

    public function admin(User $actor, string $permission): void
    {
        $auth = app(AuthorizationService::class);
        abort_unless($actor->status === 'active' && app(PosAccess::class)->internal($actor) && $auth->allows($actor, 'settings.manage') && $auth->allows($actor, $permission), 403);
    }

    public function at(User $actor, string $permission, int $location): void
    {
        abort_unless($actor->status === 'active' && app(PosAccess::class)->at($actor, $permission, $location), 403);
    }
}
