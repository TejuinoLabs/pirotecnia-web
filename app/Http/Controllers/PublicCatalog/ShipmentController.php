<?php

namespace App\Http\Controllers\PublicCatalog;

use App\Http\Controllers\Controller;
use App\Services\PublicCatalog\PublicRequestShipments;
use App\Services\PublicCatalog\RequestCollaboration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ShipmentController extends Controller
{
    public function staff(Request $request, int $id, PublicRequestShipments $shipments, ?string $shipment = null)
    {
        $request->validate(['before_event_id' => 'nullable|integer|min:1']);
        $record = DB::table('public_catalog_requests')->where('id', $id)->firstOrFail();
        $data = $request->isMethod('GET') ? $shipments->view($record, $request->user(), $request->integer('before_event_id') ?: null) : $shipments->mutate($request->user(), $id, $request->all(), $shipment);

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function customer(Request $request, string $token, RequestCollaboration $collaboration, PublicRequestShipments $shipments)
    {
        $request->validate(['before_event_id' => 'nullable|integer|min:1']);
        $record = $collaboration->requestFromToken($token);

        return response()->json(['data' => $shipments->view($record, null, $request->integer('before_event_id') ?: null)])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
