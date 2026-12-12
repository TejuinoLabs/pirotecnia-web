<?php

namespace App\Services\Website;

use App\Jobs\Website\PushWebsiteNotification;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class WebsiteNotifications
{
    public function send(User $recipient, string $key, string $type, string $title, string $path): void
    {
        $profilePreferences = DB::table('website_profiles')->where('user_id', $recipient->id)->value('preferences');
        $preferences = $profilePreferences ? json_decode($profilePreferences, true) : [];
        if (in_array($type, ['announcement', 'promotion'], true) && ! ($preferences['marketing_notifications'] ?? false)) {
            return;
        }
        abort_unless(str_starts_with($path, '/') && ! str_starts_with($path, '//'), 422);
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'psr:website:'.$recipient->id.':'.$key)->toString();
        $inserted = DB::table('notifications')->insertOrIgnore(['id' => $id, 'type' => 'website_'.$type, 'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id,
            'data' => json_encode(['title' => $title, 'body' => 'Hay una actualización disponible para consultar.', 'url' => $path, 'category' => $type], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        if ($inserted && $recipient->fcm_token) {
            $preferences = DB::table('website_profiles')->where('user_id', $recipient->id)->value('preferences');
            if (($preferences ? json_decode($preferences, true)['push'] ?? true : true)) {
                PushWebsiteNotification::dispatch($recipient->id, $id)->afterCommit();
            }
        }
    }

    public function administrators(string $key, string $type, string $title, string $path): void
    {
        User::where('status', 'active')->orderBy('id')->chunkById(100, function ($users) use ($key, $type, $title, $path) {
            foreach ($users as $user) {
                if (app(AuthorizationService::class)->allows($user, 'events.manage')) {
                    $this->send($user, $key, $type, $title, $path);
                }
            }
        });
    }

    public function customer(int $clientId, string $key, string $type, string $title, string $path): void
    {
        foreach (User::where('status', 'active')->whereIn('id', DB::table('website_customer_links')->where('client_id', $clientId)->select('user_id'))->get() as $user) {
            $this->send($user, $key, $type, $title, $path);
        }
    }

    public function announcements(): void
    {
        foreach (app(PublicWebsiteService::class)->published()['entries']['community'] as $entry) {
            $version = DB::table('website_contents')->where('id', $entry['id'])->value('published_version_id');
            User::where('status', 'active')->whereIn('id', DB::table('website_profiles')->select('user_id'))->orderBy('id')->chunkById(100, function ($users) use ($entry, $version) {
                foreach ($users as $user) {
                    $this->send($user, 'community:'.$entry['id'].':'.$version, 'announcement', 'Hay novedades de la Comunidad', '/mi-cuenta?section=community');
                }
            });
        }
    }
}
