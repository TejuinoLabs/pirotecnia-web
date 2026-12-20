<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Events\EventChanges;
use App\Services\Inventory\IdempotencyService;
use Illuminate\Http\Request;

class EventChangeController extends Controller
{
    public function show(Request $request, int $event, EventChanges $changes)
    {
        return view('panel.events.changes', ['state' => $changes->view($request->user(), $event)]);
    }

    public function store(Request $request, int $event, EventChanges $changes)
    {
        $changes->submit($request->user(), $event, $request->all());

        return back()->with('status', 'Solicitud registrada para revisión independiente.');
    }

    public function update(Request $request, int $event)
    {
        $request->validate(['request_id' => ['required', 'uuid'], 'payload' => ['required', 'array']]);
        $service = app(\App\Services\Admin\AdminEventService::class);
        $service->authorizeUpdate($event, $request->input('payload'), $request->user()->id);
        app(IdempotencyService::class)->run($request->user()->id, $request->input('request_id'), 'event-edit:'.$event, $request->all(), fn () => $service->update($event, $request->input('payload'), $request->user()->id));

        return back()->with('status', 'Cambios guardados.');
    }

    public function review(Request $request, int $event, int $change, EventChanges $changes)
    {
        $changes->review($request->user(), $event, $change, $request->all());

        return back()->with('status', 'Revisión registrada.');
    }
}
