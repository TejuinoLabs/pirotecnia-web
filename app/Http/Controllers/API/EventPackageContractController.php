<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Packages\EventPackageContracting;
use Illuminate\Http\Request;

class EventPackageContractController extends Controller
{
    public function show(Request $r, int $event, EventPackageContracting $s)
    {
        return response()->json(['data' => $s->show($r->user(), $event)])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $r, int $event, EventPackageContracting $s)
    {
        return response()->json(['data' => $s->attach($r->user(), $event, $r->all()), 'operation_id' => $r->input('request_id')])->header('Cache-Control', 'private, no-store');
    }
}
