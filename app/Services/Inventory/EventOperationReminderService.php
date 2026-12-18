<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class EventOperationReminderService
{
    public function scan(User $actor): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.return');

        return app(InventoryTransaction::class)->run(function () use ($actor) {
            $settings = app(EventOperationSettings::class)->values();
            $active = [];
            $detected = 0;
            $operators = app(AuthorizationService::class)->usersWithPermission('inventory.return')->get();
            $departures = DB::table('event_departures')->whereNotNull('return_due_at')->where('return_due_at', '<=', now())->whereNotIn('status', ['closed', 'cancelled'])->orderBy('id')->get();
            foreach ($departures as $departure) {
                $event = DB::table('event_departure_events')->where('departure_id', $departure->id)->orderBy('event_id')->value('event_id');
                if (! $event) {
                    continue;
                }
                $location = (int) DB::table('events')->where('id', $event)->value('inventory_location_id');
                if (app(WarehouseScope::class)->restricted($actor) && ! in_array($location, app(WarehouseScope::class)->ids($actor), true)) {
                    continue;
                }
                $field = DB::table('event_custody_movements')->where('departure_id', $departure->id)->selectRaw("SUM(CASE WHEN to_stage = 'field' THEN quantity ELSE 0 END - CASE WHEN from_stage = 'field' THEN quantity ELSE 0 END) as total")->value('total') ?? 0;
                if ($field <= 0) {
                    continue;
                }
                $detected += $this->stage($actor, $operators, $settings, $active, 'collection', 'departure', $departure->id, $event, $location, $departure->return_due_at, 'event-departures/'.$departure->id, null);
            }
            foreach (DB::table('event_collections')->where('status', 'pending_intake')->orderBy('id')->get() as $collection) {
                $origin = DB::table('event_collection_items as c')->join('event_dispatch_items as i', 'i.id', '=', 'c.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('c.collection_id', $collection->id)->orderBy('c.id')->first(['d.event_id', 'd.warehouse_location_id']);
                if (! $origin) {
                    continue;
                }
                if (app(WarehouseScope::class)->restricted($actor) && ! in_array((int) $origin->warehouse_location_id, app(WarehouseScope::class)->ids($actor), true)) {
                    continue;
                }
                $detected += $this->stage($actor, $operators, $settings, $active, 'intake', 'collection', $collection->id, $origin->event_id, $origin->warehouse_location_id, $collection->intake_due_at ?? $collection->collected_at, 'event-collections/'.$collection->id, $collection->collector_id);
            }
            foreach (DB::table('event_custody_transfers')->where('status', 'pending')->where('expires_at', '<=', now())->orderBy('id')->lockForUpdate()->get() as $transfer) {
                $source = DB::table('event_custody_transfer_items as t')->join('event_dispatch_items as i', 'i.id', '=', 't.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('t.transfer_id', $transfer->id)->first(['d.event_id', 'd.warehouse_location_id']);
                if (! $source || (app(WarehouseScope::class)->restricted($actor) && ! in_array((int) $source->warehouse_location_id, app(WarehouseScope::class)->ids($actor), true))) {
                    continue;
                }
                InventoryData::update('event_custody_transfers', $transfer->id, ['status' => 'expired', 'version' => $transfer->version + 1, 'resolved_at' => now(), 'resolution_note' => 'Venció sin confirmación; la custodia permanece con quien envía.']);
                app(EventOperationIncidentService::class)->detect($source->event_id, 'transfer', $transfer->id, 'transfer:'.$transfer->id.':expired', 'transfer_expired', 'La propuesta venció sin transferir custodia. No determina responsabilidad.', $actor->id);
                app(AuditService::class)->record($actor->id, 'custody_transfer_expired', 'event_custody_transfer', $transfer->id);
            }
            $stale = DB::table('inventory_alert_states')->where('kind', 'event_operation')->where('active', true)->when($active, fn ($q) => $q->whereNotIn('key', $active));
            if (app(WarehouseScope::class)->restricted($actor)) {
                $stale->whereIn('location_id', app(WarehouseScope::class)->ids($actor));
            }
            $stale->update(['active' => false, 'updated_at' => now()]);

            return ['active_alerts' => count($active), 'thresholds_detected' => $detected];
        });
    }

    private function stage(User $actor, $operators, array $settings, array &$active, string $stage, string $origin, int $id, int $event, int $location, string $baseline, string $path, ?int $subject): int
    {
        $baseline = CarbonImmutable::parse($baseline, config('app.timezone'));
        $count = 0;
        foreach (['reminder', 'escalation'] as $threshold) {
            $hours = $settings[$stage.'_'.$threshold.'_hours'];
            if ($baseline->addHours($hours)->isFuture()) {
                continue;
            }
            $key = 'event-ops:'.$origin.':'.$id.':'.$stage.':'.$hours.':'.substr(hash('sha256', $baseline->toIso8601String()), 0, 16);
            $active[] = $key;
            $details = ['origin_type' => $origin, 'origin_id' => $id, 'stage' => $stage, 'threshold' => $threshold, 'hours' => $hours, 'baseline' => $baseline->toIso8601String(), 'operation_path' => $path, 'subject_user_id' => $subject];
            $old = DB::table('inventory_alert_states')->where('key', $key)->first();
            if (! $old) {
                InventoryData::insert('inventory_alert_states', ['key' => $key, 'kind' => 'event_operation', 'location_id' => $location ?: null, 'event_id' => $event, 'severity' => $threshold === 'escalation' ? 'critical' : 'warning', 'active' => true, 'fingerprint' => hash('sha256', json_encode($details, JSON_THROW_ON_ERROR)), 'details' => $details]);
                $recipients = $operators->keyBy('id');
                if ($subject && ($person = User::where('status', 'active')->find($subject))) {
                    $recipients->put($person->id, $person);
                }
                foreach ($recipients as $recipient) {
                    if (app(WarehouseScope::class)->restricted($recipient) && ! in_array($location, app(WarehouseScope::class)->ids($recipient), true)) {
                        continue;
                    }
                    $uuid = Uuid::uuid5(Uuid::NAMESPACE_URL, $key.':'.$recipient->id)->toString();
                    app(MobileNotificationService::class)->eventOperation($recipient, $uuid, $stage === 'intake' ? 'Recolección pendiente de ingreso físico' : 'Salida pendiente de recolección', $event, $path, $key);
                }
            } else {
                DB::table('inventory_alert_states')->where('id', $old->id)->update(['active' => true, 'updated_at' => now()]);
            }
            if ($threshold === 'escalation') {
                app(EventOperationIncidentService::class)->detect($event, $origin, $id, $key, $stage === 'intake' ? 'intake_overdue' : 'collection_overdue', $stage === 'intake' ? 'El equipo recogido continúa pendiente de ingreso; el tramo corresponde al recolector. La responsabilidad está sin determinar.' : 'Hay equipo en campo pendiente de coordinación de recolección. El atraso no determina responsabilidad del técnico.', $actor->id, $subject);
            }
            $count++;
        }

        return $count;
    }
}
