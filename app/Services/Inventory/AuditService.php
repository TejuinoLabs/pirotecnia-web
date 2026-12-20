<?php

namespace App\Services\Inventory;

use Illuminate\Support\Facades\DB;

class AuditService
{
    public function record(int $actor, string $action, string $type, int $id, array $values = [], array $old = []): void
    {
        if ($type === 'event' && \Illuminate\Support\Facades\Schema::hasColumn('events', 'active_departure_id')) {
            $state = DB::table('events')->where('id', $id)->first(['id', 'status', 'logistics_status', 'preparation_version', 'responsible_technician_id', 'inventory_location_id', 'active_departure_id', 'client_name', 'event_date']);
            if ($state) {
                $preparation = DB::table('event_preparations')->where('event_id', $id)->first(['status', 'completed_at']);
                $values['_event_operation_state'] = (array) $state + ['preparation_status' => $preparation?->status, 'preparation_completed_at' => $preparation?->completed_at];
            }
        }
        DB::table('inventory_audits')->insert(InventoryData::encode([
            'actor_id' => $actor, 'action' => $action, 'entity_type' => $type, 'entity_id' => $id,
            'old_values' => $old, 'new_values' => $values, 'ip' => request()->ip(),
            'user_agent' => request()->userAgent(), 'created_at' => now(),
            'request_id' => request()->attributes->get('authorization_request_id'),
        ]));
    }
}
