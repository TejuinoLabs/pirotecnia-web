<?php

namespace App\Services\IntelligentInventory;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryException;
use App\Services\Inventory\InventoryLocationService;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CaptureService
{
    public function access(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.capture');
    }

    public function owned(int $id, User $actor, bool $lock = false): object
    {
        $this->access($actor);
        $draft = Data::get('inventory_capture_drafts', $id, $lock);
        abort_unless($draft->context === 'inventory', 404);
        if ($draft->user_id !== $actor->id && app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($actor)) {
            $location = Data::json($draft->proposal)['location_id'] ?? null;
            abort_unless($location, 404);
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, (int) $location);
        }
        abort_unless($draft->user_id === $actor->id || ($draft->status === 'confirmed' && (Data::json($draft->proposal)['responsible_id'] ?? null) === $actor->id) || app(InventoryAccess::class)->allows($actor, 'inventory.capture.review'), 404);

        return $draft;
    }

    public function present(object $draft): array
    {
        $result = (array) $draft;
        foreach (['conversation', 'proposal', 'interpretation', 'receipt'] as $field) {
            $result[$field] = $draft->$field === null ? null : Data::json($draft->$field);
        }
        $result['evidence'] = DB::table('inventory_capture_evidence')->where('draft_id', $draft->id)->get(['id', 'mime', 'size', 'sha256', 'transcription', 'created_at'])->map(function ($file) use ($draft) {
            $duplicate = DB::table('inventory_capture_evidence as e')->join('inventory_capture_drafts as d', 'd.id', '=', 'e.draft_id')->where('e.sha256', $file->sha256)->where('d.id', '!=', $draft->id)->where('d.status', 'confirmed')->where('d.context', 'inventory')->exists();

            return (array) $file + ['possible_duplicate' => $duplicate];
        })->all();
        $correction = DB::table('inventory_capture_corrections')->where('draft_id', $draft->id)->first();
        $result['incidents'] = DB::table('inventory_capture_incidents')->where('draft_id', $draft->id)->get()->all();
        $result['correction_request'] = $correction ? (array) $correction : null;

        return $result;
    }

    public function create(User $actor, array $input): array
    {
        $this->access($actor);
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'text' => ['nullable', 'string', 'max:12000']])->validate();

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($actor, $data) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $draft = DB::table('inventory_capture_drafts')->where('user_id', $actor->id)->where('request_id', $data['request_id'])->first();
            if ($draft) {
                $text = Data::json($draft->conversation)[0]['text'] ?? '';
                Data::assert($draft->context === 'inventory' && $text === ($data['text'] ?? ''), 'La solicitud ya tiene otro contenido.', 'IDEMPOTENCY_KEY_CONFLICT');

                return $this->present($draft);
            }
            $id = Data::insert('inventory_capture_drafts', ['request_id' => $data['request_id'], 'user_id' => $actor->id,
                'conversation' => [['text' => $data['text'] ?? '', 'at' => now()->toIso8601String()]]]);

            return $this->present(Data::get('inventory_capture_drafts', $id));
        });
    }

    public function editable(object $draft, int $version): void
    {
        if ($draft->version !== $version || in_array($draft->status, ['confirmed', 'cancelled', 'rejected'], true)
            || ($draft->status === 'processing' && now()->diffInSeconds($draft->updated_at, true) < 300)) {
            throw new InventoryException('El borrador cambió o ya no puede editarse. Recárgalo.', 'DRAFT_CONFLICT', [], 409);
        }
    }

    public function process(int $id, User $actor, int $version, ?string $correction): array
    {
        $draft = app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($id, $actor, $version, $correction) {
            $draft = $this->owned($id, $actor, true);
            $this->editable($draft, $version);
            $history = Data::json($draft->conversation);
            if ($correction !== null && trim($correction) !== '') {
                $history[] = ['text' => $correction, 'at' => now()->toIso8601String()];
            }
            Data::assert(collect($history)->contains(fn ($message) => trim($message['text']) !== '') || DB::table('inventory_capture_evidence')->where('draft_id', $id)->exists(), 'Escribe un mensaje o adjunta evidencia.');
            Data::assert(count($history) <= 30, 'Máximo 30 correcciones por borrador.');
            Data::update('inventory_capture_drafts', $id, ['conversation' => $history, 'version' => $version + 1, 'status' => 'processing', 'error' => null]);

            return Data::get('inventory_capture_drafts', $id);
        });
        try {
            $files = DB::table('inventory_capture_evidence')->where('draft_id', $id)->orderBy('id')->get();
            foreach ($files as $file) {
                if ($file->mime !== 'application/pdf' && ! str_starts_with($file->mime, 'image/') && ! $file->transcription) {
                    $file->transcription = app(CaptureTranscriber::class)->transcribe($file->path);
                    Data::update('inventory_capture_evidence', $file->id, ['transcription' => $file->transcription]);
                }
            }
            $raw = app(CaptureInterpreter::class)->interpret(Data::json($draft->conversation), $draft->proposal ? Data::json($draft->proposal) : null, $files->all());
            $proposal = $this->resolve($raw);
            DB::table('inventory_capture_drafts')->where('id', $id)->where('version', $version + 1)->where('status', 'processing')->update(Data::encode([
                'proposal' => $proposal, 'interpretation' => $raw, 'status' => 'needs_information', 'updated_at' => now(),
            ]));
        } catch (\Throwable $e) {
            // Do not log provider bodies, evidence, tokens or personal capture text.
            DB::table('inventory_capture_drafts')->where('id', $id)->where('version', $version + 1)->where('status', 'processing')->update([
                'status' => 'processing_error', 'error' => 'No se pudo interpretar la captura. Puedes reintentar o revisar manualmente.', 'updated_at' => now(),
            ]);
        }

        return $this->present($this->owned($id, $actor));
    }

    private function resolve(array $raw): array
    {
        $parsed = Validator::make($raw, [
            'type' => ['present', 'nullable', 'in:entry,issue,return,transfer'],
            'items' => ['present', 'array', 'max:50'], 'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['present', 'nullable', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'items.*.unit' => ['present', 'nullable', 'string', 'max:100'],
            'responsible' => ['nullable', 'string', 'max:255'], 'event' => ['nullable', 'string', 'max:255'],
            'supplier' => ['nullable', 'string', 'max:255'], 'date' => ['nullable', 'date_format:Y-m-d'], 'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['present', 'nullable', 'string', 'max:2000'], 'warnings' => ['present', 'array', 'max:20'], 'warnings.*' => ['string', 'max:1000'],
        ])->validate();
        $parsed['items'] = array_map(function ($line) {
            $candidates = app(CatalogResolver::class)->candidates($line['name']);
            $exact = array_values(array_filter($candidates, fn ($p) => $p['score'] >= 95));

            return $line + ['product_id' => count($exact) === 1 ? $exact[0]['id'] : null, 'candidates' => $candidates, 'asset_ids' => [], 'custody_id' => null];
        }, $parsed['items']);

        // Names remain hints. Explicit server-backed user/event selection is required.
        return $parsed + ['location_id' => null, 'destination_id' => null, 'responsible_id' => null, 'event_id' => null, 'document_reviewed' => false, 'duplicate_reviewed' => false];
    }

    public function save(int $id, User $actor, int $version, array $proposal): array
    {
        $data = $this->validateProposal($proposal);

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($id, $actor, $version, $data) {
            $draft = $this->owned($id, $actor, true);
            $this->editable($draft, $version);
            Data::update('inventory_capture_drafts', $id, ['proposal' => $data, 'version' => $version + 1, 'status' => 'pending_confirmation', 'error' => null]);
            app(AuditService::class)->record($actor->id, 'capture_reviewed', 'inventory_capture', $id, $data, Data::json($draft->proposal));

            return $this->present(Data::get('inventory_capture_drafts', $id));
        });
    }

    private function validateProposal(array $proposal): array
    {
        return Validator::make($proposal, [
            'type' => ['required', 'in:entry,issue,return,transfer'],
            'location_id' => ['required', 'integer', 'exists:inventory_locations,id'],
            'destination_id' => ['nullable', 'integer', 'exists:inventory_locations,id'],
            'responsible_id' => ['nullable', 'integer', 'exists:users,id'], 'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'supplier' => ['nullable', 'string', 'max:255'], 'date' => ['nullable', 'date_format:Y-m-d'], 'reference' => ['nullable', 'string', 'max:255'], 'notes' => ['nullable', 'string', 'max:2000'],
            'document_reviewed' => ['required', 'boolean'], 'duplicate_reviewed' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.name' => ['nullable', 'string', 'max:255'], 'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'items.*.unit' => ['required', 'string', 'max:100'],
            'items.*.asset_ids' => ['present', 'array', 'max:100'], 'items.*.asset_ids.*' => ['integer', 'distinct', 'exists:inventory_assets,id'],
            'items.*.custody_id' => ['nullable', 'integer', 'exists:inventory_capture_custodies,id'],
        ])->validate();
    }

    public function cancel(int $id, User $actor, int $version): array
    {
        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($id, $actor, $version) {
            $draft = $this->owned($id, $actor, true);
            $this->editable($draft, $version);
            Data::update('inventory_capture_drafts', $id, ['status' => 'cancelled', 'version' => $version + 1]);
            app(AuditService::class)->record($actor->id, 'capture_cancelled', 'inventory_capture', $id);

            return $this->present(Data::get('inventory_capture_drafts', $id));
        });
    }

    public function confirm(int $id, User $actor, int $version): array
    {
        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($id, $actor, $version) {
            $draft = $this->owned($id, $actor, true);
            if ($draft->status === 'confirmed') {
                return $this->present($draft);
            }
            $this->editable($draft, $version);
            Data::assert($draft->status === 'pending_confirmation', 'Revisa la propuesta antes de confirmar.');
            $p = $this->validateProposal(Data::json($draft->proposal));
            $permission = match ($p['type']) {
                'entry' => app(InventoryAccess::class)->allows($actor, 'inventory.capture.receive') ? 'inventory.capture.receive' : 'inventory.adjust', 'issue', 'transfer' => 'inventory.dispatch', 'return' => 'inventory.return'
            };
            app(InventoryAccess::class)->authorize($actor, $permission);
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, (int) $p['location_id']);
            if (($p['destination_id'] ?? null) && $p['type'] !== 'transfer') {
                app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, (int) $p['destination_id']);
            }
            $location = Data::get('inventory_locations', $p['location_id']);
            app(InventoryLocationService::class)->assertStorage($location);
            if ($p['type'] === 'transfer') {
                Data::assert(! empty($p['destination_id']) && $p['destination_id'] !== $p['location_id'], 'Selecciona otro almacén de destino.');
                app(InventoryLocationService::class)->assertStorage(Data::get('inventory_locations', $p['destination_id']));
            }
            if ($p['event_id'] ?? null) {
                Data::assert($p['type'] !== 'issue', 'Para una salida de evento utiliza la preparación y entrega física: así se consume su propia reserva una sola vez.');
                Data::activeEvent($p['event_id']);
            }
            if (in_array($p['type'], ['issue', 'return'])) {
                Data::assert(! empty($p['responsible_id']) && DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')->where('users.id', $p['responsible_id'])->where('users.status', 'active')->where('employees.status', 'active')->lockForUpdate()->first(['employees.id']) !== null, 'Selecciona un empleado activo como responsable.');
                if ($p['event_id'] ?? null) {
                    Data::assert(DB::table('employee_event')->join('employees', 'employees.id', '=', 'employee_id')->where('event_id', $p['event_id'])->where('employees.user_id', $p['responsible_id'])->exists(), 'El responsable no está asignado al evento.');
                }
            }
            $evidence = $this->present($draft)['evidence'];
            Data::assert(! collect($evidence)->contains('possible_duplicate', true) || ($p['duplicate_reviewed'] ?? false), 'La evidencia ya aparece en una operación confirmada. Revisa el posible duplicado.');
            $products = Product::whereIn('id', array_column($p['items'], 'product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $p['items'] = array_map(fn ($line) => array_replace($line, ['name' => $products[$line['product_id']]->display_name]), $p['items']);
            if ($p['type'] === 'transfer') {
                foreach ($p['items'] as $line) {
                    Data::assert(CatalogResolver::normalize($products[$line['product_id']]->unit) === CatalogResolver::normalize($line['unit']), 'La unidad no coincide con el catálogo.');
                }
                $service = app(\App\Services\Inventory\InventoryTransferService::class);
                $transfer = $service->create($actor, ['request_id' => $draft->request_id, 'from_location_id' => $p['location_id'], 'to_location_id' => $p['destination_id'], 'notes' => ($p['notes'] ?? '').' · Captura revisada #'.$id, 'items' => array_map(fn ($line) => collect($line)->only(['product_id', 'quantity', 'asset_ids'])->all(), $p['items'])], $id);
                $sent = $service->transition($transfer['transfer']->id, $actor, 'send');
                $receipt = ['folio' => 'IC-'.str_pad((string) $id, 8, '0', STR_PAD_LEFT), 'movement_ids' => $sent['items']->pluck('sent_movement_id')->all(), 'transfer_id' => $sent['transfer']->id, 'transfer_status' => 'in_transit', 'confirmed_by' => $actor->id, 'confirmed_at' => now()->toIso8601String(), 'proposal' => $p];
                Data::update('inventory_capture_drafts', $id, ['status' => 'confirmed', 'receipt' => $receipt, 'version' => $version + 1]);
                app(AuditService::class)->record($actor->id, 'capture_transfer_sent', 'inventory_capture', $id, $receipt);

                return $this->present(Data::get('inventory_capture_drafts', $id));
            }
            $movements = [];
            $usedAssets = [];
            foreach (collect($p['items'])->sortBy('product_id') as $line) {
                $product = $products[$line['product_id']];
                Data::assert($product->active && $product->tracks_inventory, 'Artículo inactivo o sin control de inventario.');
                Data::assert(CatalogResolver::normalize($product->unit) === CatalogResolver::normalize($line['unit']), 'La unidad no coincide con el catálogo. No se convierten cajas a piezas automáticamente.');
                if ($product->requires_document_review) {
                    app(InventoryAccess::class)->authorize($actor, 'inventory.capture.regulated');
                    Data::assert(($p['document_reviewed'] ?? false) && ! empty($p['reference']) && collect($evidence)->contains(fn ($e) => str_starts_with($e['mime'], 'image/') || $e['mime'] === 'application/pdf'), 'El artículo requiere revisión humana, referencia y evidencia documental.');
                    Data::assert(empty($p['event_id']), 'Para artículos regulados de eventos usa preparación, pase, entrega y devolución existentes.');
                }
                $quantity = (float) $line['quantity'];
                if (in_array($p['type'], ['issue', 'transfer'])) {
                    $stock = app(InventoryAvailabilityService::class)->stock($product, $p['location_id'], demandProjection: []);
                    Data::assert($stock['available_stock'] >= $quantity, 'Stock disponible insuficiente; se conservan reservas y protección.', 'INVENTORY_STOCK_INSUFFICIENT');
                }
                $assets = $line['asset_ids'];
                Data::assert(! array_intersect($usedAssets, $assets), 'Un activo no puede repetirse.');
                $usedAssets = array_merge($usedAssets, $assets);
                Data::assert($product->tracks_individual_assets ? count($assets) == $quantity : count($assets) === 0, 'Identifica cada activo individual; su cantidad debe coincidir.');
                if ($p['type'] === 'return') {
                    Data::assert(! empty($line['custody_id']), 'Selecciona la entrega original.');
                    $custody = Data::get('inventory_capture_custodies', $line['custody_id'], true);
                    Data::assert($custody->product_id === $product->id && $custody->responsible_id === $p['responsible_id'] && $custody->event_id === ($p['event_id'] ?? null), 'La entrega no corresponde al artículo, responsable o evento.');
                    Data::assert(round((float) $custody->returned_quantity + $quantity, 3) <= (float) $custody->quantity, 'La devolución excede lo pendiente.');
                    Data::assert($custody->asset_id ? $assets === [$custody->asset_id] : $assets === [], 'Identifica el activo de la entrega.');
                    Data::update('inventory_capture_custodies', $custody->id, ['returned_quantity' => round((float) $custody->returned_quantity + $quantity, 3)]);
                }
                foreach (collect($assets)->sort() as $assetId) {
                    $asset = Data::get('inventory_assets', $assetId, true);
                    Data::assert($asset->product_id === $product->id && ($asset->condition === 'good' || ($p['type'] === 'return' && $asset->condition === 'inspection')), 'Activo incorrecto o no disponible.');
                    if ($p['type'] === 'entry') {
                        Data::assert($asset->location_id === null && $asset->responsible_id === null && ! DB::table('inventory_capture_custodies')->where('asset_id', $assetId)->exists(), 'Activo ya incorporado; usa una devolución.');
                    } elseif ($p['type'] === 'return') {
                        Data::assert($asset->responsible_id === $p['responsible_id'] && $asset->location_id === null, 'El activo no está bajo esa custodia.');
                    } else {
                        Data::assert($asset->location_id === $p['location_id'] && $asset->responsible_id === null, 'El activo no está en el almacén.');
                    }
                    Data::update('inventory_assets', $assetId, ['location_id' => $p['type'] === 'issue' ? null : ($p['type'] === 'transfer' ? $p['destination_id'] : $p['location_id']), 'responsible_id' => $p['type'] === 'issue' ? $p['responsible_id'] : null]);
                }
                if ($p['type'] === 'issue' && $product->is_returnable) {
                    foreach ($assets ?: [null] as $assetId) {
                        Data::insert('inventory_capture_custodies', ['draft_id' => $id, 'product_id' => $product->id, 'asset_id' => $assetId, 'responsible_id' => $p['responsible_id'], 'event_id' => $p['event_id'] ?? null, 'quantity' => $assetId ? 1 : $quantity]);
                    }
                }
                Data::assert($p['type'] !== 'return' || $product->is_returnable, 'Esta entrega no es retornable.');
                $from = in_array($p['type'], ['issue', 'transfer']) ? $p['location_id'] : null;
                $to = $p['type'] === 'transfer' ? $p['destination_id'] : ($p['type'] === 'issue' ? null : $p['location_id']);
                $type = match ($p['type']) {
                    'entry' => 'adjustment_in', 'issue' => 'adjustment_out', 'return' => 'event_return', 'transfer' => 'transfer'
                };
                $movements[] = app(InventoryMovementService::class)->record($product->id, $quantity, $from, $to, $type, $actor->id, ($p['notes'] ?? '') ?: 'Captura revisada '.$id, 'intelligent_capture', $id, $p['reference'] ?? null);
            }
            $receipt = ['folio' => 'IC-'.str_pad((string) $id, 8, '0', STR_PAD_LEFT), 'movement_ids' => $movements, 'confirmed_by' => $actor->id, 'confirmed_at' => now()->toIso8601String(), 'proposal' => $p];
            Data::update('inventory_capture_drafts', $id, ['status' => 'confirmed', 'receipt' => $receipt, 'version' => $version + 1]);
            app(AuditService::class)->record($actor->id, 'capture_confirmed', 'inventory_capture', $id, $receipt);

            return $this->present(Data::get('inventory_capture_drafts', $id));
        }, 3);
    }

    public function requestCorrection(int $id, User $actor, string $reason): array
    {
        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($id, $actor, $reason) {
            $draft = $this->owned($id, $actor, true);
            Data::assert($draft->status === 'confirmed', 'Solo se corrigen capturas confirmadas.');
            Data::assert(empty(Data::json($draft->receipt)['transfer_id']), 'Confirma la recepción del traslado y registra un traslado de regreso para corregirlo.');
            if (! DB::table('inventory_capture_corrections')->where('draft_id', $id)->exists()) {
                Data::insert('inventory_capture_corrections', ['draft_id' => $id, 'requested_by' => $actor->id, 'reason' => $reason]);
                app(AuditService::class)->record($actor->id, 'capture_correction_requested', 'inventory_capture', $id, ['reason' => $reason]);
            }

            return $this->present($draft);
        });
    }

    /** Compensate the entire latest capture, preserving the original receipt and every ledger row. */
    public function compensate(int $id, User $actor): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.adjust');

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($id, $actor) {
            $draft = $this->owned($id, $actor, true);
            $request = DB::table('inventory_capture_corrections')->where('draft_id', $id)->lockForUpdate()->first();
            Data::assert($request !== null, 'Primero registra una solicitud de corrección con motivo.');
            if ($request->status === 'compensated') {
                return $this->present($draft);
            }
            Data::assert(empty(Data::json($draft->receipt)['transfer_id']), 'El traslado conserva su historial. Confirma su recepción y registra un traslado de regreso; no se revierte la captura para inventar una devolución.');
            $p = Data::json($draft->receipt)['proposal'];
            $products = Product::whereIn('id', array_column($p['items'], 'product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $moves = DB::table('inventory_movements')->where('source_type', 'intelligent_capture')->where('source_id', $id)->orderByDesc('id')->get();
            Data::assert($moves->isNotEmpty(), 'La captura no tiene movimientos.');
            foreach ($products as $product) {
                Data::assert(! DB::table('inventory_movements')->where('product_id', $product->id)->where('id', '>', $moves->max('id'))->exists(), 'Hay operaciones posteriores; se requiere conciliación antes de compensar esta captura.');
                if ($product->requires_document_review) {
                    app(InventoryAccess::class)->authorize($actor, 'inventory.capture.regulated');
                }
            }
            $ids = [];
            foreach ($moves as $move) {
                if ($move->to_location_id) {
                    $available = app(InventoryAvailabilityService::class)->stock($products[$move->product_id], $move->to_location_id, demandProjection: []);
                    Data::assert($available['available_stock'] >= (float) $move->quantity, 'La compensación afectaría stock reservado o protegido.');
                }
                $ids[] = app(InventoryMovementService::class)->record($move->product_id, (float) $move->quantity, $move->to_location_id, $move->from_location_id, 'correction', $actor->id, $request->reason, 'intelligent_capture_correction', $id);
            }
            $closedCustodies = [];
            foreach ($p['items'] as $line) {
                if ($p['type'] === 'issue' && ! in_array($line['product_id'], $closedCustodies, true)) {
                    $custodies = DB::table('inventory_capture_custodies')->where('draft_id', $id)->where('product_id', $line['product_id'])->lockForUpdate()->get();
                    foreach ($custodies as $custody) {
                        Data::assert((float) $custody->returned_quantity === 0.0, 'La entrega ya tiene devoluciones; requiere conciliación.');
                        Data::update('inventory_capture_custodies', $custody->id, ['returned_quantity' => $custody->quantity]);
                    }
                    $closedCustodies[] = $line['product_id'];
                } elseif ($p['type'] === 'return') {
                    $custody = Data::get('inventory_capture_custodies', $line['custody_id'], true);
                    Data::assert((float) $custody->returned_quantity >= (float) $line['quantity'], 'El saldo de custodia cambió.');
                    Data::update('inventory_capture_custodies', $custody->id, ['returned_quantity' => round((float) $custody->returned_quantity - (float) $line['quantity'], 3)]);
                }
                foreach ($line['asset_ids'] as $asset) {
                    Data::get('inventory_assets', $asset, true);
                    $location = match ($p['type']) {
                        'entry', 'return' => null, default => $p['location_id']
                    };
                    Data::update('inventory_assets', $asset, ['location_id' => $location, 'responsible_id' => $p['type'] === 'return' ? $p['responsible_id'] : null]);
                }
            }
            Data::update('inventory_capture_corrections', $request->id, ['status' => 'compensated', 'authorized_by' => $actor->id, 'movement_ids' => $ids]);
            app(AuditService::class)->record($actor->id, 'capture_compensated', 'inventory_capture', $id, ['reason' => $request->reason, 'movement_ids' => $ids]);

            return $this->present($draft);
        }, 3);
    }

    public function incident(int $id, User $actor, array $input): array
    {
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'description' => ['required', 'string', 'min:5', 'max:2000'], 'asset_id' => ['nullable', 'integer', 'exists:inventory_assets,id']])->validate();

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($id, $actor, $data) {
            $draft = $this->owned($id, $actor, true);
            Data::assert($draft->status === 'confirmed', 'La incidencia requiere un movimiento confirmado.');
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $existing = DB::table('inventory_capture_incidents')->where('created_by', $actor->id)->where('request_id', $data['request_id'])->first();
            if ($existing) {
                Data::assert($existing->draft_id === $id && $existing->description === $data['description'] && $existing->asset_id === ($data['asset_id'] ?? null), 'La solicitud ya tiene otro contenido.');

                return $this->present($draft);
            }
            if ($data['asset_id'] ?? null) {
                $p = Data::json($draft->proposal);
                Data::assert(in_array($data['asset_id'], array_merge(...array_column($p['items'], 'asset_ids')), true), 'El activo no pertenece a esta captura.');
                $asset = Data::get('inventory_assets', $data['asset_id'], true);
                Data::update('inventory_assets', $asset->id, ['condition' => 'inspection']);
            }
            $incident = Data::insert('inventory_capture_incidents', $data + ['draft_id' => $id, 'created_by' => $actor->id]);
            app(AuditService::class)->record($actor->id, 'capture_incident_reported', 'inventory_capture', $id, ['incident_id' => $incident]);

            return $this->present($draft);
        }, 3);
    }

    public function resolveIncident(int $id, User $actor, string $resolution): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.adjust');

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($id, $actor, $resolution) {
            $incident = Data::get('inventory_capture_incidents', $id, true);
            $draft = $this->owned($incident->draft_id, $actor, true);
            if ($incident->status === 'resolved') {
                return $this->present($draft);
            }
            Data::update('inventory_capture_incidents', $id, ['status' => 'resolved', 'resolved_by' => $actor->id, 'resolution' => $resolution]);
            if ($incident->asset_id && ! DB::table('inventory_capture_incidents')->where('asset_id', $incident->asset_id)->where('status', 'open')->exists()) {
                Data::get('inventory_assets', $incident->asset_id, true);
                Data::update('inventory_assets', $incident->asset_id, ['condition' => 'good']);
            }
            app(AuditService::class)->record($actor->id, 'capture_incident_resolved', 'inventory_capture', $draft->id, ['incident_id' => $id, 'resolution' => $resolution]);

            return $this->present($draft);
        }, 3);
    }
}
