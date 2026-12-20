<?php

namespace App\Services\Events;

use App\Models\User;
use App\Services\Admin\AdminEventService;
use App\Services\Authorization\EventPermissions;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryTransaction;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Approval envelopes reuse event mutation services and never change stock themselves. */
class EventChanges
{
    public function revision(int $event): string
    {
        return hash('sha256', json_encode([
            DB::table('events')->find($event),
            DB::table('event_requirements')->where('event_id', $event)->orderBy('id')->get(),
            DB::table('employee_event')->where('event_id', $event)->orderBy('employee_id')->get(),
            DB::table('event_preparations')->where('event_id', $event)->first(),
            DB::table('event_package')->where('event_id', $event)->orderBy('package_id')->get(),
            DB::table('event_physical_preparation_items')->whereIn('event_requirement_id', DB::table('event_requirements')->where('event_id', $event)->select('id'))->orderBy('id')->get(),
        ], JSON_THROW_ON_ERROR));
    }

    public function view(User $actor, int $event): array
    {
        app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize($actor, $event);
        $permissions = app(EventPermissions::class);
        $fields = array_keys(array_filter(EventPermissions::FIELDS, fn ($permission) => $permissions->allows($actor, $permission, $event)));
        $rows = DB::table('event_change_requests')->where('event_id', $event)->orderByDesc('id')->get()->map(function ($row) use ($actor, $permissions, $event) {
            $row->payload = json_decode($row->payload, true);
            $row->can_review = $row->status === 'pending' && (int) $row->requested_by !== $actor->id && $permissions->allows($actor, $row->action === 'cancel' ? 'events.cancel.approve' : 'events.after_preparation.approve', $event);
            // Operational readers must not see requested prices/contracts or private reasons.
            if ((int) $row->requested_by !== $actor->id && ! $row->can_review) {
                return collect($row)->only(['id', 'event_id', 'action', 'status', 'created_at', 'reviewed_at'])->all();
            }

            return (array) $row;
        });
        $actions = ['submit_update' => count($fields) > 0, 'submit_cancel' => $permissions->allows($actor, 'events.cancel.request', $event)];
        foreach ($rows as $row) {
            $actions['review_'.$row['id']] = $row['can_review'] ?? false;
        }

        return ['field_options' => ['package_id' => in_array('package_id', $fields, true) ? DB::table('packages')->where('status', '!=', 'inactive')->orderBy('name')->pluck('name', 'id') : [], 'event_type_id' => in_array('event_type_id', $fields, true) ? DB::table('event_types')->orderBy('name')->pluck('name', 'id') : []], 'allowed_actions' => $actions, 'event_id' => $event, 'editable_fields' => $fields, 'can_request_cancel' => $permissions->allows($actor, 'events.cancel.request', $event), 'requires_approval' => $permissions->prepared($event), 'requests' => $rows];
    }

    public function submit(User $actor, int $event, array $data): array
    {
        $data = Validator::make($data, ['request_id' => ['required', 'uuid'], 'action' => ['required', 'in:cancel,update'], 'reason' => ['required', 'string', 'max:2000'], 'payload' => ['present', 'array']])->validate();
        $this->view($actor, $event);
        $payload = app(AdminEventService::class)->validateUpdate($data['payload']);
        abort_unless($data['action'] === 'cancel' || count($payload) > 0, 422, 'Indica los cambios solicitados.');
        $this->authorizeRequest($actor, $event, $data['action'], $payload);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-change:'.$event, $data, function () use ($actor, $event, $data, $payload) {
            InventoryData::get('events', $event, true);
            $id = InventoryData::insert('event_change_requests', ['event_id' => $event, 'requested_by' => $actor->id, 'action' => $data['action'], 'payload' => $payload, 'source_revision' => $this->revision($event), 'reason' => trim($data['reason'])]);
            app(AuditService::class)->record($actor->id, 'event_change_requested', 'event_change_request', $id, ['event_id' => $event, 'action' => $data['action']]);

            return $this->view($actor, $event);
        }, conflictStatus: 409);
    }

    private function authorizeRequest(User $actor, int $event, string $action, array $payload): void
    {
        if ($action === 'cancel') {
            abort_unless(app(EventPermissions::class)->allows($actor, 'events.cancel.request', $event), 403);
        } else {
            app(EventPermissions::class)->fields($actor, $event, $payload);
        }
    }

    public function authorizeReview(User $actor, int $event, int $id): void
    {
        $row = DB::table('event_change_requests')->where('id', $id)->where('event_id', $event)->first();
        abort_unless($row, 404);
        abort_if((int) $row->requested_by === $actor->id, 403, 'Se requiere otra persona para autorizar.');
        abort_unless(app(EventPermissions::class)->allows($actor, $row->action === 'cancel' ? 'events.cancel.approve' : 'events.after_preparation.approve', $event), 403);
    }

    public function review(User $actor, int $event, int $id, array $data): array
    {
        $data = Validator::make($data, ['decision' => ['required', 'in:approve,reject'], 'reason' => ['required', 'string', 'max:2000']])->validate();

        return app(InventoryTransaction::class)->run(function () use ($actor, $event, $id, $data) {
            InventoryData::get('events', $event, true);
            $row = DB::table('event_change_requests')->where('id', $id)->where('event_id', $event)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if((int) $row->requested_by === $actor->id, 403, 'Se requiere otra persona para autorizar.');
            abort_unless(app(EventPermissions::class)->allows($actor, $row->action === 'cancel' ? 'events.cancel.approve' : 'events.after_preparation.approve', $event), 403);
            if ($row->status !== 'pending') {
                MobileContract::conflict((int) $row->reviewed_by === $actor->id && $row->status === ($data['decision'] === 'approve' ? 'applied' : 'rejected'), 'La solicitud ya fue revisada.', 'EVENT_CHANGE_REVIEWED');

                return $this->view($actor, $event);
            }
            if ($data['decision'] === 'approve') {
                $payload = json_decode($row->payload, true);
                $requester = User::findOrFail($row->requested_by);
                abort_unless($requester->status === 'active', 403);
                $this->authorizeRequest($requester, $event, $row->action, $payload);
                MobileContract::conflict(hash_equals($row->source_revision, $this->revision($event)), 'El evento o la preparación cambió. Solicita una nueva revisión.', 'EVENT_CHANGE_STALE');
                DB::table('event_change_requests')->where('id', $id)->update(['status' => 'applying', 'reviewed_by' => $actor->id]);
                if ($row->action === 'cancel') {
                    app(AdminEventService::class)->transition($event, 'cancel', $row->reason, $actor->id, $id);
                } else {
                    app(AdminEventService::class)->update($event, $payload, $actor->id, $id);
                }
            }
            InventoryData::update('event_change_requests', $id, ['status' => $data['decision'] === 'approve' ? 'applied' : 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_reason' => trim($data['reason'])]);
            app(AuditService::class)->record($actor->id, 'event_change_'.$data['decision'], 'event_change_request', $id, ['event_id' => $event, 'requested_by' => $row->requested_by]);

            return $this->view($actor, $event);
        });
    }

    public function approved(User $actor, int $event, int $id, string $action, array $payload = []): bool
    {
        $row = DB::table('event_change_requests')->where('id', $id)->where('event_id', $event)->where('action', $action)->where('status', 'applying')->where('reviewed_by', $actor->id)->first();

        return $row && (int) $row->requested_by !== $actor->id && ($action === 'cancel' || json_decode($row->payload, true) === $payload);
    }
}
