<?php

namespace App\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class MobileNotificationService
{
    public function eventOperation(User $recipient, string $id, string $title, int $event, string $path, ?string $alertKey = null): void
    {
        DB::table('notifications')->insertOrIgnore(['id' => $id, 'type' => 'event_operation', 'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id, 'data' => json_encode(['title' => $title, 'body' => 'Hay una operación pendiente para consultar. Un aviso no determina responsabilidad.', 'event_id' => $event, 'operation_path' => $path, 'inventory_alert_key' => $alertKey], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        \App\Jobs\EventOperations\PushOperationNotification::dispatch($recipient->id, $id)->afterCommit();
    }

    public function remember(User $recipient, string $id, string $title, string $body, int $event): void
    {
        DB::table('notifications')->insertOrIgnore(['id' => $id, 'type' => 'event_reminder',
            'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id,
            'data' => json_encode(['title' => $title, 'body' => $body, 'event_id' => $event], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function earnings(User $recipient, string $title, string $body, int $event): void
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('notifications')->insert(['id' => $id, 'type' => 'earnings_update', 'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id, 'data' => json_encode(['title' => $title, 'body' => $body, 'event_id' => $event, 'destination' => 'earnings'], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        if ($recipient->fcm_token) {
            \App\Jobs\Technicians\PushEarningsNotification::dispatch($recipient->id, $id)->afterCommit();
        }
    }

    public function commercial(User $recipient, string $id, int $account, int $operation, string $action): void
    {
        DB::table('notifications')->insertOrIgnore(['id' => $id, 'type' => 'commercial_update', 'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id,
            'data' => json_encode(['title' => 'Actualización de cuenta comercial', 'body' => 'Hay una operación para consultar o revisar.', 'commercial_account_id' => $account, 'operation_id' => $operation, 'action' => $action], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
}
