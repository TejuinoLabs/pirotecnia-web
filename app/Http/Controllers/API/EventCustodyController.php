<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Inventory\EventCollectionService;
use App\Services\Inventory\EventCustodyService;
use App\Services\Inventory\EventCustodyTransferService;
use Illuminate\Http\Request;

class EventCustodyController extends Controller
{
    public function returnReport(Request $r, int $report, \App\Services\Inventory\EventCustodyReconciliationService $s)
    {
        return $this->output($s->showReport($r->user(), $report));
    }

    public function reportReturn(Request $r, \App\Services\Inventory\EventCustodyReconciliationService $s)
    {
        $rules = $this->operationRules(true) + ['items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.dispatch_item_id' => ['required', 'integer', 'distinct'], 'items.*.notes' => ['nullable', 'string', 'max:2000']];
        foreach (['consumed', 'returned', 'damaged', 'lost'] as $kind) {
            $rules['items.*.quantity_'.$kind] = ['required', 'numeric', 'min:0', 'decimal:0,3'];
        }
        $data = $r->validate($rules);

        return $this->output($s->report($r->user(), $data), $data['request_id']);
    }

    public function adjust(Request $r, \App\Services\Inventory\EventCustodyReconciliationService $s)
    {
        $data = $r->validate(array_replace($this->operationRules(true), ['notes' => ['required', 'string', 'max:2000']]) + ['custodian_id' => ['required', 'integer', 'exists:users,id'], 'kind' => ['required', 'in:consumption,loss'], 'stage' => ['required', 'in:field,transit'], 'items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.dispatch_item_id' => ['required', 'integer', 'distinct'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3']]);

        return $this->output($s->adjust($r->user(), $data), $data['request_id']);
    }

    private function output(array $data, ?string $operation = null)
    {
        return response()->json(['data' => $data] + ($operation ? ['operation_id' => $operation] : []))->header('Cache-Control', 'private, no-store');
    }

    private function normalizeTime(array $data): array
    {
        if (! empty($data['occurred_at'])) {
            $data['occurred_at'] = \Carbon\CarbonImmutable::parse($data['occurred_at'], config('event_operations.timezone'))->setTimezone(config('app.timezone'))->toDateTimeString();
        }

        return $data;
    }

    private function operationRules(bool $custodyVersion = false): array
    {
        return ['request_id' => ['required', 'uuid'], 'expected_version' => $custodyVersion ? ['required', 'string', 'size:64'] : ['required', 'integer', 'min:1'], 'notes' => ['nullable', 'string', 'max:2000']];
    }

    private function timeRules(): array
    {
        return ['occurred_at' => ['nullable', 'date', 'before_or_equal:'.now()->addMinutes(5)->toIso8601String()]];
    }

    public function custody(Request $r, EventCustodyService $s, ?int $owner = null)
    {
        return $this->output($s->show($r->user(), $owner ?? $r->user()->id));
    }

    public function collections(Request $r, EventCollectionService $s)
    {
        return response()->json($s->page($r->user(), $r->validate(['history' => ['sometimes', 'boolean'], 'collector_id' => ['sometimes', 'integer', 'min:1']])))->header('Cache-Control', 'private, no-store');
    }

    public function collection(Request $r, int $collection, EventCollectionService $s)
    {
        return $this->output($s->show($r->user(), $collection));
    }

    public function collect(Request $r, EventCollectionService $s)
    {
        $data = $r->validate($this->operationRules(true) + $this->timeRules() + ['custodian_id' => ['required', 'integer', 'exists:users,id'], 'location_note' => ['nullable', 'string', 'max:500'], 'items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.dispatch_item_id' => ['required', 'integer', 'distinct'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'], 'items.*.condition' => ['sometimes', 'in:good,damaged,inspection'], 'items.*.notes' => ['nullable', 'string', 'max:2000'], 'intake' => ['sometimes', 'array'], 'intake.warehouse_location_id' => ['required_with:intake', 'integer', 'exists:inventory_locations,id'], 'intake.damaged_location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'], 'intake.notes' => ['nullable', 'string', 'max:2000']]);

        return $this->output($s->collect($r->user(), $this->normalizeTime($data)), $data['request_id']);
    }

    public function extend(Request $r, int $collection, EventCollectionService $s)
    {
        $data = $r->validate(array_replace($this->operationRules(), ['notes' => ['required', 'string', 'max:2000']]) + ['intake_due_at' => ['required', 'date', 'after:now']]);
        $data['intake_due_at'] = \Carbon\CarbonImmutable::parse($data['intake_due_at'], config('event_operations.timezone'))->setTimezone(config('app.timezone'))->toDateTimeString();

        return $this->output($s->extend($r->user(), $collection, $data), $data['request_id']);
    }

    public function intake(Request $r, int $collection, EventCollectionService $s)
    {
        $data = $r->validate($this->operationRules() + $this->timeRules() + ['warehouse_location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'damaged_location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'], 'items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.collection_item_id' => ['required', 'integer', 'distinct'], 'items.*.quantity_good' => ['required', 'numeric', 'min:0', 'decimal:0,3'], 'items.*.quantity_damaged' => ['required', 'numeric', 'min:0', 'decimal:0,3'], 'items.*.notes' => ['nullable', 'string', 'max:2000']]);

        return $this->output($s->intake($r->user(), $collection, $this->normalizeTime($data)), $data['request_id']);
    }

    public function transfers(Request $r, EventCustodyTransferService $s)
    {
        return response()->json($s->page($r->user(), $r->validate(['history' => ['sometimes', 'boolean'], 'mine' => ['sometimes', 'boolean']])))->header('Cache-Control', 'private, no-store');
    }

    public function transfer(Request $r, int $transfer, EventCustodyTransferService $s)
    {
        return $this->output($s->show($r->user(), $transfer));
    }

    public function propose(Request $r, EventCustodyTransferService $s)
    {
        $data = $r->validate(array_replace($this->operationRules(true), ['notes' => ['required', 'string', 'max:2000']]) + ['kit_loan_id' => ['nullable', 'integer', 'exists:event_kit_loans,id'], 'recipient_id' => ['required', 'integer', 'exists:users,id'], 'items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.dispatch_item_id' => ['required', 'integer', 'distinct'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3']]);

        return $this->output($s->create($r->user(), $data), $data['request_id']);
    }

    public function resolve(Request $r, int $transfer, string $action, EventCustodyTransferService $s)
    {
        $rules = $this->operationRules();
        if ($action === 'accept') {
            $rules += ['items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.item_id' => ['required', 'integer', 'distinct'], 'items.*.quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3']];
        }
        $data = $r->validate($rules);

        return $this->output($s->mutate($r->user(), $transfer, $action, $data), $data['request_id']);
    }
}
