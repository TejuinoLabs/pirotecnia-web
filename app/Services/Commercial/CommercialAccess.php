<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Support\Facades\DB;

class CommercialAccess
{
    public function staff(User $user, string $permission): bool
    {
        return app(InventoryAccess::class)->allows($user, 'commercial.'.$permission);
    }

    public function accounts(User $user)
    {
        abort_unless($user->status === 'active', 403);

        return DB::table('commercial_accounts')->when(! $this->staff($user, 'view_all'), fn ($q) => $q->whereIn('id', DB::table('commercial_members')->where('user_id', $user->id)->where('active', true)->select('account_id')));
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
        $member = $user->status === 'active' && DB::table('commercial_members')->where('user_id', $user->id)->where('active', true)->exists();
        $available = $member || $this->staff($user, 'view_all');
        $admin = array_intersect($user->roles()->pluck('name')->merge([$user->role?->name])->all(), ['root', 'admin']);

        return ['commercial_access' => $available, 'commercial_only' => $available && ! $admin && ! DB::table('employees')->where('user_id', $user->id)->where('status', 'active')->exists()];
    }
}
