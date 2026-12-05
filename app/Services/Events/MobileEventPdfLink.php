<?php

namespace App\Services\Events;

use App\Core\UseCases\Events\GetEvent;
use App\Models\User;
use App\Services\AuthorizationScopes\EventResourceAccess;
use App\Services\Performance\EventPdfCache;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

class MobileEventPdfLink
{
    public function url(User $actor, int $eventId): string
    {
        $global = app(EventResourceAccess::class)->authorize($actor, $eventId);
        $payload = json_encode(['purpose' => 'mobile-event-pdf:v1', 'event' => $eventId, 'actor' => $actor->id, 'scope' => $global ? 'full' : 'operational'], JSON_THROW_ON_ERROR);
        $token = rtrim(strtr(Crypt::encryptString($payload), '+/', '-_'), '=');

        return route('events.pdf.mobile', ['token' => $token]);
    }

    public function response(string $token, bool $download = false)
    {
        abort_unless(strlen($token) >= 80 && strlen($token) <= 2048 && preg_match('/^[A-Za-z0-9_-]+$/D', $token), 404);
        try {
            $data = json_decode(Crypt::decryptString(strtr($token, '-_', '+/')), true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(404);
        }
        abort_unless(is_array($data) && ($data['purpose'] ?? null) === 'mobile-event-pdf:v1' && is_int($data['event'] ?? null) && is_int($data['actor'] ?? null) && in_array($data['scope'] ?? null, ['full', 'operational'], true), 404);
        $actor = User::find($data['actor']);
        abort_unless($actor, 403);
        $global = app(EventResourceAccess::class)->authorize($actor, $data['event']);
        abort_unless($data['scope'] !== 'full' || $global, 403);
        $event = app(GetEvent::class)->execute($data['event']);
        abort_unless($event, 404);
        $operational = $data['scope'] === 'operational';
        app(EventPdfDocument::class)->store($event, $operational);
        $response = app(EventPdfCache::class)->download($data['event'], $operational);
        $response->headers->set('Content-Disposition', ($download ? 'attachment' : 'inline').'; filename="evento.pdf"');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        return $response;
    }
}
