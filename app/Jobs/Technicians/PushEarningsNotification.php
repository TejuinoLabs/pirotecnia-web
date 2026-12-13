<?php

namespace App\Jobs\Technicians;

use App\Models\User;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class PushEarningsNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $userId, public string $notificationId) {}

    public function handle(): void
    {
        $user = User::where('status', 'active')->find($this->userId);
        if (! $user?->fcm_token || ! app(InventoryAccess::class)->allows($user, 'events.view_assigned') || ! DB::table('notifications')->where('id', $this->notificationId)->where('notifiable_id', $user->id)->exists()) {
            return;
        }
        if (! is_file(storage_path('app/firebase/pirotecniasanrafael-11756-firebase-adminsdk-fbsvc-e81b8f8bcf.json'))) {
            return;
        }
        app(\App\Helper\FirebaseService::class)->sendMessage($user->fcm_token, ['title' => 'Mis ganancias', 'body' => 'Tienes una actualización de tus ganancias para consultar.'], ['user_id' => $user->id, 'notification_id' => $this->notificationId, 'type' => 'earnings_update']);
    }
}
