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

        $data = $global ? $event->toArray() : app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational($event);
        $url = app(\App\Services\Events\MobileEventPdfLink::class)->url($request->user(), $id);
        $source = app(\App\Core\UseCases\Events\GetEvent::class)->execute($id);
        abort_unless($source, 404);
        $summary = app(\App\Services\Events\EventCollectionSummary::class)->forEvent($source);

        return array_merge($data, ['collection_summary' => $summary, 'pdf_url' => $url, 'pdfUrl' => $url]);
    }

    public function createEvent(CreateEventRequest $createEventRequest, CreateEventUseCase $createEventUseCase)
    {
        $event = $createEventUseCase($createEventRequest->all());

        return $event;
    }
}
