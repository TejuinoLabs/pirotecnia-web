<?php

namespace App\Services\Website;

use App\Models\WebsiteEventRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class WebsiteRequestLifecycle
{
    public function expires(?string $date): Carbon
    {
        $expires = now(config('public-website.timezone'))->addDays(app(WebsiteSettings::class)->read()['configuration']['request_expiration_days']);

        return ($date ? $expires->min(Carbon::parse($date, config('public-website.timezone'))->endOfDay()) : $expires)->utc();
    }

    public function record(WebsiteEventRequest $request, string $action, array $details = [], ?int $actor = null): void
    {
        DB::table('website_request_history')->insert(['request_id' => $request->id, 'actor_id' => $actor, 'action' => $action, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    public function expire(): int
    {
        $count = 0;
        WebsiteEventRequest::whereNotNull('expires_at')->where('expires_at', '<=', now())->whereIn('status', ['received', 'pending_assignment', 'assigned', 'reviewing', 'quotation_in_progress', 'quotation_sent', 'information_pending', 'negotiating'])->orderBy('id')->chunkById(100, function ($rows) use (&$count) {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row, &$count) {
                    $request = WebsiteEventRequest::whereKey($row->id)->lockForUpdate()->firstOrFail();
                    if (! in_array($request->status, ['received', 'pending_assignment', 'assigned', 'reviewing', 'quotation_in_progress', 'quotation_sent', 'information_pending', 'negotiating'], true) || ! $request->expires_at || $request->expires_at->isFuture()) {
                        return;
                    }
                    if ($request->event_id && DB::table('events')->where('id', $request->event_id)->where('status', 'confirmed')->exists()) {
                        return;
                    }
                    if (DB::table('website_quotation_publications')->where('request_id', $request->id)->whereNotNull('accepted_at')->exists()) {
                        return;
                    }
                    $request->status = 'expired';
                    $request->revision++;
                    $request->save();
                    $this->record($request, 'expired');
                    $count++;
                });
            }
        });

        return $count;
    }
}
