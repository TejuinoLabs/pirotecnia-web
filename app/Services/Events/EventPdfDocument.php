<?php

namespace App\Services\Events;

use App\Services\AuthorizationScopes\EventResourceAccess;
use App\Services\Performance\EventPdfCache;
use Barryvdh\DomPDF\Facade\Pdf;

class EventPdfDocument
{
    public function operationalProjection(\App\Models\User $actor, int $eventId, string $kind): array
    {
        $access = app(\App\Services\Inventory\InventoryAccess::class);
        $event = \App\Models\Event::with(['packages', 'typeEvent'])->findOrFail($eventId);
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($actor, $eventId);
        if ($kind === 'preparation') {
            $access->authorize($actor, 'events.prepare');
        } else {
            app(EventResourceAccess::class)->authorize($actor, $eventId);
        }
        $assigned = $access->allowsEvent($actor, 'events.view_assigned', $eventId) && \Illuminate\Support\Facades\DB::table('employee_event as a')->join('employees as e', 'e.id', '=', 'a.employee_id')->where('a.event_id', $eventId)->where('e.user_id', $actor->id)->where('e.status', 'active')->exists();
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) && (int) $event->responsible_technician_id !== $actor->id) {
            $assigned = false;
        }
        $financial = $kind === 'technician' && ($access->allowsEvent($actor, 'events.financial.manage', $eventId) || $assigned);
        $preparation = app(\App\Services\Inventory\EventPhysicalPreparation::class)->show($eventId);
        $loans = \Illuminate\Support\Facades\DB::table('event_kit_loan_items')->whereIn('requirement_id', array_column($preparation['requirements'], 'id'))->pluck('loan_id', 'requirement_id');
        $requirements = collect($preparation['requirements'])->map(function ($r) use ($loans) {
            return collect($r)->only(['id', 'name', 'quantity', 'unit', 'status', 'prepared_name', 'prepared_quantity', 'replacement', 'needs_review', 'notes', 'captured_by', 'captured_at', 'record_revision'])->all() + ['quantity_pending' => \App\Services\Mobile\MobileContract::quantity(max(0, \App\Services\Mobile\MobileContract::milli($r['quantity']) - \App\Services\Mobile\MobileContract::milli($r['prepared_quantity'] ?? 0))), 'shared_kit_loan_id' => $loans[$r['id']] ?? null];
        })->all();

        $digital = $kind === 'technician' && ($access->allowsEvent($actor, 'events.view', $eventId) || $access->allowsEvent($actor, 'events.preparation.view', $eventId) || (int) $event->responsible_technician_id === $actor->id) ? app(EventTechnicianSheet::class)->show($actor, $eventId) : null;
        $sheet = $digital ? collect($digital)->only(['sheet', 'handoffs'])->all() : null;

        return ['digital_sheet' => $sheet, 'kind' => $kind, 'financial' => $financial, 'title' => $kind === 'preparation' ? 'Hoja de preparación' : 'Hoja del técnico', 'event' => ['id' => $event->id, 'client_name' => $event->client_name, 'phone' => $event->phone, 'event_address' => $event->event_address, 'event_date' => $event->event_date, 'event_type' => $event->typeEvent?->name, 'notes' => $event->notes, 'packages' => $event->packages->pluck('name')->implode(', '), 'responsible' => $preparation['operations']['responsible_name'], 'departure_id' => $event->active_departure_id, 'status' => $event->status], 'requirements' => $requirements, 'collection_summary' => $financial ? app(EventCollectionSummary::class)->forEvent($event) : null, 'source_version' => $preparation['operations']['version']];
    }

    public function prepare($event): array
    {
        $amounts = app(EventCollectionSummary::class);
        $summary = $amounts->forEvent($event);
        $price = $amounts->baseCents($event) / 100;
        $event->full_price = $price;
        $event->package = $event->packages->pluck('name')->implode(', ');
        if ($event->package === '' && $event->products->isNotEmpty()) {
            $event->package = 'Paquete personalizado';
        }
        $event->balance = (float) $summary['balance'];

        return $summary;
    }

    public function store($event, bool $operational, bool $showCollection = true): void
    {
        $collectionSummary = $this->prepare($event);
        if ($operational) {
            $event = json_decode(json_encode(app(EventResourceAccess::class)->operational($event), JSON_THROW_ON_ERROR), false, 64, JSON_THROW_ON_ERROR);
        }
        $html = view('whatsapp.event_details_pdf_view_api', compact('event', 'operational', 'collectionSummary', 'showCollection'))->render();
        app(EventPdfCache::class)->store($event->id, hash('sha256', $html), fn () => Pdf::loadHTML($html)->output(), $operational, $operational && ! $showCollection);
    }
}
