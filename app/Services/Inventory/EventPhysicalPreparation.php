<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use App\Services\AuthorizationScopes\EventResourceAccess;
use App\Services\AuthorizationScopes\WarehouseScope;
use Illuminate\Support\Facades\DB;

/** Physical checklist only. Does not reserve, count, pick or move inventory. */
class EventPhysicalPreparation
{
    private function fingerprint(array $requirement): string
    {
        return hash('sha256', json_encode(collect($requirement)->only(['id', 'product_id', 'requirement_type', 'quantity_required', 'snapshot', 'constraints'])->all(), JSON_THROW_ON_ERROR));
    }

    public function show(int $eventId): array
    {
        $event = InventoryData::get('events', $eventId);
        $actor = auth()->user();
        if ($actor) {
            app(WarehouseScope::class)->event($actor, $eventId);
        }
        $requirements = collect(app(EventRequirementService::class)->list($eventId))->reject(fn ($r) => in_array($r['status'], ['cancelled', 'closed']))->sortBy('id')->values();
        $records = DB::table('event_physical_preparation_items')->whereIn('event_requirement_id', $requirements->pluck('id'))->get()->keyBy('event_requirement_id');
        $products = Product::whereIn('id', $requirements->pluck('product_id')->merge($records->pluck('prepared_product_id'))->filter()->unique())->get()->keyBy('id');
        $rows = $requirements->map(function ($r) use ($records, $products) {
            $record = $records[$r['id']] ?? null;
            $fingerprint = $this->fingerprint($r);
            $current = $record && hash_equals($record->requirement_fingerprint, $fingerprint);
            $snapshot = $record ? InventoryData::json($record->snapshot) : [];
            $product = $products[$r['product_id']] ?? null;

            return ['id' => $r['id'], 'product_id' => $r['product_id'], 'name' => $product?->display_name ?? $r['snapshot']['product_name'] ?? $r['snapshot']['profile_name'] ?? $r['snapshot']['category_name'] ?? 'Producto por definir', 'quantity' => (float) $r['quantity_required'], 'unit' => $product?->unit ?? 'unidades', 'status' => $current ? $record->status : 'pending', 'prepared_product_id' => $current ? $record->prepared_product_id : null, 'prepared_name' => $current ? ($snapshot['prepared_name'] ?? null) : null, 'prepared_quantity' => $current ? $record->prepared_quantity : null, 'replacement' => $current && ($snapshot['replacement'] ?? false), 'expected_fingerprint' => hash('sha256', $fingerprint.':'.($record?->revision ?? 0)), 'needs_review' => $record && ! $current];
        })->all();
        $ready = collect($rows)->where('status', 'ready')->count();

        return ['event' => $actor && ! app(InventoryAccess::class)->allows($actor, 'events.financial.manage') ? app(EventResourceAccess::class)->operational($event) : (array) $event, 'requirements' => $rows, 'mutable' => ! in_array($event->status, ['closed', 'cancelled', 'draft', 'quote', 'quotation']) && in_array($event->logistics_status, ['pending', 'reserved', 'preparing', 'ready']), 'summary' => ['total' => count($rows), 'ready' => $ready, 'pending' => count($rows) - $ready, 'percent' => count($rows) ? round($ready / count($rows) * 100) : 0]];
    }

    public function save(int $eventId, int $requirementId, array $data, User $actor): array
    {
        app(InventoryAccess::class)->authorize($actor, 'events.prepare');
        app(WarehouseScope::class)->event($actor, $eventId);

        return DB::transaction(function () use ($eventId, $requirementId, $data, $actor) {
            $event = InventoryData::activeEvent($eventId); // Serializes checklist changes for the whole event.
            $current = $this->show($eventId);
            InventoryData::assert($current['mutable'], 'Este evento ya no permite editar la preparación física.');
            $row = collect($current['requirements'])->firstWhere('id', $requirementId);
            abort_unless($row, 404);
            InventoryData::assert(hash_equals($row['expected_fingerprint'], $data['expected_fingerprint']), 'El producto o su preparación cambió. Actualiza la pantalla antes de volver a guardar.', 'PHYSICAL_PREPARATION_CHANGED');
            $requirement = collect(app(EventRequirementService::class)->list($eventId))->firstWhere('id', $requirementId);
            $old = DB::table('event_physical_preparation_items')->where('event_requirement_id', $requirementId)->first();
            $productId = $data['status'] === 'ready' ? ($data['product_id'] ?? $row['product_id']) : null;
            $product = $productId ? Product::find($productId) : null;
            InventoryData::assert($data['status'] !== 'ready' || $product !== null, 'Selecciona el producto que preparaste físicamente.');
            $replacement = $product && (int) $product->id !== (int) $row['product_id'];
            $snapshot = ['requested_product_id' => $row['product_id'], 'requested_name' => $row['name'], 'requested_quantity' => $row['quantity'], 'prepared_name' => $product?->display_name, 'replacement' => (bool) $replacement];
            $values = ['status' => $data['status'], 'prepared_product_id' => $product?->id, 'prepared_quantity' => $product ? ($data['quantity'] ?? $row['quantity']) : null, 'requirement_fingerprint' => $this->fingerprint($requirement), 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'prepared_by' => $actor->id, 'revision' => ($old?->revision ?? 0) + 1, 'updated_at' => now()];
            DB::table('event_physical_preparation_items')->updateOrInsert(['event_requirement_id' => $requirementId], $values + ['created_at' => $old?->created_at ?? now()]);
            app(AuditService::class)->record($actor->id, 'physical_preparation_recorded', 'event_requirement', $requirementId, $values + ['event_id' => $eventId], $old ? (array) $old : []);
            $after = $this->show($eventId);
            $complete = $after['summary']['total'] > 0 && $after['summary']['pending'] === 0;
            $preparation = DB::table('event_preparations')->where('event_id', $eventId)->first();
            DB::table('event_preparations')->updateOrInsert(['event_id' => $eventId], ['status' => $complete ? 'ready' : 'in_progress', 'responsible_id' => $preparation?->responsible_id ?? $actor->id, 'started_at' => $preparation?->started_at ?? now(), 'completed_at' => $complete ? now() : null, 'created_at' => $preparation?->created_at ?? now(), 'updated_at' => now()]);
            InventoryData::update('events', $eventId, ['logistics_status' => $complete ? 'ready' : 'preparing']);

            return $this->show($eventId);
        }, 3);
    }
}
