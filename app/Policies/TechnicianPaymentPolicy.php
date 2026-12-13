<?php

namespace App\Policies;

use App\Models\TechnicianPayment;
use App\Models\User;
use App\Services\Inventory\InventoryAccess;
use App\Services\Technicians\EarningsService;

class TechnicianPaymentPolicy
{
    public function view(User $user, TechnicianPayment $payment): bool
    {
        return app(InventoryAccess::class)->allows($user, 'technicians.view');
    }

    public function viewOwn(User $user, TechnicianPayment $payment): bool
    {
        return in_array($payment->employee_id, app(EarningsService::class)->ownEmployeeIds($user));
    }

    public function create(User $user): bool
    {
        return app(InventoryAccess::class)->allows($user, 'technicians.pay');
    }

    public function reverse(User $user, TechnicianPayment $payment): bool
    {
        return app(InventoryAccess::class)->allows($user, 'technicians.reverse');
    }

    public function delete(User $user, TechnicianPayment $payment): bool
    {
        return false;
    }

    public function update(User $user, TechnicianPayment $payment): bool
    {
        return false;
    }
}
