<?php

namespace App\Services\PublicCatalog;

use App\Models\User;
use App\Services\Cashier\PosAccess;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Manual fulfilment of non-pyrotechnic requests. Inventory remains owned by the existing sale workflow. */
final class PublicRequestShipments
{
    public const LABELS = ['pending' => 'Pendiente de preparación', 'preparing' => 'En preparación', 'ready' => 'Listo para enviar', 'sent' => 'Enviado', 'in_transit' => 'En tránsito', 'out_for_delivery' => 'En reparto', 'delivered' => 'Entregado', 'incident' => 'Incidencia', 'returned' => 'Devuelto', 'collected' => 'Recogido'];

    private const TRANSITIONS = [
        'pending' => ['preparing', 'incident'], 'preparing' => ['ready', 'incident'], 'ready' => ['preparing', 'sent', 'incident'],
        'sent' => ['in_transit', 'out_for_delivery', 'delivered', 'incident', 'returned'],
        'in_transit' => ['out_for_delivery', 'delivered', 'incident', 'returned'],
        'out_for_delivery' => ['delivered', 'incident', 'returned'], 'delivered' => ['returned', 'incident'], 'collected' => ['returned', 'incident'], 'returned' => [],
    ];

    public function available(): bool
    {
        return config('public_requests.delivery_tracking_enabled', true) && Schema::hasTable('public_request_shipments');
    }

    public function fingerprint(array $items): string
    {
        $lines = array_map(fn ($line) => [(int) $line['presentation_id'], (int) $line['product_id'], (string) $line['quantity']], $items);
        sort($lines);

        return hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
    }

    public function transitions(object $shipment): array
    {
        if ($shipment->status === 'incident') {
            return array_values(array_filter([$shipment->resume_status, $shipment->sent_at ? 'returned' : null]));
        }
        $next = self::TRANSITIONS[$shipment->status] ?? [];
        if ($shipment->mode === 'pickup') {
            $next = $shipment->status === 'ready' ? ['preparing', 'collected', 'incident'] : array_values(array_diff($next, ['sent', 'in_transit', 'out_for_delivery', 'delivered']));
        }

        return $next;
    }

    public function label(string $status, string $mode): string
    {
        return $status === 'ready' && $mode === 'pickup' ? 'Listo para recoger' : (self::LABELS[$status] ?? 'Estado por revisar');
    }

    private function canManage(User $actor, object $request): bool
    {
        return app(PosAccess::class)->allows($actor, 'sales.record_own') && ((int) $request->assigned_to === (int) $actor->id || app(PosAccess::class)->allows($actor, 'settings.manage'));
    }

    public function view(object $request, ?User $actor = null, ?int $beforeEvent = null): array
    {
        if (! $this->available()) {
            return ['enabled' => false, 'shipments' => [], 'items' => [], 'all_delivered' => false, 'can_manage' => false];
        }
        if ($actor) {
            app(PosAccess::class)->authorize($actor, 'sales.record_own');
        }
        $confirmed = Data::json($request->items);
        $customer = json_decode(Crypt::decryptString($request->customer), true, flags: JSON_THROW_ON_ERROR);
        $mode = ($customer['delivery_method'] ?? ($request->delivery_quote ? 'legacy' : 'pickup')) === 'pickup' ? 'pickup' : 'shipping';
        $eligibility = null;
        try {
            app(NonPyrotechnicRequestItems::class)->assert($confirmed);
        } catch (InventoryException $error) {
            $eligibility = $error->getMessage();
        }
        $rows = DB::table('public_request_shipments')->where('request_id', $request->id)->orderBy('number')->get();
        $lines = DB::table('public_request_shipment_items')->whereIn('shipment_id', $rows->pluck('id'))->get()->groupBy('shipment_id');
        $eventPage = DB::table('public_request_shipment_events')->where('request_id', $request->id)->when($beforeEvent, fn ($query) => $query->where('id', '<', $beforeEvent))->orderByDesc('id')->limit(100)->get(['id', 'shipment_id', 'action', 'to_status', 'occurred_at', 'created_at', 'customer_note', 'actor_id', 'reason', 'internal_note']);
        $events = $eventPage->groupBy('shipment_id');
        $hash = $this->fingerprint($confirmed);
        $canManage = $actor && $this->canManage($actor, $request) && $eligibility === null;
        $projected = $rows->map(function ($row) use ($actor, $lines, $events, $hash, $canManage) {
            $result = collect((array) $row)->only(['uuid', 'number', 'mode', 'status', 'revision', 'responsible_label', 'carrier', 'tracking_number', 'tracking_url', 'customer_note'])->all();
            foreach (['created_at', 'updated_at', 'sent_at', 'delivered_at', 'estimated_from', 'estimated_until'] as $field) {
                $result[$field] = $row->$field ? Carbon::parse($row->$field, 'UTC')->toIso8601String() : null;
            }
            $result['label'] = $this->label($row->status, $row->mode);
            $result['preparation_stale'] = ! $row->sent_at && ! hash_equals($row->content_hash, $hash);
            $result['content_locked'] = (bool) $row->sent_at;
            $result['items'] = ($lines[$row->id] ?? collect())->map(fn ($line) => collect((array) $line)->only(['product_id', 'presentation_id', 'name', 'presentation_label', 'quantity'])->all())->all();
            $result['history'] = ($events[$row->id] ?? collect())->map(function ($event) use ($actor, $row) {
                $data = ['id' => $event->id, 'action' => $event->action, 'label' => $this->label($event->to_status, $row->mode), 'occurred_at' => Carbon::parse($event->occurred_at, 'UTC')->toIso8601String(), 'recorded_at' => Carbon::parse($event->created_at, 'UTC')->toIso8601String(), 'customer_note' => $event->customer_note, 'author' => 'Equipo San Rafael'];
                if ($actor) {
                    $data += ['actor_id' => $event->actor_id, 'reason' => $event->reason ? Crypt::decryptString($event->reason) : null, 'internal_note' => $event->internal_note ? Crypt::decryptString($event->internal_note) : null];
                }

                return $data;
            })->all();
            if ($actor) {
                $result += ['internal_note' => $row->internal_note ? Crypt::decryptString($row->internal_note) : '', 'responsible_id' => $row->responsible_id, 'delivered_by' => $row->delivered_by, 'sale_id' => $row->sale_id, 'allowed_transitions' => $canManage ? array_values(array_filter($this->transitions($row), fn ($status) => $row->sent_at || ! in_array($status, ['sent', 'collected']) || app(PosAccess::class)->allows($actor, 'inventory.dispatch'))) : []];
            }

            return $result;
        })->all();
        $totals = array_map(function ($line) use ($rows, $lines) {
            $allocated = $delivered = $departed = 0;
            foreach ($rows as $shipment) {
                $quantity = (int) ($lines[$shipment->id] ?? collect())->where('presentation_id', $line['presentation_id'])->sum('quantity');
                if ($shipment->status !== 'returned') {
                    $allocated += $quantity;
                    if ($shipment->sent_at) {
                        $departed += $quantity;
                    }
                }
                if (in_array($shipment->status, ['delivered', 'collected'])) {
                    $delivered += $quantity;
                }
            }

            return ['presentation_id' => $line['presentation_id'], 'name' => $line['name'], 'presentation_label' => $line['presentation_label'], 'confirmed' => (int) $line['quantity'], 'allocated' => $allocated, 'departed' => $departed, 'delivered' => $delivered, 'pending' => max(0, (int) $line['quantity'] - $delivered), 'unallocated' => max(0, (int) $line['quantity'] - $allocated)];
        }, $confirmed);

        return ['history_before' => $eventPage->count() === 100 ? $eventPage->min('id') : null, 'enabled' => true, 'mode' => $mode, 'eligible' => $eligibility === null, 'eligibility_message' => $eligibility, 'can_manage' => (bool) $canManage, 'can_correct' => $canManage && app(PosAccess::class)->allows($actor, 'settings.manage'), 'shipments' => $projected, 'items' => $totals, 'all_delivered' => $totals !== [] && collect($totals)->every(fn ($line) => $line['pending'] === 0), 'timezone' => 'America/Mexico_City'];
    }

    public function mutate(User $actor, int $requestId, array $input, ?string $uuid = null): array
    {
        abort_unless($this->available(), 503, 'El seguimiento de entregas no está disponible.');
        $data = Validator::make($input, [
            'operation_id' => 'required|uuid', 'action' => 'required|in:create,status,details,reprepare,correction', 'revision' => 'required_unless:action,create|integer|min:0',
            'status' => 'required_if:action,status,correction|in:'.implode(',', array_keys(self::LABELS)),
            'items' => 'required_if:action,create,reprepare|array|min:1|max:50', 'items.*.presentation_id' => 'required|integer|distinct', 'items.*.quantity' => 'required|integer|min:1|max:999999',
            'responsible_id' => 'nullable|integer|exists:users,id', 'responsible_label' => 'nullable|string|max:100', 'carrier' => 'nullable|string|max:100', 'tracking_number' => 'nullable|string|max:120', 'tracking_url' => 'nullable|url:https|max:2048',
            'estimated_from' => 'nullable|date', 'estimated_until' => 'nullable|date|after_or_equal:estimated_from', 'occurred_at' => 'nullable|date',
            'customer_note' => 'nullable|string|max:2000', 'internal_note' => 'nullable|string|max:3000', 'reason' => 'required_if:action,reprepare,correction|nullable|string|min:5|max:1000',
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['revision' => 'versión de la entrega', 'operation_id' => 'referencia de operación', 'status' => 'estado', 'items' => 'contenido de la entrega', 'items.*.quantity' => 'cantidad', 'items.*.presentation_id' => 'presentación', 'tracking_url' => 'enlace de seguimiento', 'occurred_at' => 'fecha real', 'estimated_from' => 'inicio de la estimación', 'estimated_until' => 'fin de la estimación', 'customer_note' => 'observación visible', 'internal_note' => 'nota interna', 'reason' => 'motivo'])->validate();
        $hash = hash('sha256', json_encode([$actor->id, $uuid, $data], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $requestId, $data, $hash, $uuid) {
            $request = DB::table('public_catalog_requests')->where('id', $requestId)->lockForUpdate()->firstOrFail();
            abort_unless($this->canManage($actor, $request), 403, 'Solo el encargado asignado o un administrador puede actualizar esta entrega.');
            $old = DB::table('public_request_shipment_events')->where('request_id', $requestId)->where('operation_id', $data['operation_id'])->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash), 409, 'La referencia de operación ya corresponde a otro cambio.');

                return $this->view($request, $actor);
            }
            $confirmed = Data::json($request->items);
            app(NonPyrotechnicRequestItems::class)->assert($confirmed);
            $customer = json_decode(Crypt::decryptString($request->customer), true, flags: JSON_THROW_ON_ERROR);
            $mode = ($customer['delivery_method'] ?? ($request->delivery_quote ? 'legacy' : 'pickup')) === 'pickup' ? 'pickup' : 'shipping';
            $shipment = $uuid ? DB::table('public_request_shipments')->where('request_id', $requestId)->where('uuid', $uuid)->lockForUpdate()->firstOrFail() : null;
            Data::assert(($shipment === null) === ($data['action'] === 'create'), 'La acción no corresponde a esta entrega.');
            if (! $shipment) {
                Data::assert(in_array($request->status, ['confirmed', 'preparing', 'ready', 'authorized_delivery', 'completed']), 'Confirma la revisión de la solicitud antes de preparar entregas.');
                app(RequestCollaboration::class)->assertReady($requestId);
                $id = DB::table('public_request_shipments')->insertGetId(['uuid' => (string) Str::uuid(), 'request_id' => $requestId, 'number' => 1 + (int) DB::table('public_request_shipments')->where('request_id', $requestId)->max('number'), 'mode' => $mode, 'status' => $mode === 'pickup' ? 'preparing' : 'pending', 'revision' => 0, 'content_hash' => $this->fingerprint($confirmed), 'responsible_id' => $actor->id, 'created_at' => now()->utc(), 'updated_at' => now()->utc()]);
                $shipment = DB::table('public_request_shipments')->find($id);
            } else {
                abort_unless((int) $shipment->revision === (int) $data['revision'], 409, 'Otra persona actualizó el envío. Recarga antes de guardar.');
            }
            if (! $shipment->sent_at) {
                Data::assert(! in_array($request->status, ['cancelled', 'rejected']), 'La solicitud está cerrada y no admite nuevas salidas.');
                Data::assert($shipment->mode === $mode, 'Cambió la modalidad de entrega. Revisa la preparación.');
            }
            $values = $this->metadata($data, $shipment->mode);
            $before = $shipment->status;
            $next = in_array($data['action'], ['status', 'correction']) ? $data['status'] : $before;
            $occurred = isset($data['occurred_at']) ? Carbon::parse($data['occurred_at'], 'America/Mexico_City')->utc() : now()->utc();
            Data::assert($occurred->lte(now()->utc()->addMinute()) && $occurred->gte(Carbon::parse($request->created_at, config('app.timezone'))->utc()), 'La fecha real debe estar entre la creación de la solicitud y el momento actual.');
            if ($data['action'] === 'correction') {
                app(PosAccess::class)->authorize($actor, 'settings.manage');
                Data::assert($shipment->mode !== 'pickup' || ! in_array($next, ['sent', 'in_transit', 'out_for_delivery', 'delivered']), 'La recogida en sucursal no admite estados de transporte.');
                Data::assert(! $shipment->sent_at || in_array($next, ['sent', 'in_transit', 'out_for_delivery', 'delivered', 'collected', 'incident', 'returned']), 'No se puede borrar la salida histórica de una entrega.');
                Data::assert(! in_array($next, ['sent', 'in_transit', 'out_for_delivery', 'delivered', 'collected', 'returned']) || $shipment->sent_at, 'Una corrección no sustituye el registro normal de salida.');
            } elseif ($data['action'] === 'status') {
                Data::assert(in_array($next, $this->transitions($shipment), true), 'La transición no está disponible para el estado actual.');
            }
            if ($shipment->sent_at) {
                Data::assert($occurred->gte(Carbon::parse($shipment->sent_at, 'UTC')), 'La actualización no puede ser anterior a la salida registrada.');
            }
            Data::assert($shipment->mode === 'pickup' || $next !== 'collected', 'Un envío a domicilio no utiliza el estado recogido.');
            if ($next === 'incident' && in_array($data['action'], ['status', 'correction'])) {
                Data::assert(mb_strlen(trim($data['customer_note'] ?? '')) >= 3, 'Explica la incidencia al cliente en las observaciones visibles.');
                $values['resume_status'] = $shipment->status === 'incident' ? $shipment->resume_status : $shipment->status;
            } elseif ($shipment->status === 'incident' && $next !== 'incident') {
                $values['resume_status'] = null;
            }
            if (in_array($data['action'], ['create', 'reprepare'])) {
                Data::assert(! $shipment->sent_at, 'El contenido ya salió; gestiona el cambio mediante una devolución o un nuevo envío.');
                $this->replaceItems($shipment, $data['items'], $confirmed);
                $values['content_hash'] = $this->fingerprint($confirmed);
                if ($data['action'] === 'reprepare') {
                    $next = 'preparing';
                    $values['resume_status'] = null;
                }
            }
            if (in_array($next, ['ready', 'sent', 'collected']) && ! $shipment->sent_at) {
                app(RequestCollaboration::class)->assertReady($requestId);
                Data::assert(in_array($request->status, ['confirmed', 'preparing', 'ready', 'authorized_delivery', 'completed']), 'La solicitud requiere revisión administrativa antes de dar la preparación por lista.');
                Data::assert(hash_equals($values['content_hash'] ?? $shipment->content_hash, $this->fingerprint($confirmed)), 'Los productos cambiaron. Actualiza la preparación antes de continuar.');
            }
            if (in_array($next, ['sent', 'collected']) && ! $shipment->sent_at) {
                app(PosAccess::class)->authorize($actor, 'inventory.dispatch');
                Data::assert(isset($data['occurred_at']), 'Registra la fecha y hora real de salida o recogida.');
                Data::assert(hash_equals($shipment->content_hash, $this->fingerprint($confirmed)), 'Los productos cambiaron. Actualiza la preparación antes de registrar la salida.');
                $this->assertAllocation($shipment, $confirmed);
                $values['sale_id'] = $this->confirmedSale($request, $shipment);
                $values['sent_at'] = $occurred;
            }
            if (in_array($next, ['delivered', 'collected']) && ! in_array($before, ['delivered', 'collected'])) {
                Data::assert(isset($data['occurred_at']), 'Registra la fecha y hora real de entrega.');
                Data::assert(! $shipment->sent_at || $occurred->gte(Carbon::parse($shipment->sent_at, 'UTC')), 'La entrega no puede ser anterior a la salida.');
                $values['delivered_at'] = $occurred;
                $values['delivered_by'] = $actor->id;
            }
            $revision = (int) $shipment->revision + 1;
            DB::table('public_request_shipments')->where('id', $shipment->id)->update($values + ['status' => $next, 'revision' => $revision, 'updated_at' => now()->utc()]);
            $current = DB::table('public_request_shipments')->find($shipment->id);
            if ($before === 'returned' && $next !== 'returned') {
                $this->assertAllocation($current, $confirmed);
                $this->confirmedSale($request, $current);
            }
            $snapshot = ['shipment' => collect((array) $current)->except(['internal_note'])->all(), 'items' => DB::table('public_request_shipment_items')->where('shipment_id', $shipment->id)->get()->toArray()];
            $eventId = DB::table('public_request_shipment_events')->insertGetId(['request_id' => $requestId, 'shipment_id' => $shipment->id, 'operation_id' => $data['operation_id'], 'payload_hash' => $hash, 'revision' => $revision, 'action' => $data['action'], 'from_status' => $data['action'] === 'create' ? null : $before, 'to_status' => $next, 'actor_id' => $actor->id, 'occurred_at' => $occurred, 'customer_note' => $data['customer_note'] ?? null, 'internal_note' => empty($data['internal_note']) ? null : Crypt::encryptString($data['internal_note']), 'reason' => empty($data['reason']) ? null : Crypt::encryptString($data['reason']), 'snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), 'created_at' => now()->utc(), 'updated_at' => now()->utc()]);
            app(AuditService::class)->record($actor->id, 'public_request_shipment_'.$data['action'], 'public_catalog_request', $requestId, ['shipment_id' => $shipment->id, 'event_id' => $eventId, 'from' => $before, 'to' => $next]);
            if ($before !== $next && in_array($next, ['sent', 'out_for_delivery', 'incident', 'delivered', 'collected'])) {
                app(RequestCollaboration::class)->notifyCustomer($request);
                app(RequestAttention::class)->notify($request, 'shipment:'.$eventId, 'Actualización de entrega: '.$this->label($next, $shipment->mode), ['shipment_uuid' => $shipment->uuid]);
            }

            return $this->view($request, $actor);
        }, 3);
    }

    private function metadata(array $data, string $mode): array
    {
        $values = array_intersect_key($data, array_flip(['responsible_id', 'responsible_label', 'carrier', 'tracking_number', 'tracking_url', 'customer_note']));
        if ($mode === 'pickup') {
            Data::assert(empty($values['carrier']) && empty($values['tracking_number']) && empty($values['tracking_url']), 'La recogida en sucursal no utiliza transportista ni guía.');
        }
        if (! empty($values['tracking_url'])) {
            Data::assert(! parse_url($values['tracking_url'], PHP_URL_USER) && ! parse_url($values['tracking_url'], PHP_URL_PASS), 'El enlace de seguimiento no debe incluir credenciales.');
        }
        foreach (['estimated_from', 'estimated_until'] as $field) {
            if (array_key_exists($field, $data)) {
                $values[$field] = $data[$field] ? Carbon::parse($data[$field], 'America/Mexico_City')->utc() : null;
            }
        }
        if (array_key_exists('internal_note', $data)) {
            $values['internal_note'] = $data['internal_note'] ? Crypt::encryptString($data['internal_note']) : null;
        }

        return $values;
    }

    private function replaceItems(object $shipment, array $items, array $confirmed): void
    {
        $source = collect($confirmed)->keyBy('presentation_id');
        DB::table('public_request_shipment_items')->where('shipment_id', $shipment->id)->delete();
        foreach ($items as $item) {
            $line = $source->get($item['presentation_id']);
            Data::assert($line !== null, 'Un artículo ya no forma parte de la solicitud confirmada.');
            DB::table('public_request_shipment_items')->insert(['shipment_id' => $shipment->id, 'product_id' => $line['product_id'], 'presentation_id' => $line['presentation_id'], 'name' => $line['name'], 'presentation_label' => $line['presentation_label'], 'quantity' => $item['quantity']]);
        }
        $this->assertAllocation($shipment, $confirmed);
    }

    private function assertAllocation(object $shipment, array $confirmed): void
    {
        $allocated = DB::table('public_request_shipment_items as i')->join('public_request_shipments as s', 's.id', '=', 'i.shipment_id')->where('s.request_id', $shipment->request_id)->where('s.status', '!=', 'returned')->selectRaw('i.presentation_id, SUM(i.quantity) as quantity')->groupBy('i.presentation_id')->get();
        $source = collect($confirmed)->keyBy('presentation_id');
        foreach ($allocated as $line) {
            Data::assert($source->has($line->presentation_id) && (int) $line->quantity <= (int) $source[$line->presentation_id]['quantity'], 'Las cantidades asignadas a los envíos superan las confirmadas. Revisa la preparación.');
        }
    }

    private function confirmedSale(object $request, object $shipment): int
    {
        $draft = $request->draft_id ? DB::table('pos_drafts')->where('id', $request->draft_id)->first() : null;
        $sale = $draft && $draft->status === 'confirmed' && $draft->sale_id ? DB::table('sales')->where('id', $draft->sale_id)->lockForUpdate()->first() : null;
        Data::assert($sale && $sale->status === 'completed' && $sale->uses_operational_inventory, 'La salida requiere una venta confirmada mediante el flujo existente del POS. No se generará otra salida de inventario.');
        $sold = app(\App\Services\Inventory\SaleService::class)->items($sale->id)->get();
        foreach (DB::table('public_request_shipment_items')->where('shipment_id', $shipment->id)->get() as $line) {
            $quantity = $sold->where('product_id', $line->product_id)->where('presentation_id', $line->presentation_id)->sum('quantity');
            $alreadySent = DB::table('public_request_shipment_items as i')->join('public_request_shipments as s', 's.id', '=', 'i.shipment_id')->where('s.request_id', $request->id)->where('s.id', '!=', $shipment->id)->whereNotNull('s.sent_at')->where('s.status', '!=', 'returned')->where('i.presentation_id', $line->presentation_id)->sum('i.quantity');
            Data::assert((float) $quantity >= (int) $line->quantity + (int) $alreadySent, 'El contenido del envío no coincide con las presentaciones de la venta confirmada.');
        }

        return (int) $sale->id;
    }

    public function assertSaleMutable(int $saleId): void
    {
        if (Schema::hasTable('public_request_shipments')) {
            Data::assert(! DB::table('public_request_shipments')->where('sale_id', $saleId)->whereNotNull('sent_at')->where('status', '!=', 'returned')->exists(), 'Esta venta tiene entregas que ya salieron. Gestiona la devolución o un nuevo envío sin modificar su contenido histórico.');
        }
    }
}
