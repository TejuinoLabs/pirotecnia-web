<?php

namespace App\Services\Inventory;

use Illuminate\Support\Facades\DB;

class EventPreparationService
{
    public function show(int $eventId): array
    {
        $event = InventoryData::get('events', $eventId);
        $requirements = app(EventRequirementService::class)->list($eventId);
        $preparation = DB::table('event_preparations')->where('event_id', $eventId)->first();
        $overview = app(EventPreparationOverview::class)->build($event, $requirements, $preparation);

        return ['event' => auth()->user() && (! app(InventoryAccess::class)->allowsEvent(auth()->user(), 'events.financial.manage', $eventId) || ! app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize(auth()->user(), $eventId)) ? app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational($event) : (array) $event, 'preparation' => $preparation, 'overview' => $overview, 'confirmation' => app(EventPreparationConfirmation::class)->options($event, $overview),
            'percent_completed' => collect($requirements)->sum('quantity_required') > 0 ? round(collect($requirements)->sum('quantity_allocated') / collect($requirements)->sum('quantity_required') * 100, 1) : 0, 'verified_percent_completed' => $overview['summary']['percent'],
            'requirements' => $requirements, 'supply' => app(InventorySupplyService::class)->event($eventId), 'coverage' => app(EventCoverageService::class)->coverage($eventId, saveAlerts: false),
            'allocations' => DB::table('requirement_allocations')->whereIn('event_requirement_id', collect($requirements)->pluck('id'))->get()->toArray(),
            'pickings' => DB::table('event_pickings')->where('event_id', $eventId)->get()->toArray(),
            'dispatches' => DB::table('event_dispatches')->where('event_id', $eventId)->get()->toArray(),
            'departure_passes' => DB::table('event_departure_passes')->where('event_id', $eventId)->orderByDesc('id')->get(['id', 'technician_id', 'folio', 'version', 'issued_at', 'expires_at', 'revoked_at', 'revocation_reason'])->toArray(),
            'returns' => DB::table('event_returns')->where('event_id', $eventId)->get()->toArray()];
    }

    public function assertReady(int $eventId): void
    {
        $event = InventoryData::get('events', $eventId);
        if (app(EventRealPreparation::class)->usesManual($eventId)) {
            app(EventRealPreparation::class)->assertReady($eventId);

            return;
        }
        $overview = app(EventPreparationOverview::class)->build($event, app(EventRequirementService::class)->list($eventId), DB::table('event_preparations')->where('event_id', $eventId)->first());
        InventoryData::assert($overview['prerequisites_met'] && $overview['consistent'], 'La preparación tiene pendientes actuales. Revisa los requerimientos y el surtido antes de crear o confirmar una salida.', 'PREPARATION_PREREQUISITES_PENDING');
    }

    public function transition(int $eventId, bool $complete, int $actor): array
    {
        return app(InventoryTransaction::class)->run(function () use ($eventId, $complete, $actor) {
            $event = InventoryData::activeEvent($eventId);
            InventoryData::assert(! in_array($event->status, ['draft', 'quote', 'quotation']), 'Confirma la contratación antes de preparar mercancía.');
            $current = DB::table('event_preparations')->where('event_id', $eventId)->lockForUpdate()->first();
            if ($complete) {
                $overview = app(EventPreparationOverview::class)->build($event, app(EventRequirementService::class)->list($eventId), $current);
                if (app(EventRealPreparation::class)->usesManual($eventId)) {
                    app(EventRealPreparation::class)->assertReady($eventId);
                    $overview['prerequisites_met'] = true;
                }
                if (! $overview['prerequisites_met']) {
                    throw new InventoryException($overview['completion_reason'], 'PREPARATION_PREREQUISITES_PENDING', ['requirements' => array_map(fn ($issue) => 'Requerimiento #'.$issue['requirement_id'].' · '.$issue['name'].': '.$issue['message'], $overview['issues'])]);
                }
                if ($event->logistics_status === 'ready' && $current?->status === 'ready') {
                    return $this->show($eventId);
                }
            } elseif ($event->logistics_status === 'ready') {
                $overview = app(EventPreparationOverview::class)->build($event, app(EventRequirementService::class)->list($eventId), $current);
                InventoryData::assert(! $overview['prerequisites_met'] || $current?->status !== 'ready', 'La preparación está verificada y lista. No necesita reiniciarse.');
                app(InventorySupplyService::class)->invalidate($eventId, $actor, 'Reapertura explícita por pendientes de preparación.');
                $event = InventoryData::get('events', $eventId);
                app(AuditService::class)->record($actor, 'preparation_reopened', 'event', $eventId);
            } elseif ($event->logistics_status === 'preparing' && $current?->status === 'in_progress') {
                return $this->show($eventId);
            }
            InventoryData::assert(in_array($event->logistics_status, ['pending', 'reserved', 'preparing'], true), 'El estado logístico actual no permite reiniciar ni finalizar la preparación. Revisa las entregas del evento.');
            DB::table('event_preparations')->updateOrInsert(['event_id' => $eventId], ['status' => $complete ? 'ready' : 'in_progress', 'responsible_id' => $current?->responsible_id ?? $actor, 'started_at' => $current?->started_at ?? now(), 'completed_at' => $complete ? now() : null, 'created_at' => $current?->created_at ?? now(), 'updated_at' => now()]);
            InventoryData::update('events', $eventId, ['logistics_status' => $complete ? 'ready' : 'preparing']);
            app(AuditService::class)->record($actor, $complete ? 'preparation_completed' : 'preparation_started', 'event', $eventId);

            return $this->show($eventId);
        });
    }
}
