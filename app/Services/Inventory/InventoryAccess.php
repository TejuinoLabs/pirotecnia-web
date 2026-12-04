<?php

namespace App\Services\Inventory;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class InventoryAccess
{
    public function allows(User $user, string $permission): bool
    {
        return app(\App\Services\Authorization\AuthorizationService::class)->allows($user, $permission);
    }

    public function authorize(User $user, string $permission): void
    {
        abort_unless($this->allows($user, $permission), 403, 'No tienes permiso para esta operación.');
    }
}
