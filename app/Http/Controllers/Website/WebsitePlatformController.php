<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\WebsiteEventRequest;
use App\Services\Website\PublicWebsiteService;
use App\Services\Website\WebsitePlatformService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class WebsitePlatformController extends Controller
{
    public function requestForm(Request $request, PublicWebsiteService $website, WebsitePlatformService $platform)
    {
        $platform->pageView($request, 'event_request');
        if (app(\App\Services\Website\Organizer\CommercialContent::class)->available()) {
            return app(OrganizerController::class)->form($request);
        }

        return response()->view('public-site.event-request', ['site' => $website->published(), 'prefill' => $request->user()?->only(['name', 'phone', 'email']) ?? []])->header('X-Content-Type-Options', 'nosniff');
    }

    public function submit(Request $request, WebsitePlatformService $platform)
    {
        $record = $platform->submit($request);
        if ($request->expectsJson()) {
            return response()->json($this->confirmation($record, $platform), 201)->header('Cache-Control', 'no-store');
        }

        return redirect()->to($platform->trackingUrl($record))->with('status', 'Recibimos tu solicitud. Conserva este enlace para consultar su estado.');
    }

    public function confirmation(WebsiteEventRequest $record, WebsitePlatformService $platform): array
    {
        return ['url' => $platform->trackingUrl($record), 'confirmation' => ['folio' => 'EVT-'.str_pad((string) $record->id, 6, '0', STR_PAD_LEFT), 'status' => WebsitePlatformService::STATUSES[$record->status] ?? 'En revisión', 'occasion' => $record->details['occasion'], 'date' => $record->requested_date?->format('d/m/Y'), 'municipality' => $record->details['municipality'], 'preferred_contact' => $record->details['organizer']['preferred_contact'] ?? 'email']];
    }

    public function tracking(string $token, WebsitePlatformService $platform)
    {
        $record = $platform->tracked($token);
        $read = app(\App\Services\Security\EncryptedRecordReader::class)->read($record, ['details']);
        $organizerDetails = $read['readable'] ? $read['values']['details'] : [];
        $detailsUnavailable = ! $read['readable'];

        $eventStatus = $record->event_id ? DB::table('events')->where('id', $record->event_id)->value('status') : null;

        return response()->view('public-site.event-tracking', compact('record', 'eventStatus', 'organizerDetails', 'detailsUnavailable'))->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer']);
    }

    public function calendar(Request $request, WebsitePlatformService $platform)
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m'], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $month = Carbon::createFromFormat('!Y-m', $data['month'] ?? (! empty($data['date']) ? substr($data['date'], 0, 7) : now(config('public-website.timezone'))->format('Y-m')), config('public-website.timezone'));
        $availability = app(\App\Services\Website\PublicAvailability::class)->between($month, $month->copy()->endOfMonth());
        $platform->pageView($request, 'calendar');

        return response()->view('public-site.availability', compact('month', 'availability'))->header('Cache-Control', 'no-store');
    }

    public function availabilityData(Request $request)
    {
        $v = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $month = Carbon::createFromFormat('!Y-m', $v['month'], config('public-website.timezone'));

        return response()->json(['data' => app(\App\Services\Website\PublicAvailability::class)->between($month, $month->copy()->endOfMonth())])->header('Cache-Control', 'no-store');
    }

    public function portal(Request $request, WebsitePlatformService $platform)
    {
        $client = $platform->clientId($request->user());
        $requests = WebsiteEventRequest::where(function ($q) use ($request, $client) {
            $q->where('user_id', $request->user()->id);
            if ($client) {
                $q->orWhere('client_id', $client);
            }
        })->latest('id')->paginate(10, ['id', 'uuid', 'requested_date', 'status'], 'requests_page');
        $events = $platform->eventQuery($request->user())->orderByDesc('event_date')->paginate(10, ['id', 'event_date', 'status'], 'events_page');

        return response()->view('public-site.portal', compact('client', 'requests', 'events'))->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }

    public function event(Request $request, int $event, WebsitePlatformService $platform)
    {
        $event = $platform->eventQuery($request->user())->findOrFail($event);

        return response()->view('public-site.portal-event', compact('event'))->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }

    public function contract(Request $request, int $event, WebsitePlatformService $platform)
    {
        $event = $platform->eventQuery($request->user())->findOrFail($event);

        abort_if(in_array($event->status, ['draft', 'quote', 'quotation'], true), 404);

        return app(\App\Http\Controllers\Panel\EventController::class)->contractResponse($event->id);
    }
}
