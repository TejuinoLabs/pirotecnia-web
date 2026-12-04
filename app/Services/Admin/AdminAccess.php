<?php

namespace App\Services\Admin;

use App\Models\User;

class AdminAccess
{
    public function isRoot(User $user): bool
    {
        return app(\App\Services\Authorization\AuthorizationService::class)->roles($user)->contains('name', 'root');
    }

    public function authorize(User $user, string $permission = 'platform.admin'): void
    {
        app(\App\Services\Authorization\AuthorizationService::class)->authorize($user, $permission);
    }
}
