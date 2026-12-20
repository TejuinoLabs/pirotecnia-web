<?php

namespace App\Services\Performance;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class EventPdfCache
{
    public function store(int $eventId, string $fingerprint, callable $render, bool $operational = false, bool $redacted = false): string
    {
        $path = ($operational ? ($redacted ? 'event-pdfs/operational-basic/event_' : 'event-pdfs/operational/event_') : 'event-pdfs/event_').$eventId.'.pdf';
        $key = 'event-pdf:'.$eventId.($operational ? ($redacted ? ':operational:basic' : ':operational') : '');
        $disk = Storage::disk('local');
        $isFresh = fn () => Cache::get($key) === $fingerprint && $disk->exists($path);
        if (! $isFresh()) {
            Cache::lock($key.':lock', 60)->block(15, function () use ($key, $fingerprint, $path, $render, $disk, $isFresh) {
                if ($isFresh()) {
                    return;
                }
                if (! $disk->put($path, $render())) {
                    throw new \RuntimeException('No se pudo guardar el PDF del evento.');
                }
                Cache::put($key, $fingerprint, now()->addSeconds(config('performance.pdf_cache_seconds')));
            });
        }

        return route('event.pdf', ['id' => $eventId]);
    }

    public function download(int $eventId, bool $operational = false, bool $redacted = false)
    {
        $path = ($operational ? ($redacted ? 'event-pdfs/operational-basic/event_' : 'event-pdfs/operational/event_') : 'event-pdfs/event_').$eventId.'.pdf';
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'evento-'.$eventId.'.pdf', ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
