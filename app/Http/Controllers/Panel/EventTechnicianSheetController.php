<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Events\EventTechnicianSheet;
use Illuminate\Http\Request;

class EventTechnicianSheetController extends Controller
{
    public function show(Request $request, int $event, EventTechnicianSheet $s)
    {
        $s->authorize($request->user(), $event);

        return view('panel.inventory.operations', ['area' => 'events', 'section' => 'sheet', 'eventId' => $event, 'catalogs' => [], 'permissions' => app(\App\Services\Authorization\AuthorizationService::class)->effective($request->user()), 'selectedCatalog' => null, 'selectedPackage' => null, 'summary' => null, 'inventoryOverview' => false, 'inventoryRestricted' => false, 'preparationReturn' => null]);
    }
}
