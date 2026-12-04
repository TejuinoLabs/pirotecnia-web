<?php

namespace App\Presentation\Http\Controllers\API;

use App\Application\Employees\EventList\UseCases\CreateEventUseCase;
use App\Application\Employees\EventList\UseCases\EventDetailUseCase;
use App\Http\Controllers\Controller;
use App\Presentation\Http\Requests\CreateEventRequest;

class EventController extends Controller
{
    public function eventDetails(\Illuminate\Http\Request $request, int $id, EventDetailUseCase $eventDetailUseCase)
    {
        $global = app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize($request->user(), $id);
        $event = $eventDetailUseCase($id);

        return $global ? $event : app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational($event);
    }

    public function createEvent(CreateEventRequest $createEventRequest, CreateEventUseCase $createEventUseCase)
    {
        $event = $createEventUseCase($createEventRequest->all());

        return $event;
    }
}
