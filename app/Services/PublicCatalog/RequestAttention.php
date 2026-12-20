<?php

namespace App\Services\PublicCatalog;

use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

class RequestAttention
{
    public function notify(object $request, string $event, string $title, array $details = [], bool $responsibleOnly = false): void
    {
        foreach (User::where('status', 'active')->when($responsibleOnly && $request->assigned_to, fn ($q) => $q->whereKey($request->assigned_to))->cursor() as $user) {
            if (! app(InventoryAccess::class)->allows($user, 'sales.record_own')) {
                continue;
            }
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'request-attention:'.$request->id.':'.$event.':'.$user->id)->toString();
            DB::table('notifications')->insertOrIgnore(['id' => $id, 'type' => 'public_catalog_request', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'data' => json_encode(['title' => $title, 'body' => 'Requiere atención; la notificación no autoriza ninguna operación.', 'request_id' => $request->id, 'reference' => $request->reference, 'submitted_at' => $request->created_at, 'url' => '/cashier/solicitudes#solicitud-'.$request->id, ...$details], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function summary(User $actor): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $open = DB::table('public_catalog_requests')->whereNotIn('status', ['completed', 'cancelled', 'rejected']);
        $counts = $open->clone()->selectRaw("COUNT(*) as pending, SUM(CASE WHEN assigned_to IS NULL THEN 1 ELSE 0 END) as unassigned, SUM(CASE WHEN status = 'under_review' THEN 1 ELSE 0 END) as under_review, MIN(created_at) as oldest")->first();
        $awaiting = Schema::hasTable('public_request_collaborations') ? DB::table('public_request_collaborations as c')->join('public_catalog_requests as r', 'r.id', '=', 'c.request_id')->whereNotIn('r.status', ['completed', 'cancelled', 'rejected'])->where('c.attention', 'customer')->count() : 0;
        $notifications = DB::table('notifications')->where('notifiable_type', $actor->getMorphClass())->where('notifiable_id', $actor->id)->where('type', 'public_catalog_request');
        $latest = $notifications->clone()->orderByDesc('created_at')->orderByDesc('id')->limit(25)->get()->map(function ($n) {
            $data = json_decode($n->data, true);

            return ['customer_name' => $data['customer_name'] ?? null, 'summary' => $data['summary'] ?? [], 'id' => $n->id, 'title' => $data['title'] ?? 'Actualización de solicitud', 'reference' => $data['reference'] ?? 'Consultar solicitud', 'created_at' => \Carbon\Carbon::parse($n->created_at, config('app.timezone'))->toIso8601String(), 'read_at' => $n->read_at, 'url' => '/cashier/solicitudes#solicitud-'.(int) ($data['request_id'] ?? 0)];
        })->all();
        $minutes = max(5, (int) config('public_requests.reminder_minutes', 15));

        return ['pending' => (int) $counts->pending, 'unassigned' => (int) $counts->unassigned, 'under_review' => (int) $counts->under_review, 'awaiting_customer' => $awaiting, 'requires_attention' => max(0, (int) $counts->pending - $awaiting), 'unread' => $notifications->clone()->whereNull('read_at')->count(), 'oldest_at' => $counts->oldest ? \Carbon\Carbon::parse($counts->oldest, config('app.timezone'))->toIso8601String() : null, 'overdue' => $open->clone()->whereNull('assigned_to')->where('created_at', '<=', now()->subMinutes($minutes))->count(), 'reminder_minutes' => $minutes, 'notifications' => $latest];
    }

    public function reminders(): int
    {
        $minutes = max(5, (int) config('public_requests.reminder_minutes', 15));
        $count = 0;
        foreach (DB::table('public_catalog_requests')->whereNull('assigned_to')->whereIn('status', ['received', 'pending_information'])->where('created_at', '<=', now()->subMinutes($minutes))->orderBy('id')->cursor() as $request) {
            $bucket = intdiv((int) \Carbon\Carbon::parse($request->created_at)->diffInMinutes(now()), $minutes);
            $this->notify($request, 'reminder:'.$bucket, 'Solicitud sin responsable: '.$request->reference);
            $count++;
        }

        return $count;
    }
}
