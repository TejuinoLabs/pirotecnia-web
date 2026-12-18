<?php

namespace App\Services\Inventory;

use App\Models\User;

class InventoryAccess
{
    public function allows(User $user, string $permission, ?\App\Services\Authorization\AccessContext $context = null): bool
    {
        return app(\App\Services\Authorization\AuthorizationService::class)->allows($user, $permission, $context);
    }

    public function authorize(User $user, string $permission, ?\App\Services\Authorization\AccessContext $context = null): void
    {
        abort_unless($this->allows($user, $permission, $context), 403, 'No tienes permiso para esta operación.');
    }
}
