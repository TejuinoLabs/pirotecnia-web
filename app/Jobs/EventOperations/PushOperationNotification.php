<?php

namespace App\Jobs\EventOperations;

use App\Models\User;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class PushOperationNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $userId, public string $notificationId) {}

    public function handle(): void
    {
        if (! config('event_operations.push_enabled')) {
            return;
        }
        $user = User::where('status', 'active')->find($this->userId);
        if (! $user?->fcm_token) {
            return;
        }
        $notice = DB::table('notifications')->where('id', $this->notificationId)->where('notifiable_id', $user->id)->first();
        if (! $notice || (! app(InventoryAccess::class)->allows($user, 'inventory.return') && ! app(InventoryAccess::class)->allows($user, 'mobile.receive'))) {
            return;
        }
        $data = json_decode($notice->data, true);
        if (! empty($data['inventory_alert_key']) && ! DB::table('inventory_alert_states')->where('key', $data['inventory_alert_key'])->where('active', true)->exists()) {
            return;
        }
        if (! empty($data['event_id'])) {
            try {
                app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($user, (int) $data['event_id']);
            } catch (\Throwable) {
                return;
            }
        }
        if (! is_file(storage_path('app/firebase/pirotecniasanrafael-11756-firebase-adminsdk-fbsvc-e81b8f8bcf.json'))) {
            return;
        }
        app(\App\Helper\FirebaseService::class)->sendMessage($user->fcm_token, ['title' => 'Operación de eventos', 'body' => 'Tienes un pendiente para consultar.'], ['notification_id' => $this->notificationId, 'type' => 'event_operation', 'operation_path' => $data['operation_path'], 'event_id' => (string) $data['event_id'], 'user_id' => (string) $user->id]);
    }
}
