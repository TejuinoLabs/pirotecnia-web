<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Panel\EventController;
use App\Services\Events\PublicContractLink;

class PublicEventContractController extends Controller
{
    public function __invoke(string $token, PublicContractLink $links)
    {
        return app(EventController::class)->contractResponse($links->eventId($token));
    }

    public function legacy(string $id, PublicContractLink $links)
    {
        $eventId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_unless($eventId && \App\Models\Event::whereKey($eventId)->exists(), 404);

        return redirect()->away($links->url($eventId), 302)->withHeaders([
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }
}
