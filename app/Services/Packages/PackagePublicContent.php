<?php

namespace App\Services\Packages;

use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\PackageRequirementService;
use Illuminate\Support\Facades\DB;

/** Public fields are explicit. Internal requirements, references and notes never enter this projection. */
final class PackagePublicContent
{
    public function project(WebsiteCommercialProfile $profile, bool $preview = false): array
    {
        if (! $profile->package_id || ! app(PackageEditions::class)->available()) {
            return [];
        }
        if (is_array($profile->package_projection)) {
            $projection = $profile->package_projection;
            if (\App\Services\Website\Organizer\CommercialPrice::project($profile)['amount_cents'] === null) {
                $projection['options'] = collect($projection['options'] ?? [])->map(fn ($o) => array_replace($o, ['price_delta_cents' => null]))->all();
            }

            return $projection;
        }
        $profile->loadMissing('package.currentVersion');
        $version = $profile->package?->currentVersion;
        if (! $version) {
            return ['package_kind' => 'legacy', 'package_version_id' => null, 'duration' => $profile->package?->duration, 'options' => []];
        }

        return ['package_kind' => $version->content['kind'], 'package_version_id' => $version->id, 'duration' => $version->content['commercial']['duration'] ?? null, 'options' => collect($version->content['options'])->where('active', true)->map(fn ($o) => array_replace(collect($o)->only(['key', 'kind', 'group', 'name', 'description', 'price_delta_cents', 'required'])->all(), ['price_delta_cents' => \App\Services\Website\Organizer\CommercialPrice::project($profile)['amount_cents'] !== null ? $o['price_delta_cents'] : null]))->values()->all()];
    }

    public function recordCommercialPublication(User $actor, WebsiteCommercialProfile $profile): void
    {
        if (! $profile->package_id || $profile->status !== 'published' || ! app(PackageEditions::class)->available()) {
            return;
        }
        if (is_array($profile->package_projection)) {
            $profile->package_projection = null;
            $profile->save();
        }
        $p = Package::whereKey($profile->package_id)->lockForUpdate()->firstOrFail();
        if (! $p->current_version_id) {
            return;
        }
        $old = PackageVersion::findOrFail($p->current_version_id);
        $content = $old->content;
        $commercial = $content['commercial'];
        $commercial = array_replace($commercial, ['name' => $profile->name, 'summary' => $profile->summary, 'description' => $profile->description, 'category' => $profile->visual_category, 'price_mode' => $profile->price_mode ?? ($profile->show_price ? 'from' : 'quote'), 'price_cents' => $profile->price_cents, 'terms' => $profile->commercial_terms, 'public_visible' => $profile->status === 'published', 'sort_order' => $profile->sort_order]);
        $media = $profile->media()->orderBy('id')->get(['id', 'admin_media_id', 'media_asset_id', 'video_url', 'title', 'alt', 'description', 'sort_order', 'is_cover'])->toArray();
        if ($commercial === $content['commercial'] && ($content['media_snapshot'] ?? []) === $media) {
            return;
        }
        $content['commercial'] = $commercial;
        $content['media_snapshot'] = $media;
        $v = PackageVersion::create(['package_id' => $p->id, 'number' => (int) PackageVersion::where('package_id', $p->id)->max('number') + 1, 'status' => 'published', 'revision' => 1, 'content' => $content, 'based_on_id' => $old->id, 'created_by' => $actor->id, 'published_by' => $actor->id, 'published_at' => now()]);
        $rows = DB::table('package_requirements')->where('package_version_id', $old->id)->orderBy('id')->get();
        $constraints = app(PackageRequirementService::class)->constraintsFor('package_requirement', $rows->pluck('id'));
        foreach ($rows as $r) {
            $values = collect((array) $r)->except(['id', 'created_at', 'updated_at'])->all();
            $values['package_version_id'] = $v->id;
            $values['active'] = true;
            $new = Data::insert('package_requirements', $values);
            app(PackageRequirementService::class)->saveConstraints('package_requirement', $new, $constraints[$r->id] ?? []);
        }
        DB::table('packages')->where('id', $p->id)->update(['current_version_id' => $v->id, 'name' => $commercial['name'], 'description' => $commercial['description'], 'price' => $commercial['price_cents'] === null ? '0.00' : Fixed::money($commercial['price_cents']), 'updated_at' => now()]);
        app(AuditService::class)->record($actor->id, 'package_commercial_version_published', 'package', $p->id, ['version_id' => $v->id, 'profile_revision' => $profile->revision]);
    }
}
