<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Support\Facades\DB;

class CommercialAccess
{
    public function staff(User $user, string $permission): bool
    {
        $context = app(\App\Services\Authorization\NavigationContext::class)->key($user);
        if ($context === 'personal' || str_starts_with($context ?? '', 'commercial_account:')) {
            return false;
        }

        return app(InventoryAccess::class)->allows($user, 'commercial.'.$permission);
    }

    public function accounts(User $user, bool $allContexts = false)
    {
        abort_unless($user->status === 'active', 403);

        $context = $allContexts ? null : app(\App\Services\Authorization\NavigationContext::class)->key($user);
        $staff = $allContexts ? app(InventoryAccess::class)->allows($user, 'commercial.view_all') : $this->staff($user, 'view_all');

        return DB::table('commercial_accounts')->when($context === 'personal', fn ($q) => $q->whereRaw('1 = 0'))->when(str_starts_with($context ?? '', 'commercial_account:'), fn ($q) => $q->where('id', (int) substr($context, 19)))->when(! $staff, fn ($q) => $q->whereIn('id', DB::table('commercial_members')->where('user_id', $user->id)->where('active', true)->select('account_id')));
    }

    public function account(User $user, int $id, bool $lock = false): object
    {
        // Lock before permission reads establish a MySQL repeatable-read snapshot.
        if ($lock) {
            DB::table('commercial_accounts')->where('id', $id)->lockForUpdate()->first();
        }
        $q = $this->accounts($user)->where('id', $id);
        $account = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($account, 404);

        return $account;
    }

    public function authorize(User $user, int $account, string $ability): void
    {
        $this->account($user, $account);
        if ($this->staff($user, $ability)) {
            return;
        }
        $column = match ($ability) {
            'report' => 'can_report', 'receive' => 'can_receive', default => null
        };
        abort_unless($column && DB::table('commercial_members')->where('account_id', $account)->where('user_id', $user->id)->where('active', true)->where($column, true)->lockForUpdate()->first() !== null, 403, 'No tienes permiso para esta operación comercial.');
    }

    public function capture(User $user, int $account): void
    {
        $this->account($user, $account);
        if ($this->staff($user, 'report')) {
            return;
        }
        abort_unless(DB::table('commercial_members')->where('account_id', $account)->where('user_id', $user->id)->where('active', true)->where(fn ($q) => $q->where('can_report', true)->orWhere('can_receive', true))->exists(), 403);
    }

    public function capabilities(User $user): array
    {
        $context = app(\App\Services\Authorization\NavigationContext::class)->key($user);
        if (str_starts_with($context ?? '', 'commercial_account:')) {
            return ['commercial_access' => $this->accounts($user)->exists(), 'commercial_only' => true];
        }
        $member = $user->status === 'active' && DB::table('commercial_members')->where('user_id', $user->id)->where('active', true)->exists();
        $available = $member || $this->staff($user, 'view_all');
        $admin = array_intersect($user->roles()->pluck('name')->merge([$user->role?->name])->all(), ['root', 'admin']);

        return ['commercial_access' => $available, 'commercial_only' => $available && ! $admin && ! DB::table('employees')->where('user_id', $user->id)->where('status', 'active')->exists()];
    }
}
