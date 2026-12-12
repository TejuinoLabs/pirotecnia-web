<?php

namespace App\Services\Website;

use App\Models\User;
use App\Models\WebsiteContent;
use App\Models\WebsiteRevision;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;

class WebsiteScheduledPublication
{
    public function run(): int
    {
        $count = 0;
        foreach (DB::table('website_publication_schedules')->where('publish_at', '<=', now())->orderBy('id')->limit(100)->get() as $schedule) {
            DB::transaction(function () use ($schedule, &$count) {
                $schedule = DB::table('website_publication_schedules')->where('id', $schedule->id)->lockForUpdate()->first();
                if (! $schedule) {
                    return;
                }
                $actor = User::find($schedule->scheduled_by);
                $version = WebsiteRevision::findOrFail($schedule->version_id);
                $content = WebsiteContent::whereKey($schedule->content_id)->lockForUpdate()->firstOrFail();
                $snapshot = new WebsiteContent;
                $snapshot->setRawAttributes($version->snapshot);
                if ($version->content_id === $content->id && $version->action === 'publish' && $actor && app(AuthorizationService::class)->allows($actor, 'settings.manage') && app(WebsiteContentService::class)->isApproved($snapshot) && (! $schedule->expires_at || now()->lt($schedule->expires_at))) {
                    $content->published_version_id = $version->id;
                    $content->published_slug = $snapshot->section === 'legal' ? $snapshot->payload['slug'] : null;
                    if ($snapshot->section === 'legal' && WebsiteContent::where('published_slug', $content->published_slug)->where('id', '!=', $content->id)->exists()) {
                        return;
                    }
                    if ($content->status === 'scheduled' && $content->revision === $version->number) {
                        $content->status = 'published';
                    }
                    $content->save();
                    app(AuditService::class)->record($actor->id, 'website.schedule.published', 'website_content', $content->id, ['version_id' => $version->id]);
                    $count++;
                }
                DB::table('website_publication_schedules')->where('id', $schedule->id)->delete();
            });
        }

        return $count;
    }
}
