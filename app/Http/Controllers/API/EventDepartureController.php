<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Inventory\EventDepartureService;
use App\Services\Inventory\InventoryData;
use App\Services\Mobile\MobileContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EventDepartureController extends Controller
{
    public function index(Request $request, EventDepartureService $service)
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:150'], 'mine' => ['sometimes', 'boolean'], 'history' => ['sometimes', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($service->page($request->user(), $filters))->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $departure, EventDepartureService $service)
    {
        return response()->json(['data' => $service->show($request->user(), $departure)])->header('Cache-Control', 'private, no-store');
    }

    private function eventRules(): array
    {
        return ['event_ids' => ['required', 'array', 'min:1', 'max:30'], 'event_ids.*' => ['required', 'integer', 'distinct', 'exists:events,id'],
            'expected_versions' => ['required', 'array'], 'expected_versions.*' => ['required', 'integer', 'min:1'],
            'technician_id' => ['required', 'integer', 'exists:users,id'], 'compatibility_reviewed' => ['sometimes', 'boolean'],
            'planned_at' => ['nullable', 'date'], 'return_due_at' => ['nullable', 'date', 'after_or_equal:planned_at'], 'notes' => ['nullable', 'string', 'max:2000']];
    }

    public function store(Request $request, EventDepartureService $service)
    {
        $data = $request->validate(['request_id' => ['required', 'uuid']] + $this->eventRules());
        foreach (['planned_at', 'return_due_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = \Carbon\CarbonImmutable::parse($data[$field], config('event_operations.timezone'))->setTimezone(config('app.timezone'))->toDateTimeString();
            }
        }

        return response()->json(['data' => $service->create($request->user(), $data), 'operation_id' => $data['request_id']])->header('Cache-Control', 'private, no-store');
    }

    public function mutate(Request $request, int $departure, string $action, EventDepartureService $service)
    {
        $rules = ['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'integer', 'min:1'], 'notes' => ['nullable', 'string', 'max:2000'], 'occurred_at' => ['nullable', 'date']];
        if ($action === 'add_events') {
            $rules += $this->eventRules();
        }
        if ($action === 'assign_kit') {
            $rules += ['kit_id' => ['required', 'integer', 'exists:event_kits,id'], 'kit_version' => ['required', 'integer', 'min:1']];
        }
        if ($action === 'extend') {
            $rules['return_due_at'] = ['required', 'date', 'after:now'];
        }
        if ($action === 'release_pending') {
            $rules += ['line_ids' => ['required', 'array', 'min:1', 'max:500'], 'line_ids.*' => ['required', 'integer', 'distinct']];
        }
        if (in_array($action, ['receive', 'correct_delivery', 'cancel_handoff', 'issue_pass', 'release'], true)) {
            $rules['handoff_id'] = ['required', 'integer', 'exists:event_departure_handoffs,id'];
        }
        if (in_array($action, ['deliver', 'receive', 'correct_delivery'], true)) {
            $rules += ['items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'], 'items.*.notes' => ['nullable', 'string', 'max:2000']];
            if ($action === 'deliver') {
                $rules += ['items.*.line_id' => ['required', 'integer', 'distinct'], 'items.*.asset_ids' => ['sometimes', 'array', 'max:500'], 'items.*.asset_ids.*' => ['required', 'integer', 'distinct', 'exists:inventory_assets,id']];
                $rules += ['items.*.asset_codes' => ['sometimes', 'array', 'max:500'], 'items.*.asset_codes.*' => ['required', 'string', 'distinct', 'max:150']];
            } else {
                $rules['items.*.item_id'] = ['required', 'integer', 'distinct'];
            }
            if ($action === 'receive') {
                $rules['items.*.condition'] = ['sometimes', 'in:good,damaged'];
                $rules += ['items.*.asset_codes' => ['sometimes', 'array', 'max:500'], 'items.*.asset_codes.*' => ['required', 'string', 'distinct', 'max:150']];
            }
        }
        if ($action === 'issue_pass') {
            $rules += ['item_ids' => ['sometimes', 'array', 'min:1', 'max:500'], 'item_ids.*' => ['required', 'integer', 'distinct'], 'partial_confirmed' => ['sometimes', 'boolean']];
        }
        $data = $request->validate($rules);
        if (! empty($data['return_due_at'])) {
            $data['return_due_at'] = \Carbon\CarbonImmutable::parse($data['return_due_at'], config('event_operations.timezone'))->setTimezone(config('app.timezone'))->toDateTimeString();
        }
        if (! empty($data['occurred_at'])) {
            abort_if(\Carbon\CarbonImmutable::parse($data['occurred_at'])->gt(now()->addMinutes(5)), 422, 'La fecha efectiva no puede estar en el futuro.');
            $data['occurred_at'] = \Carbon\CarbonImmutable::parse($data['occurred_at'], config('event_operations.timezone'))->setTimezone(config('app.timezone'))->toDateTimeString();
        }

        return response()->json(['data' => $service->mutate($request->user(), $departure, $action, $data), 'operation_id' => $data['request_id']])->header('Cache-Control', 'private, no-store');
    }

    public function pass(Request $request, int $departure, EventDepartureService $service)
    {
        $row = InventoryData::get('event_departures', $departure);
        $service->authorize($request->user(), $row);
        $pass = DB::table('event_departure_passes')->where('departure_id', $departure)->orderByDesc('id')->first();
        $handoff = $pass ? DB::table('event_departure_handoffs')->where('id', $pass->handoff_id)->first() : null;
        $valid = $pass && ! $pass->revoked_at && $pass->expires_at >= now()->toDateTimeString() && (int) $pass->departure_version === (int) $row->version && $handoff?->status === 'authorized';

        return response()->json(['data' => ['departure_id' => $departure, 'status' => $valid ? 'valid' : ($handoff?->released_at ? 'historical' : 'blocked'), 'valid_for_departure' => $valid, 'pass' => $pass ? (array) $pass : null, 'server_timestamp' => MobileContract::utc(now()), 'message' => $valid ? 'Pase emitido por el servidor.' : ($handoff?->released_at ? 'Comprobante histórico; no autoriza otra salida.' : 'Falta verificación vigente o emisión del pase.')]])->header('Cache-Control', 'private, no-store');
    }
}
