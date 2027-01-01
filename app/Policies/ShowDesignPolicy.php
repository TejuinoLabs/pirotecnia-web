<?php

namespace App\Policies;

use App\Models\ShowDesign;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Authorization\EventAccess;

class ShowDesignPolicy
{
    public function viewAny(User $actor): bool
    {
        return app(AuthorizationService::class)->allows($actor, 'shows.view');
    }

    public function create(User $actor): bool
    {
        return $this->viewAny($actor) && app(AuthorizationService::class)->allows($actor, 'shows.manage');
    }

    public function view(User $actor, ShowDesign $design): bool
    {
        return $this->viewAny($actor)
            && (! $design->event_id || app(EventAccess::class)->allows($actor, 'events.view', $design->event_id) || app(EventAccess::class)->allows($actor, 'events.view_assigned', $design->event_id))
            && (! $design->package_id || app(AuthorizationService::class)->allows($actor, 'packages.view'));
    }

    public function update(User $actor, ShowDesign $design): bool
    {
        return $this->view($actor, $design) && $this->create($actor);
    }

    public function approve(User $actor, ShowDesign $design): bool
    {
        return $this->update($actor, $design) && app(AuthorizationService::class)->allows($actor, 'shows.approve');
    }

    public function manageEffects(User $actor): bool
    {
        return $this->viewAny($actor) && app(AuthorizationService::class)->allows($actor, 'shows.effects.manage');
    }
}
