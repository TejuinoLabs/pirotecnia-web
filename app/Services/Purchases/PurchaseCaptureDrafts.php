<?php

namespace App\Services\Purchases;

use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\PurchaseReceiptService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/** Incomplete capture is a draft, never a purchase, payment or physical receipt. */
final class PurchaseCaptureDrafts
{
    public function organization(): string
    {
        return config('purchase_capture.organization');
    }

    public function authorize(User $user): void
    {
        app(InventoryAccess::class)->authorize($user, 'purchases.create');
        app(InventoryAccess::class)->authorize($user, 'purchases.view');
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('purchase_capture_drafts'), 503, 'La captura rápida no está disponible en este entorno. Contacta al administrador.');
    }

    public function record(User $user, string $id, bool $lock = false): object
    {
        $this->authorize($user);
        $query = DB::table('purchase_capture_drafts')->where('id', $id)->where('user_id', $user->id)->where('organization', $this->organization());

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    public function view(object $row): array
    {
        return ['id' => $row->id, 'revision' => (int) $row->revision, 'payload' => json_decode(Crypt::decryptString($row->payload), true, flags: JSON_THROW_ON_ERROR), 'updated_at' => $row->updated_at, 'purchase_id' => $row->purchase_id, 'has_document' => (bool) $row->file_path, 'file_mime' => $row->file_mime];
    }

    public function recent(User $user, ?string $before = null): array
    {
        $this->authorize($user);
        $cursor = $before ? $this->record($user, $before) : null;

        return DB::table('purchase_capture_drafts')->where('organization', $this->organization())->where('user_id', $user->id)->whereNull('purchase_id')->when($cursor, fn ($query) => $query->where(fn ($q) => $q->where('updated_at', '<', $cursor->updated_at)->orWhere(fn ($same) => $same->where('updated_at', $cursor->updated_at)->where('id', '<', $cursor->id))))->orderByDesc('updated_at')->orderByDesc('id')->limit(20)->get()->map(fn ($row) => $this->view($row))->all();
    }

    public function save(User $user, string $id, array $input): array
    {
        $this->authorize($user);
        $data = Validator::make($input, ['operation_id' => 'required|uuid', 'revision' => 'required|integer|min:0', 'payload' => 'required|array:purchase_date,supplier_name,expected_date,warehouse_location_id,tax,notes,items', 'payload.purchase_date' => 'nullable|date_format:Y-m-d', 'payload.expected_date' => 'nullable|date_format:Y-m-d', 'payload.supplier_name' => 'nullable|string|max:255', 'payload.warehouse_location_id' => 'nullable|integer|exists:inventory_locations,id', 'payload.tax' => ['nullable', 'string', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/D'], 'payload.notes' => 'nullable|string|max:2000', 'payload.items' => 'present|array|max:200', 'payload.items.*' => 'array:key,presentation_id,name,presentation,quantity,unit_cost,amount,source_description,reviewed', 'payload.items.*.key' => 'required|uuid|distinct', 'payload.items.*.presentation_id' => 'nullable|integer', 'payload.items.*.name' => 'nullable|string|max:1000', 'payload.items.*.presentation' => 'nullable|string|max:255', 'payload.items.*.quantity' => ['nullable', 'string', 'regex:/^\d{1,6}(?:\.\d{1,3})?$/D'], 'payload.items.*.unit_cost' => ['nullable', 'string', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/D'], 'payload.items.*.amount' => ['nullable', 'string', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/D'], 'payload.items.*.source_description' => 'nullable|string|max:1000', 'payload.items.*.reviewed' => 'required|boolean'])->setCustomMessages(['regex' => 'Usa decimales con punto y sin separadores de miles en :attribute.'])->setAttributeNames(['payload.purchase_date' => 'fecha del documento', 'payload.expected_date' => 'fecha esperada', 'payload.supplier_name' => 'proveedor', 'payload.tax' => 'impuestos', 'payload.items.*.quantity' => 'cantidad', 'payload.items.*.unit_cost' => 'costo unitario', 'payload.items.*.amount' => 'importe', 'payload.items.*.presentation_id' => 'presentación'])->validate();
        $this->validateReferences($data['payload']['items']);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $id, $data, $hash) {
            DB::table('purchase_capture_drafts')->insertOrIgnore(['id' => $id, 'organization' => $this->organization(), 'user_id' => $user->id, 'payload' => Crypt::encryptString('{}'), 'created_at' => now(), 'updated_at' => now()]);
            $row = $this->record($user, $id, true);
            abort_if($row->purchase_id, 409, 'Este borrador ya generó una compra. Abre el documento existente.');
            if ($row->last_operation === $data['operation_id']) {
                abort_unless(hash_equals($row->payload_hash, $hash), 409, 'La operación ya corresponde a otra captura.');

                return $this->view($row);
            }
            abort_unless((int) $row->revision === $data['revision'], 409, 'Otra pestaña guardó cambios. Conserva tu captura y compara el borrador antes de guardar.');
            DB::table('purchase_capture_drafts')->where('id', $id)->update(['payload' => Crypt::encryptString(json_encode($data['payload'], JSON_THROW_ON_ERROR)), 'revision' => $row->revision + 1, 'last_operation' => $data['operation_id'], 'payload_hash' => $hash, 'updated_at' => now()]);

            return $this->view($this->record($user, $id));
        }, 3);
    }

    private function validateReferences(array $items, bool $lock = false): array
    {
        $ids = array_values(array_filter(array_column($items, 'presentation_id')));
        $references = app(PurchaseCaptureCatalog::class)->references($ids, $lock);

        return $references;
    }

    public function confirm(User $user, string $id, int $revision): array
    {
        try {
            return DB::transaction(function () use ($user, $id, $revision) {
                $row = $this->record($user, $id, true);
                if ($row->purchase_id) {
                    return app(PurchaseReceiptService::class)->show($row->purchase_id);
                }
                abort_unless((int) $row->revision === $revision, 409, 'El borrador cambió. Revisa la versión guardada.');
                if ($row->file_hash) {
                    Data::assert(! DB::table('purchase_capture_drafts')->where('organization', $this->organization())->where('confirmed_document_hash', $row->file_hash)->exists(), 'Este documento original ya está asociado a una compra registrada. Revisa el listado antes de crear otro documento.');
                }
                $payload = json_decode(Crypt::decryptString($row->payload), true, flags: JSON_THROW_ON_ERROR);
                $references = $this->validateReferences($payload['items'], true);
                $items = [];
                $snapshots = [];
                foreach ($payload['items'] as $index => $line) {
                    Data::assert(! empty($line['presentation_id']) && ($line['reviewed'] ?? false), 'Revisa y vincula cada concepto antes de registrar la compra.');
                    $ref = $references[$line['presentation_id']];
                    $quantity = Fixed::parse((string) ($line['quantity'] ?? ''), 3);
                    Data::assert($quantity > 0, 'Captura una cantidad mayor a cero en cada concepto.');
                    $cost = isset($line['unit_cost']) && $line['unit_cost'] !== '' ? Fixed::parse($line['unit_cost']) : null;
                    $amount = isset($line['amount']) && $line['amount'] !== '' ? Fixed::parse($line['amount']) : null;
                    if ($cost === null && $amount !== null) {
                        $cost = intdiv($amount * 1000 + intdiv($quantity, 2), $quantity);
                    }
                    Data::assert($cost === null || $quantity <= intdiv(PHP_INT_MAX - 500, max(1, $cost)), 'El importe excede el rango seguro de cálculo. Divide el concepto.');
                    Data::assert($cost !== null, 'Falta el costo o importe del concepto '.($index + 1).'. El borrador se conserva.');
                    Data::assert($amount === null || Fixed::line($quantity, $cost) === $amount, 'El importe del concepto '.($index + 1).' no corresponde a un costo unitario de dos decimales. Revisa y confirma el costo; no se ajusta automáticamente.');
                    $items[] = ['product_id' => $ref['product_id'], 'quantity' => (string) $line['quantity'], 'unit_cost' => Fixed::money($cost), 'source_description' => $line['source_description'] ?? $line['name'] ?? $ref['name']];
                    $snapshots[] = $ref;
                }
                if (! empty($payload['warehouse_location_id'])) {
                    Data::assert(app(\App\Services\AuthorizationScopes\WarehouseScope::class)->locations($user, DB::table('inventory_locations'))->where('id', $payload['warehouse_location_id'])->exists(), 'No tienes acceso al destino de recepción seleccionado.');
                }
                $sum = 0;
                foreach ($items as $item) {
                    $sum += Fixed::line(Fixed::parse($item['quantity'], 3), Fixed::parse($item['unit_cost']));
                }
                Data::assert($sum <= 99999999999999 && $sum + Fixed::parse((string) ($payload['tax'] ?? '0')) <= 99999999999999, 'El total excede la capacidad del documento. Divide la captura.');
                $result = app(PurchaseReceiptService::class)->create(['administrative_only' => true, 'status' => 'ordered', 'purchase_date' => $payload['purchase_date'] ?? null, 'supplier_name' => $payload['supplier_name'] ?? null, 'warehouse_location_id' => $payload['warehouse_location_id'] ?? null, 'expected_date' => $payload['expected_date'] ?? null, 'tax' => $payload['tax'] ?? null, 'notes' => $payload['notes'] ?? null, 'items' => $items], $user->id);
                $stored = DB::table('operational_purchase_items')->where('purchase_id', $result['purchase']['id'])->orderBy('id')->get();
                foreach ($stored as $i => $item) {
                    DB::table('operational_purchase_items')->where('id', $item->id)->update(['presentation_id' => $snapshots[$i]['id'], 'presentation_label' => $snapshots[$i]['presentation']]);
                }
                DB::table('purchase_capture_drafts')->where('id', $id)->update(['purchase_id' => $result['purchase']['id'], 'confirmed_document_hash' => $row->file_hash, 'updated_at' => now()]);
                app(AuditService::class)->record($user->id, 'purchase_quick_capture_confirmed', 'purchase', $result['purchase']['id'], ['draft_id' => $id]);

                return app(PurchaseReceiptService::class)->show($result['purchase']['id']);
            }, 3);
        } catch (\Illuminate\Database\QueryException $error) {
            $row = $this->record($user, $id);
            if ($row->file_hash && DB::table('purchase_capture_drafts')->where('organization', $this->organization())->where('confirmed_document_hash', $row->file_hash)->exists()) {
                throw new \App\Services\Inventory\InventoryException('El mismo original ya generó una compra. Revisa el listado; no se creó otra compra.', 'PURCHASE_DOCUMENT_DUPLICATE', [], 409);
            }
            throw $error;
        }
    }

    public function attach(User $user, string $id, int $revision, UploadedFile $file): array
    {
        Validator::make(['file' => $file], ['file' => 'required|file|mimetypes:image/jpeg,image/png,image/webp,application/pdf|max:10240'])->validate();
        if (str_starts_with($file->getMimeType(), 'image/')) {
            $dimensions = @getimagesize($file->getRealPath());
            Data::assert($dimensions && $dimensions[0] * $dimensions[1] <= 40000000 && max($dimensions[0], $dimensions[1]) <= 12000, 'La imagen es demasiado grande o no se puede leer.');
        }

        return DB::transaction(function () use ($user, $id, $revision, $file) {
            $row = $this->record($user, $id, true);
            abort_if($row->purchase_id, 409, 'El documento registrado conserva su archivo original.');
            $hash = hash_file('sha256', $file->getRealPath());
            if ($hash === $row->file_hash) {
                return $this->view($row);
            }
            abort_unless((int) $row->revision === $revision, 409, 'El borrador cambió antes de adjuntar el documento.');
            // One original per draft. Explicitly preserve it; replacing requires a separate draft.
            Data::assert(! $row->file_path, 'Este borrador ya tiene un original. Inicia otro borrador para otro documento.');
            $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$file->getMimeType()];
            $path = 'purchase-captures/'.hash('sha256', $this->organization()).'/'.$user->id.'/'.$id.'/'.$hash.'.'.$extension;
            Data::assert(Storage::disk('local')->put($path, file_get_contents($file->getRealPath())), 'No se pudo conservar el documento original.');
            DB::table('purchase_capture_drafts')->where('id', $id)->update(['file_path' => $path, 'file_mime' => $file->getMimeType(), 'file_hash' => $hash, 'revision' => $row->revision + 1, 'updated_at' => now()]);

            return $this->view($this->record($user, $id));
        });
    }

    public function extract(User $user, string $id, int $revision): array
    {
        $row = $this->record($user, $id);
        abort_if($row->purchase_id, 409, 'La compra ya está registrada.');
        abort_unless((int) $row->revision === $revision && $row->file_path, 409, 'Adjunta el original y consulta la versión actual antes de extraer.');
        if ($row->extraction) {
            return json_decode(Crypt::decryptString($row->extraction), true);
        }
        $lease = now()->startOfSecond();
        $reserved = DB::table('purchase_capture_drafts')->where('id', $id)->where('revision', $revision)->whereNull('purchase_id')->whereNull('extraction')->where(fn ($query) => $query->whereNull('extracting_at')->orWhere('extracting_at', '<', now()->subMinutes(3)))->update(['extracting_at' => $lease]);
        abort_unless($reserved, 409, 'Este documento ya se está procesando. Consulta de nuevo en unos momentos.');
        try {
            // No database locks are held during the provider call.
            $result = app(PurchaseCaptureVision::class)->extract((object) ['mime' => $row->file_mime, 'path' => $row->file_path, 'transcription' => null]);
        } catch (\Throwable $error) {
            DB::table('purchase_capture_drafts')->where('id', $id)->where('extracting_at', $lease)->update(['extracting_at' => null]);
            if ($error instanceof \App\Services\Inventory\InventoryException) {
                throw $error;
            }
            throw new \App\Services\Inventory\InventoryException('No se pudo extraer una propuesta verificable. El original está conservado; reintenta o usa captura manual.', 'PURCHASE_VISION_FAILED', [], 503);
        }
        $matched = app(PurchaseCaptureCatalog::class)->matchMany(array_map(fn ($line) => ['description' => $line['description'], 'presentation' => $line['presentation']], $result['items']));
        foreach ($result['items'] as $index => &$line) {
            $line['match'] = ! $line['needs_review'] && $matched[$index]['status'] === 'identified' ? $matched[$index]['candidates'][0] : null;
            $line['match_status'] = $line['needs_review'] ? 'review' : $matched[$index]['status'];
        }
        unset($line);
        DB::table('purchase_capture_drafts')->where('id', $id)->where('revision', $revision)->whereNull('purchase_id')->where('extracting_at', $lease)->update(['extracting_at' => null, 'extraction' => Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR))]);

        return $result;
    }
}
