<?php

namespace App\Presentation\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Panel\PanelNavigation;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function indexSettings(Request $request)
    {
        $panelNav = app(PanelNavigation::class)->build($request->user(), $request);

        return view('panel.settings.settings', compact('panelNav'));
    }
}
