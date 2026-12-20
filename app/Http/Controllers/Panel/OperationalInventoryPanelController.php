<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Panel\InventoryPanelView;
use Illuminate\Http\Request;

class OperationalInventoryPanelController extends Controller
{
    public function consolidated(Request $request)
    {
        return view('panel.inventory.preparation-consolidated', app(\App\Services\Inventory\EventPreparationBoard::class)->consolidated($request->user(), $request->all()));
    }

    public function index(Request $request, InventoryPanelView $panel)
    {
        $section = $request->route('section') ?? ($request->route('event') ? 'preparation' : 'inventory');
        $area = match ($section) {
            'purchases' => 'purchases', 'preparation', 'events', 'event-operations' => 'events', default => 'inventory'
        };

        return $panel->render($request, $section, $area);
    }
}
