<?php

namespace App\Jobs\Website;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class PushWebsiteNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $userId, public string $notificationId) {}

    public function handle(): void
    {
        $user = User::where('status', 'active')->find($this->userId);
        if (! $user?->fcm_token || ! DB::table('notifications')->where('id', $this->notificationId)->where('notifiable_id', $user->id)->exists()) {
            return;
        }
        if (! is_file(storage_path('app/firebase/pirotecniasanrafael-11756-firebase-adminsdk-fbsvc-e81b8f8bcf.json'))) {
            return;
        }
        try {
            app(\App\Helper\FirebaseService::class)->sendMessage($user->fcm_token, ['title' => 'Pirotecnia San Rafael', 'body' => 'Tienes una actualización para consultar.'], ['notification_id' => $this->notificationId, 'type' => 'website_update']);
        } catch (\Throwable) {
            throw new \RuntimeException('No se pudo entregar la notificación del sitio.');
        }
    }
}
