<?php

namespace App\Services\Website;

use App\Models\Event;
use App\Models\WebsiteEventRequest;
use Illuminate\Support\Facades\DB;

/** Poll canonical events: legacy event transitions include query-builder writes. */
class WebsiteEventNotices
{
    public function run(): int
    {
        $processed = 0;
        Event::whereIn('id', DB::table('website_event_access')->select('event_id'))->orderBy('id')->chunkById(100, function ($events) use (&$processed) {
            foreach ($events as $event) {
                DB::transaction(function () use ($event, &$processed) {
                    $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
                    DB::table('website_event_notice_states')->insertOrIgnore(['event_id' => $event->id, 'status' => $event->status, 'created_at' => now(), 'updated_at' => now()]);
                    $state = DB::table('website_event_notice_states')->where('event_id', $event->id)->lockForUpdate()->first();
                    $clients = DB::table('website_event_access')->where('event_id', $event->id)->pluck('client_id');
                    if ($state->status !== $event->status) {
                        $revision = $state->revision + 1;
                        DB::table('website_event_notice_states')->where('event_id', $event->id)->update(['status' => $event->status, 'revision' => $revision, 'updated_at' => now()]);
                        foreach ($clients as $client) {
                            app(WebsiteNotifications::class)->customer($client, 'event-state:'.$event->id.':'.$revision, 'event_status', 'El estado de tu evento cambió', '/mi-cuenta/eventos/'.$event->id);
                        }
                        $status = ['confirmed' => 'confirmed', 'closed' => 'completed', 'cancelled' => 'cancelled'][$event->status] ?? null;
                        if ($status) {
                            foreach (WebsiteEventRequest::where('event_id', $event->id)->whereIn('client_id', $clients)->lockForUpdate()->get() as $request) {
                                $request->forceFill(['status' => $status, 'revision' => $request->revision + 1, 'last_activity_at' => now(), 'expires_at' => null])->save();
                                app(WebsiteRequestLifecycle::class)->record($request, 'event_status_changed', ['status' => $status]);
                            }
                        }
                        $processed++;
                    }
                    $date = \Illuminate\Support\Carbon::parse($event->event_date, config('public-website.timezone'));
                    if ($event->status === 'confirmed' && $date->isFuture() && $date->lte(now(config('public-website.timezone'))->addDay())) {
                        foreach ($clients as $client) {
                            app(WebsiteNotifications::class)->customer($client, 'event-reminder:'.$event->id.':'.$date->format('Y-m-d-H-i'), 'event_reminder', 'Tu evento está próximo', '/mi-cuenta/eventos/'.$event->id);
                        }
                    }
                });
            }
        });

        return $processed;
    }
}
