<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Events\EventTechnicianSheet;
use App\Services\Inventory\EventPhysicalPreparation;
use App\Services\Inventory\IdempotencyService;
use Illuminate\Http\Request;

class EventTechnicianSheetController extends Controller
{
    public function show(Request $r, int $event, EventTechnicianSheet $s)
    {
        return response()->json(['data' => $s->show($r->user(), $event)])->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $r, int $event, EventTechnicianSheet $s)
    {
        return response()->json($s->history($r->user(), $event))->header('Cache-Control', 'private, no-store');
    }

    public function capture(Request $r, int $event, int $requirement, EventPhysicalPreparation $s)
    {
        $data = $r->validate(['request_id' => ['required', 'uuid'], 'status' => ['required', 'in:ready,unavailable,pending'], 'expected_fingerprint' => ['required', 'string', 'size:64'], 'quantity' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3'], 'product_id' => ['nullable', 'integer', 'exists:products,id'], 'notes' => ['nullable', 'string', 'max:2000'], 'asset_ids' => ['sometimes', 'array', 'max:200'], 'asset_ids.*' => ['integer', 'distinct', 'exists:inventory_assets,id'], 'asset_codes' => ['sometimes', 'array', 'max:200'], 'asset_codes.*' => ['string', 'distinct', 'max:150']]);
        $s->authorizeCapture($r->user(), $data, $requirement);
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($r->user(), $event);
        try {
            $result = app(IdempotencyService::class)->run($r->user()->id, $data['request_id'], 'event:'.$event.':line-capture:'.$requirement, $data, fn () => $s->save($event, $requirement, $data, $r->user()), conflictStatus: 409);
        } catch (\App\Services\Inventory\InventoryException $e) {
            if ($e->status === 422) {
                $e->status = 409;
            }throw $e;
        }

        return response()->json(['data' => $result, 'operation_id' => $data['request_id']])->header('Cache-Control', 'private, no-store');
    }
}
