<?php

namespace App\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class MobileNotificationService
{
    public function remember(User $recipient, string $id, string $title, string $body, int $event): void
    {
        DB::table('notifications')->insertOrIgnore(['id' => $id, 'type' => 'event_reminder',
            'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id,
            'data' => json_encode(['title' => $title, 'body' => $body, 'event_id' => $event], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now()]);
    }
    public function earnings(User $recipient, string $title, string $body, int $event): void
    {
        $id=(string) \Illuminate\Support\Str::uuid();
        DB::table('notifications')->insert(['id'=>$id,'type'=>'earnings_update','notifiable_type'=>$recipient->getMorphClass(),'notifiable_id'=>$recipient->id,'data'=>json_encode(['title'=>$title,'body'=>$body,'event_id'=>$event,'destination'=>'earnings'],JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
        if ($recipient->fcm_token) { \App\Jobs\Technicians\PushEarningsNotification::dispatch($recipient->id,$id)->afterCommit(); }
    }

    public function commercial(User $recipient, string $id, int $account, int $operation, string $action): void
    {
        DB::table('notifications')->insertOrIgnore(['id' => $id, 'type' => 'commercial_update', 'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id,
            'data' => json_encode(['title' => 'Actualización de cuenta comercial', 'body' => 'Hay una operación para consultar o revisar.', 'commercial_account_id' => $account, 'operation_id' => $operation, 'action' => $action], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

}
