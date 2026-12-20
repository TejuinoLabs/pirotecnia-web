<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Events\EventChanges;
use Illuminate\Http\Request;

class EventChangeController extends Controller
{
    public function show(Request $request, int $event, EventChanges $changes)
    {
        return response()->json($changes->view($request->user(), $event))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $event, EventChanges $changes)
    {
        return response()->json(['data' => $changes->submit($request->user(), $event, $request->all()), 'operation_id' => $request->input('request_id')], 201)->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, int $event, int $change, EventChanges $changes)
    {
        $request->validate(['request_id' => ['required', 'uuid']]);

        $changes->authorizeReview($request->user(), $event, $change);
        $result = app(\App\Services\Inventory\IdempotencyService::class)->run($request->user()->id, $request->input('request_id'), 'event-change:'.$event.':'.$change.':review', $request->all(), fn () => $changes->review($request->user(), $event, $change, $request->all()), conflictStatus: 409);

        return response()->json(['data' => $result, 'operation_id' => $request->input('request_id')])->header('Cache-Control', 'private, no-store');
    }
}
