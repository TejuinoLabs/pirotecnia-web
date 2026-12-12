<?php

namespace App\Services\Website;

use App\Models\Event;
use App\Models\User;
use App\Models\WebsiteEventRequest;
use App\Services\Authorization\AuthorizationService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Approval reuses the administrative event form; requests never create operational events by themselves. */
class WebsiteEventApproval
{
    public const PENDING = ['received', 'pending_assignment', 'assigned', 'reviewing', 'quotation_in_progress', 'pending_confirmation'];

    public function pending(): Builder
    {
        return WebsiteEventRequest::whereNull('event_id')->whereIn('status', self::PENDING)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function prepare(User $actor, int $id): WebsiteEventRequest
    {
        app(AuthorizationService::class)->authorize($actor, 'events.manage');

        return $this->pending()->findOrFail($id);
    }

    public function approve(User $actor, int $id, int $revision, Closure $create): Event
    {
        app(AuthorizationService::class)->authorize($actor, 'events.manage');

        return DB::transaction(function () use ($actor, $id, $revision, $create) {
            $request = $this->pending()->whereKey($id)->lockForUpdate()->first();
            abort_unless($request && $request->revision === $revision, 409, 'La solicitud cambió o ya fue atendida. Recarga Eventos.');
            $event = $create();
            abort_unless($event->status === 'confirmed', 422, 'El evento debe quedar confirmado antes de aprobar la solicitud.');
            app(WebsitePlatformService::class)->review($actor, $id, ['revision' => $revision, 'status' => 'confirmed', 'event_id' => $event->id]);

            return $event;
        });
    }

    public function reject(User $actor, int $id, int $revision): void
    {
        app(AuthorizationService::class)->authorize($actor, 'events.manage');
        DB::transaction(function () use ($actor, $id, $revision) {
            $request = $this->pending()->whereKey($id)->lockForUpdate()->first();
            abort_unless($request && $request->revision === $revision, 409, 'La solicitud cambió o ya fue atendida. Recarga Eventos.');
            app(WebsitePlatformService::class)->review($actor, $id, ['revision' => $revision, 'status' => 'rejected']);
        });
    }
}
