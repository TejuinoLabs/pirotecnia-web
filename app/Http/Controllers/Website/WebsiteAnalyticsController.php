<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class WebsiteAnalyticsController extends Controller
{
    public function consent(Request $request)
    {
        $data = $request->validate(['choice' => ['required', 'in:accepted,declined']]);

        return response()->json(['saved' => true])->cookie('psr_analytics', $data['choice'], 60 * 24 * 180, '/', null, $request->isSecure(), true, false, 'lax')->header('Cache-Control', 'no-store');
    }
}
