<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;

final class PosAccountAccess
{
    public const ACTIONS = ['create', 'view_own', 'view_branch', 'edit_own', 'edit_others', 'checkout', 'queue', 'transfer', 'move', 'merge', 'split', 'cancel', 'tokens', 'audit'];

    public function at(User $actor, string $action, ?int $location): bool
    {
        if ($actor->status !== 'active') {
            return false;
        }
        $access = app(PosAccess::class);
        if (! $access->internal($actor)) {
            return false;
        }
        if ($location) {
            return $access->at($actor, 'pos.accounts.'.$action, $location);
        }
        if (app(AuthorizationService::class)->allows($actor, 'pos.accounts.'.$action)) {
            return true;
        }
        if (! in_array($action, ['create', 'view_own', 'edit_own', 'checkout', 'move', 'merge', 'split', 'cancel'], true)) {
            return false;
        }

        return app(CashierService::class)->locations($actor)->pluck('id')->contains(fn ($id) => $access->at($actor, 'pos.accounts.'.$action, (int) $id));
    }

    public function allows(User $actor, object $draft, string $action = 'view'): bool
    {
        $location = $draft->location_id ? (int) $draft->location_id : null;
        $own = (int) $draft->owner_id === (int) $actor->id;
        $state = PosAccountState::of($draft);
        if ($action === 'view') {
            return ($own && $this->at($actor, 'view_own', $location))
                || $this->at($actor, 'view_branch', $location)
                || (in_array($state, [PosAccountState::Ready, PosAccountState::CheckingOut], true) && $this->at($actor, 'queue', $location));
        }
        if ($action === 'audit') {
            return $this->allows($actor, $draft) && $this->at($actor, 'audit', $location);
        }
        if ($action === 'checkout') {
            return $this->at($actor, 'checkout', $location)
                && ($own || $this->at($actor, 'edit_others', $location) || ($draft->ready_at && $this->at($actor, 'queue', $location)));
        }

        return ($own ? $this->at($actor, 'edit_own', $location) : $this->at($actor, 'edit_others', $location))
            && ($action === 'edit' || $this->at($actor, $action, $location));
    }

    public function authorize(User $actor, object $draft, string $action = 'view'): void
    {
        abort_unless($this->allows($actor, $draft, $action), 404, 'La cuenta no está disponible para esta acción y ámbito.');
    }
}
