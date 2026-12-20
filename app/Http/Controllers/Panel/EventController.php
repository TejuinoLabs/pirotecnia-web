<?php

namespace App\Http\Controllers\Panel;

use App\Core\UseCases\Events\GetEvent;
use App\Helper\PdfQuoteFiller;
use App\Helper\Reminder;
use App\Http\Controllers\Controller;
use App\Models\Event;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class EventController extends Controller
{
    //

    // / Description of the function
    // / This function is used to get all the events that are going to happen in the future and show them in the view
    // / ## Returns
    // / - View: The view with the events that are going to happen in the future
    public function index(Request $request)
    {
        [$startDate, $endDate] = $this->resolveIndexDateRange($request);

        $eventsQuery = Event::with(['packages', 'employees', 'typeEvent', 'products'])
            ->where('status', '!=', 'cancelled')
            ->whereBetween('event_date', [
                $startDate->toDateTimeString(),
                $endDate->toDateTimeString(),
            ])
            ->orderBy('event_date');
        app(\App\Services\Authorization\EventAccess::class)->filter($request->user(), $eventsQuery, 'events.view');
        $events = $eventsQuery->get();
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($request->user())) {
            return view('panel.events.operational-index', compact('events'));
        }
        $canManage = app(\App\Services\Inventory\InventoryAccess::class)->allows($request->user(), 'events.manage');
        $websiteRequests = $canManage ? app(\App\Services\Website\WebsiteEventApproval::class)->pending()->orderBy('requested_date')->paginate(10, ['*'], 'requests_page')->withQueryString() : null;
        $linkedEventIds = \App\Models\WebsiteEventRequest::whereIn('event_id', $events->pluck('id'))->pluck('event_id');
        $legacyPendingIds = $events->where('status', 'pending')->whereNotIn('id', $linkedEventIds)->pluck('id');
        $itemActive = 4;

        return view('panel.events.index', [
            'events' => $events, 'websiteRequests' => $websiteRequests, 'legacyPendingIds' => $legacyPendingIds,
            'itemActive' => $itemActive,
            'selectedStartDate' => $startDate->toDateString(),
            'selectedEndDate' => $endDate->toDateString(),
            'rangeLabel' => $this->buildRangeLabel($startDate, $endDate),
        ]);
    }

    // / Description of the function
    // / This function is used to show the form to create a new event
    // / ## Returns
    // / - View: The view with the form to create a new event
    public function create(Request $request)
    {
        $websiteRequest = $request->filled('website_request')
            ? app(\App\Services\Website\WebsiteEventApproval::class)->prepare($request->user(), $request->integer('website_request')) : null;

        return view('panel.events.create', compact('websiteRequest'));
    }

    public function rejectWebsiteRequest(Request $request, int $id)
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        app(\App\Services\Website\WebsiteEventApproval::class)->reject($request->user(), $id, (int) $data['revision']);

        return redirect()->route('events.index')->with('status', 'Solicitud web rechazada. No se creó ni reservó un evento.');
    }

    public function confirmLegacy(Request $request)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'events.manage');
        $data = $request->validate(['event_ids' => ['required', 'array', 'min:1', 'max:200'], 'event_ids.*' => ['integer', 'distinct', 'exists:events,id']]);
        app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($data, $request) {
            foreach (collect($data['event_ids'])->sort() as $id) {
                $event = Event::whereKey($id)->lockForUpdate()->firstOrFail();
                abort_if(\App\Models\WebsiteEventRequest::where('event_id', $id)->exists(), 422, 'Revisa las solicitudes web desde su flujo de aprobación.');
                if ($event->status === 'confirmed') {
                    continue;
                }
                app(\App\Services\Admin\AdminEventService::class)->transition($id, 'confirm', 'Regularización de contratación anterior creada desde el panel.', $request->user()->id);
            }
        });

        return back()->with('status', 'Contrataciones anteriores confirmadas. Disponibilidad actualizada.');
    }

    public function edit($id)
    {
        $event = Event::findOrFail($id);

        return view('panel.events.edit', compact('event'));
    }

    public function destroy(Request $request, int $id)
    {
        // Retain the legacy URL without deleting contracts or operational history.
        return $this->cancel($request, $id);
    }

    public function cancel(Request $request, int $id)
    {
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'events.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        app(\App\Services\Admin\AdminEventService::class)->transition($id, 'cancel', $data['reason'], $request->user()->id);

        return redirect()->route('events.show', $id)->with('status', 'Evento cancelado. Se conservó el historial y se liberaron sus reservas.');
    }

    public function show($id)
    {
        if (! app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize(auth()->user(), (int) $id)) {
            return view('panel.events.operational-show', ['event' => \App\Models\Event::findOrFail($id)]);
        }
        $event = $this->buildEventDetail(
            Event::with([
                'typeEvent',
                'employees.user',
                'employees.experienceLevel',
                'products.inventories',
                'equipments',
                'packages.equipments',
            ])->findOrFail($id)
        );

        $technicianLedger = app(\App\Services\Inventory\InventoryAccess::class)->allows(auth()->user(), 'technicians.view')
            ? app(\App\Services\Technicians\EarningsService::class)->report(auth()->user(), ['event_id' => $event->id])
            : null;

        return view('panel.events.show', compact('event', 'technicianLedger'));
    }

    public function reminder($id)
    {
        $event = Event::with(['employees.user'])->findOrFail($id);

        if ($event->employees->first()?->user?->fcm_token) {
            Reminder::send($event, 'pushNotification', 0, true);
            Reminder::send($event, 'pushNotification', 0, false);
        }

        return redirect()->route('events.show', $id);
    }

    public function showByWhatsapp($id)
    {
        if (! app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize(auth()->user(), (int) $id)) {
            return view('panel.events.operational-show', ['event' => Event::findOrFail($id)]);
        }
        abort_unless(auth()->user(), 401);
        app(\App\Services\Inventory\InventoryAccess::class)->authorize(auth()->user(), 'events.view');
        $event = $this->buildEventDetail(
            Event::with(['typeEvent', 'packages', 'employees', 'products'])->findOrFail($id)
        );

        $pdf = Pdf::loadView('whatsapp.event_details_pdf_view', compact('event'));

        return $pdf->stream('event_details.pdf');
    }

    public function showContract($id)
    {
        abort_unless(app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize(auth()->user(), (int) $id), 403);
        app(\App\Services\Inventory\InventoryAccess::class)->authorize(auth()->user(), 'events.view');

        return $this->contractResponse((int) $id);
    }

    // Shared renderer: access is checked by the authenticated action or the scoped public token.
    public function contractResponse(int $id)
    {
        abort_unless(Event::whereKey($id)->exists(), 404);
        $event = app(GetEvent::class)->execute($id);
        abort_unless($event, 404);
        $pdf = $this->generateContrato($event);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="contrato.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer']);
    }

    private function generateContrato($data)
    {
        return app(PdfQuoteFiller::class)->fill($this->contractPayload($data));
    }

    public function customerSummary(int $id): array
    {
        $event = app(GetEvent::class)->execute($id);
        abort_unless($event, 404);
        $data = $this->contractPayload($event);

        return ['event_id' => $id, 'date' => $data['fecha_hora_evento'], 'venue' => $data['lugar_evento'],
            'total' => number_format((float) $data['total'], 2, '.', ''), 'deposit_recorded' => number_format((float) $data['anticipo'], 2, '.', '')];
    }

    private function contractPayload($data): array
    {
        $package_names = $this->formatEventPackageLabel($data->packages);
        if ($package_names === '' && $data->products->isNotEmpty()) {
            $package_names = 'Paquete personalizado';
        }

        $price = 0;
        if ($data->price == 0) {
            foreach ($data->packages as $package) {
                $price += $this->resolvePackageSnapshotPrice($package) * $this->resolvePackageQuantity($package);
            }
        } else {
            $price = $data->price;
        }

        $items = $this->buildContractItems($data, (float) $price);

        $data = [
            'fecha' => $data->date,
            'telefono' => $data->phone,
            'nombre' => $data->client_name,
            'domicilio' => $data->client_address,
            'lugar_evento' => $data->event_address,
            'fecha_hora_evento' => $data->event_date,
            'tipo_evento' => $data->event_type,
            'anticipo' => $data->advance,
            'saldo' => $price - $data->discount + $data->travel_expenses,
            'paquete' => $package_names,
            'items' => $items,
            'viaticos' => $data->travel_expenses,
            'packages' => $data->packages,
            'discount' => $data->discount,
            'total' => $price - $data->discount + $data->travel_expenses,
        ];

        return $data;
    }

    private function buildContractItems(object $event, float $basePrice): array
    {
        if ($this->shouldHideContractItemBreakdown($event)) {
            return [[
                'descripcion' => $this->resolveContractItemDescription($event),
                'cantidad' => '',
                'precio' => 0,
            ]];
        }

        if ($event->packages->isNotEmpty()) {
            return $event->packages->map(fn ($package) => [
                'descripcion' => $package->name,
                'cantidad' => $this->resolvePackageQuantity($package),
                'precio' => $this->resolvePackageSnapshotPrice($package),
            ])->toArray();
        }

        $contractDescription = trim((string) ($event->contract_description ?? ''));

        if ($contractDescription !== '') {
            return [[
                'descripcion' => $contractDescription,
                'cantidad' => 1,
                'precio' => $basePrice,
            ]];
        }

        return $event->products->map(fn ($product) => [
            'descripcion' => $product->name,
            'cantidad' => $product->quantity,
            'precio' => $product->price,
        ])->toArray();
    }

    private function shouldHideContractItemBreakdown(object $event): bool
    {
        $hasManualPrice = $this->normalizeAmount($event->price ?? 0) > 0;
        $isCustomEvent = $event->packages->isEmpty() && $event->products->isNotEmpty();

        return $hasManualPrice || $isCustomEvent;
    }

    private function resolveContractItemDescription(object $event): string
    {
        $contractDescription = trim((string) ($event->contract_description ?? ''));

        if ($contractDescription !== '') {
            return $contractDescription;
        }

        if ($event->packages->isNotEmpty()) {
            return $this->formatEventPackageLabel($event->packages);
        }

        $packageLabel = trim((string) ($event->package ?? ''));

        if ($packageLabel !== '' && $packageLabel !== 'Sin paquete asignado') {
            return $packageLabel;
        }

        return 'Paquete personalizado';
    }

    private function buildEventDetail(Event $event): Event
    {
        $event->setRelation('equipments', $this->mergeEventEquipments($event));

        $subtotal = $this->resolveEventSubtotal($event);
        $discountAmount = $this->resolveDiscountAmount($event, $subtotal);
        $travelExpenses = $this->normalizeAmount($event->travel_expenses);
        $advance = $this->normalizeAmount($event->advance);
        $total = max($subtotal - $discountAmount + $travelExpenses, 0);
        $eventDate = Carbon::parse($event->event_date, 'America/Mexico_City');
        $packageLabel = $this->formatEventPackageLabel($event->packages);

        if ($packageLabel === '' && $event->products->isNotEmpty()) {
            $packageLabel = 'Paquete personalizado';
        }

        $event->setAttribute('event_type', optional($event->typeEvent)->name ?: 'Sin tipo');
        $event->setAttribute('package_label', $packageLabel !== '' ? $packageLabel : 'Sin paquete asignado');
        $event->setAttribute('event_code', 'EV-'.str_pad((string) $event->id, 4, '0', STR_PAD_LEFT));
        $event->setAttribute('full_price', $subtotal);
        $event->setAttribute('discount_amount', $discountAmount);
        $event->setAttribute('travel_expenses_amount', $travelExpenses);
        $event->setAttribute('advance_amount', $advance);
        $event->setAttribute('total_amount', $total);
        $event->setAttribute('balance', max($total - $advance, 0));
        $event->setAttribute('event_day_label', $eventDate->locale('es')->isoFormat('D [de] MMMM [de] YYYY'));
        $event->setAttribute('event_time_label', $eventDate->format('g:i A'));
        $event->setAttribute('event_datetime_label', $eventDate->locale('es')->isoFormat('D MMM YYYY, HH:mm'));
        $event->setAttribute('is_custom_event', $event->packages->isEmpty() && $event->products->isNotEmpty());

        return $event;
    }

    private function resolveIndexDateRange(Request $request): array
    {
        $timezone = 'America/Mexico_City';
        $defaultStartDate = Carbon::now($timezone)->startOfWeek(Carbon::MONDAY)->startOfDay();
        $defaultEndDate = Carbon::now($timezone)->endOfWeek(Carbon::SUNDAY)->endOfDay();
        $startDateInput = $request->query('start_date');
        $endDateInput = $request->query('end_date');

        if (! $startDateInput || ! $endDateInput) {
            return [$defaultStartDate, $defaultEndDate];
        }

        try {
            $startDate = Carbon::createFromFormat('Y-m-d', $startDateInput, $timezone)->startOfDay();
            $endDate = Carbon::createFromFormat('Y-m-d', $endDateInput, $timezone)->endOfDay();
        } catch (\Throwable $exception) {
            return [$defaultStartDate, $defaultEndDate];
        }

        if ($startDate->gt($endDate)) {
            [$startDate, $endDate] = [$endDate->copy()->startOfDay(), $startDate->copy()->endOfDay()];
        }

        return [$startDate, $endDate];
    }

    private function buildRangeLabel(Carbon $startDate, Carbon $endDate): string
    {
        $startLabel = $startDate->copy()->locale('es')->isoFormat('D MMM YYYY');
        $endLabel = $endDate->copy()->locale('es')->isoFormat('D MMM YYYY');

        return $startDate->isSameDay($endDate) ? $startLabel : $startLabel.' - '.$endLabel;
    }

    private function mergeEventEquipments(Event $event): Collection
    {
        $directEquipments = $event->equipments ?? collect();
        $packageEquipments = $directEquipments->isNotEmpty()
            ? collect()
            : $event->packages->flatMap(fn ($package) => $package->equipments ?? collect());

        return $packageEquipments
            ->merge($directEquipments)
            ->groupBy('id')
            ->map(function (Collection $items) {
                $equipment = $items->first();
                $quantity = $items->sum(fn ($item) => (int) ($item->pivot->quantity ?? 0));

                if ($equipment?->pivot) {
                    $equipment->pivot->quantity = $quantity;
                }

                return $equipment;
            })
            ->values();
    }

    private function resolveEventSubtotal(Event $event): float
    {
        $customPrice = $this->normalizeAmount($event->price);

        if ($customPrice > 0) {
            return $customPrice;
        }

        return (float) $event->packages->sum(function ($package) {
            $quantity = max((int) ($package->pivot->quantity ?? 1), 1);
            $unitPrice = $this->normalizeAmount(($package->pivot->price ?? 0) > 0 ? $package->pivot->price : $package->price);

            return $unitPrice * $quantity;
        });
    }

    private function resolveDiscountAmount(Event $event, float $subtotal): float
    {
        $discount = $this->normalizeAmount($event->discount);

        if ($discount <= 0) {
            return 0;
        }

        return $discount > 1 ? $discount : $subtotal * $discount;
    }

    private function normalizeAmount(mixed $value): float
    {
        if ($value === null) {
            return 0.0;
        }

        $normalized = preg_replace('/[^0-9\-\.,]/', '', (string) $value);

        if ($normalized === '' || $normalized === '-') {
            return 0.0;
        }

        return (float) str_replace(',', '', $normalized);
    }

    private function formatEventPackageLabel(Collection $packages): string
    {
        return $packages
            ->map(function ($package) {
                $quantity = $this->resolvePackageQuantity($package);

                return $quantity > 1 ? $package->name.' x'.$quantity : $package->name;
            })
            ->filter()
            ->implode(', ');
    }

    private function resolvePackageQuantity(object $package): int
    {
        $pivotQuantity = (int) ($package->pivot->quantity ?? 0);

        if ($pivotQuantity > 0) {
            return $pivotQuantity;
        }

        $entityQuantity = (int) ($package->quantity ?? 0);

        return $entityQuantity > 0 ? $entityQuantity : 1;
    }

    private function resolvePackageSnapshotPrice(object $package): float
    {
        $pivotPrice = $this->normalizeAmount($package->pivot->price ?? 0);

        if ($pivotPrice > 0) {
            return $pivotPrice;
        }

        return $this->normalizeAmount($package->price ?? 0);
    }
}
