<?php

namespace App\Http\Controllers\API;

use App\Core\Data\Entities\Event;
use App\Core\UseCases\Events\CreateEvent;
use App\Core\UseCases\Events\GetAllEvents;
use App\Core\UseCases\Events\GetEvent;
use App\Core\UseCases\Events\GetEventsByEmployee;
use App\Helper\PdfQuoteFiller;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\StoreEventRequest;
use Illuminate\Http\Request;

class EventController extends Controller
{
    //

    public function index(Request $request)
    {
        $access = app(\App\Services\Authorization\EventAccess::class);
        abort_unless($access->any($request->user(), 'events.view'), 403);
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($request->user())) {
            $query = $access->filter($request->user(), \App\Models\Event::query(), 'events.view');
            $page = $query->orderBy('event_date')->paginate(10);
            $events = $page->getCollection()->map(fn ($event) => app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational($event));

            return response()->success(['total' => $page->total(), 'total_pages' => $page->lastPage(), 'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'events' => $events], 200);
        }
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $events = app(GetAllEvents::class)->execute($request->get('page', 1));

        return response()->success($events, 200);
    }

    public function getEventsByEmployee(Request $request)
    {
        abort_unless($request->user()->status === 'active', 403);
        if ($request->user()->employee && $request->user()->employee->status !== 'active') {
            return response()->success(collect(['total' => 0, 'total_pages' => 1, 'current_page' => max(1, (int) $request->input('page', 1)), 'per_page' => 10, 'events' => []]), 200);
        }
        if (! $request->user()->employee) {
            return response()->success(collect(['total' => 0, 'total_pages' => 1, 'current_page' => max(1, (int) $request->input('page', 1)), 'per_page' => 10, 'events' => []]), 200);
        }
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($request->user())) {
            $query = \App\Models\Event::whereIn('id', app(\App\Services\Mobile\TechnicianEventService::class)->assignedIds($request->user()->id));
            app(\App\Services\Authorization\EventAccess::class)->filter($request->user(), $query, 'events.view_assigned');
            $page = $query->orderBy('event_date')->paginate(10);
            $events = $page->getCollection()->map(fn ($event) => app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational(app(GetEvent::class)->execute($event->id)));

            return response()->success(['total' => $page->total(), 'total_pages' => $page->lastPage(), 'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'events' => $events], 200);
        }
        $id = $request->user()->employee->id;
        $events = app(GetEventsByEmployee::class)->execute($id, $request->get('page', 1));
        $events['events'] = collect($events['events'])->map(function ($event) use ($request) {
            return (array) $event + ['materials_status' => app(\App\Services\Mobile\MobileMaterialsService::class)->summary($event->id, $request->user(), false)['materials_status']];
        });

        return response()->success(app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational($events), 200);
    }

    public function show(Request $request, int $id)
    {
        $actor = $request->user();
        $global = app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize($actor, $id);
        \App\Services\Inventory\InventoryData::get('events', $id);
        $event = app(GetEvent::class)->execute($id);
        abort_unless($event, 404);
        $pdfUrl = app(\App\Services\Events\MobileEventPdfLink::class)->url($actor, $id);
        $collectionSummary = app(\App\Services\Events\EventPdfDocument::class)->prepare($event);
        $record = \App\Models\Event::findOrFail($id);
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) && ! $global && ((int) $record->responsible_technician_id !== $actor->id || ! app(\App\Services\Inventory\InventoryAccess::class)->allowsEvent($actor, 'events.view_assigned', $id))) {
            $collectionSummary = null;
        }
        if (! $global) {
            $data = app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational($event);

            return response()->success($data + ['collection_summary' => $collectionSummary, 'pdf_url' => $pdfUrl, 'pdfUrl' => $pdfUrl], 200);
        }
        app(\App\Services\Events\EventPdfDocument::class)->store($event, false);
        $event->pdf_url = $pdfUrl;

        return response()->success(get_object_vars($event) + ['collection_summary' => $collectionSummary, 'pdfUrl' => $pdfUrl, 'contract_url' => app(\App\Services\Events\PublicContractLink::class)->url($event->id)], 200);
    }

    public function pdf(Request $request, int $id)
    {
        abort_unless(app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize($request->user(), $id), 403);
        // Refresh the private cache through the same authorized event projection.
        $this->show($request, $id);

        return app(\App\Services\Performance\EventPdfCache::class)->download($id);
    }

    public function store(StoreEventRequest $request)
    {
        $event = app(CreateEvent::class)->execute(Event::fromArray($request->all()));

        return $event ? get_object_vars($event) + ['contract_url' => app(\App\Services\Events\PublicContractLink::class)->url($event->id)] : $event;
    }

    private function generateContrato($data)
    {
        $package_names = implode(', ', $data->packages->pluck('name')->toArray());
        if ($package_names === '' && $data->products->isNotEmpty()) {
            $package_names = 'Paquete personalizado';
        }

        $items = $data->products->map(fn ($p) => [
            'descripcion' => $p->name,
            'cantidad' => $p->quantity,
            'precio' => $p->price,
        ])->toArray();

        $price = 0;
        foreach ($data->packages as $package) {
            $price += $package->price;
        }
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
            'total' => $price + $data->travel_expenses,
        ];
        $pdf = new PdfQuoteFiller;

        return $pdf->fill($data);
    }

    public function update(Request $request, $id)
    {
        return app(AdminIntegrationController::class)->updateEvent($request, (int) $id);
    }

    public function destroy(Request $request, $id)
    {
        return app(AdminIntegrationController::class)->destroyEvent($request, (int) $id);
    }
}
