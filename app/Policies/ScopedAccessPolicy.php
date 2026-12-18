<?php

namespace App\Policies;

use App\Models\User;
use App\Services\Authorization\AccessContext;
use App\Services\Authorization\AuthorizationService;

/** Server policies pass a context derived from the resource they have loaded. */
class ScopedAccessPolicy
{
    public function act(User $user, string $permission, AccessContext $context): bool
    {
        return app(AuthorizationService::class)->allows($user, $permission, $context);
    }
}
