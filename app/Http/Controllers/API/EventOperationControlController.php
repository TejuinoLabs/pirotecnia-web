<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Inventory\EventOperationCutService;
use App\Services\Inventory\EventOperationIncidentService;
use App\Services\Inventory\EventOperationSettings;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Http\Request;

class EventOperationControlController extends Controller
{
    private function output(array $data, ?string $id = null)
    {
        return response()->json(['data' => $data] + ($id ? ['operation_id' => $id] : []))->header('Cache-Control', 'private, no-store');
    }

    private function filters(Request $r): array
    {
        return $r->validate(['history' => ['sometimes', 'boolean'], 'mine' => ['sometimes', 'boolean'], 'subject_user_id' => ['sometimes', 'integer', 'exists:users,id'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'responsibility' => ['sometimes', 'in:undetermined,confirmed,none,record_error']]);
    }

    public function notices(Request $r)
    {
        abort_unless($r->user()->status === 'active' && (app(InventoryAccess::class)->allows($r->user(), 'inventory.return') || app(InventoryAccess::class)->allows($r->user(), 'mobile.receive') || app(InventoryAccess::class)->allows($r->user(), 'events.prepare')), 403);
        $q = \Illuminate\Support\Facades\DB::table('notifications')->where('notifiable_id', $r->user()->id)->where('notifiable_type', $r->user()->getMorphClass())->where('type', 'event_operation');
        if (app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($r->user())) {
            $q->whereIn('data->event_id', \Illuminate\Support\Facades\DB::table('events')->whereIn('inventory_location_id', app(\App\Services\AuthorizationScopes\WarehouseScope::class)->ids($r->user()))->select('id'));
        }
        $page = $q->orderByDesc('created_at')->orderBy('id')->paginate(25);

        return response()->json(\App\Services\Mobile\MobileContract::page($page, function ($row) use ($r) {
            $data = \App\Services\Inventory\InventoryData::json($row->data);
            if (! empty($data['event_id'])) {
                app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($r->user(), (int) $data['event_id']);
            }
            $active = empty($data['inventory_alert_key']) || \Illuminate\Support\Facades\DB::table('inventory_alert_states')->where('key', $data['inventory_alert_key'])->where('active', true)->exists();

            return \App\Services\Mobile\MobileContract::dates(['id' => $row->id, 'created_at' => $row->created_at, 'active' => $active, 'title' => $data['title'], 'body' => $data['body'], 'operation_path' => $data['operation_path']]);
        }))->header('Cache-Control', 'private, no-store');
    }

    public function incidents(Request $r, EventOperationIncidentService $s)
    {
        return response()->json($s->page($r->user(), $this->filters($r)))->header('Cache-Control', 'private, no-store');
    }

    public function incident(Request $r, int $incident, EventOperationIncidentService $s)
    {
        return $this->output($s->show($r->user(), $incident));
    }

    public function report(Request $r, EventOperationIncidentService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'departure_id' => ['required', 'integer', 'exists:event_departures,id'], 'dispatch_item_id' => ['nullable', 'integer', 'exists:event_dispatch_items,id'], 'category' => ['required', 'in:missing_item,damaged_item,quantity_mismatch,other'], 'description' => ['required', 'string', 'max:2000']]);

        return $this->output($s->report($r->user(), $data), $data['request_id']);
    }

    public function review(Request $r, int $incident, EventOperationIncidentService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1'], 'stage' => ['required', 'in:pending_review,investigation,decision,closed'], 'notes' => ['required', 'string', 'max:4000'], 'responsibility' => ['sometimes', 'in:confirmed,none,record_error'], 'confirmed_cost_cents' => ['sometimes', 'integer', 'min:0', 'max:100000000000'], 'corrective_action' => ['nullable', 'string', 'max:2000'], 'assigned_to' => ['nullable', 'integer', 'exists:users,id'], 'subject_user_id' => ['nullable', 'integer', 'exists:users,id']]);

        return $this->output($s->review($r->user(), $incident, $data), $data['request_id']);
    }

    public function file(Request $r, int $person, EventOperationIncidentService $s)
    {
        return $this->output($s->file($r->user(), $person, $this->filters($r)));
    }

    public function cut(Request $r, EventOperationCutService $s)
    {
        $data = $r->validate(['day' => ['required', 'date_format:Y-m-d'], 'warehouse_location_id' => ['nullable', 'integer', 'exists:inventory_locations,id']]);

        return $this->output($s->show($r->user(), $data['day'], $data['warehouse_location_id'] ?? null));
    }

    public function freeze(Request $r, EventOperationCutService $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'day' => ['required', 'date_format:Y-m-d'], 'warehouse_location_id' => ['nullable', 'integer', 'exists:inventory_locations,id']]);

        return $this->output($s->freeze($r->user(), $data), $data['request_id']);
    }

    public function settings(Request $r, EventOperationSettings $s)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'settings.manage');

        return $this->output($s->values() + ['allowed_actions' => ['update' => true]]);
    }

    public function updateSettings(Request $r, EventOperationSettings $s)
    {
        $rules = ['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1'], 'high_value_threshold_cents' => ['required', 'integer', 'min:0', 'max:100000000000'], 'transfer_expiry_hours' => ['required', 'integer', 'min:1', 'max:720']];
        foreach (['collection', 'intake'] as $stage) {
            $rules[$stage.'_reminder_hours'] = ['required', 'integer', 'min:1', 'max:719'];
            $rules[$stage.'_escalation_hours'] = ['required', 'integer', 'max:720', 'gt:'.$stage.'_reminder_hours'];
        }
        $data = $r->validate($rules);

        return $this->output($s->update($r->user(), $data), $data['request_id']);
    }
}
