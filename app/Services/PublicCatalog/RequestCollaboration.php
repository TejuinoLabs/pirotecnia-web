<?php

namespace App\Services\PublicCatalog;

use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Private versioned proposals. Acceptance never executes a transaction, movement or delivery. */
class RequestCollaboration
{
    public function available(): bool
    {
        return config('public_requests.collaboration_enabled') && Schema::hasTable('public_request_collaborations');
    }

    public function requestFromToken(string $token): object
    {
        try {
            $encrypted = base64_decode(strtr($token, '-_', '+/'), true);
            abort_unless($encrypted !== false && rtrim(strtr(base64_encode($encrypted), '+/', '-_'), '=') === $token, 404);
            $data = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(404);
        }
        abort_unless(($data['purpose'] ?? '') === 'public-request-tracking' && isset($data['id'], $data['uuid']), 404);

        return DB::table('public_catalog_requests')->where('id', $data['id'])->where('uuid', $data['uuid'])->firstOrFail();
    }

    public function initialize(object $request, string $phase = 'submitted'): void
    {
        if (! $this->available()) {
            return;
        }
        $existing = DB::table('public_request_collaborations')->where('request_id', $request->id)->first();
        if ($existing) {
            $original = json_decode(Crypt::decryptString($existing->original_snapshot), true);
            if (! isset($original['customer'])) {
                $original['customer'] = json_decode(Crypt::decryptString($request->customer), true);
                DB::table('public_request_collaborations')->where('id', $existing->id)->where('original_snapshot', $existing->original_snapshot)->update(['original_snapshot' => Crypt::encryptString(json_encode($original, JSON_THROW_ON_ERROR))]);
            }

            return;
        }
        $items = json_decode($request->items, true, flags: JSON_THROW_ON_ERROR);
        $old = DB::table('inventory_audits')->where('entity_type', 'public_catalog_request')->where('entity_id', $request->id)->where('action', 'public_request_items_updated')->orderBy('id')->value('old_values');
        $audited = $old ? json_decode($old, true) : null;
        $oldDelivery = DB::table('inventory_audits')->where('entity_type', 'public_catalog_request')->where('entity_id', $request->id)->where('action', 'public_delivery_quote_reviewed')->orderBy('id')->value('old_values');
        $originalDelivery = $oldDelivery ? json_decode($oldDelivery, true) : ($request->delivery_quote ? json_decode($request->delivery_quote, true) : null);
        $original = ['customer' => json_decode(Crypt::decryptString($request->customer), true), 'items' => $audited['items'] ?? $items, 'delivery' => $this->publicDelivery($originalDelivery), 'delivery_source' => $oldDelivery ? 'audit' : ((int) $request->revision === 0 ? 'submission' : 'legacy_capture'), 'source' => isset($audited['items']) ? 'audit' : ((int) $request->revision === 0 ? 'submission' : 'legacy_capture')];
        $snapshot = Crypt::encryptString(json_encode(['items' => $items, 'delivery' => $this->publicDelivery($request->delivery_quote ? json_decode($request->delivery_quote, true) : null)], JSON_THROW_ON_ERROR));
        DB::table('public_request_collaborations')->insertOrIgnore(['request_id' => $request->id, 'revision' => 0, 'original_snapshot' => Crypt::encryptString(json_encode($original, JSON_THROW_ON_ERROR)), 'snapshot' => $snapshot, 'phase' => $phase, 'attention' => 'administrator', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function authorizeStaff(User $actor, object $request, bool $write = false): void
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        if ($write) {
            abort_unless($request->assigned_to === null || (int) $request->assigned_to === $actor->id, 403, 'Otra persona está atendiendo esta solicitud.');
        }
    }

    public function state(int $id, ?User $actor = null, ?int $before = null): array
    {
        abort_unless($this->available(), 503, 'La colaboración no está habilitada.');
        $request = DB::table('public_catalog_requests')->find($id);
        abort_unless($request, 404);
        if ($actor) {
            $this->authorizeStaff($actor, $request);
        }
        $payment = app(MercadoPagoCheckout::class)->payment($id);
        $paymentLocked = $payment && ! in_array($payment->status, ['cancelled', 'refunded'], true);
        $this->initialize($request);
        $hub = DB::table('public_request_collaborations')->where('request_id', $id)->first();
        $decode = fn ($payload) => json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
        $history = DB::table('public_request_activities as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')->where('a.request_id', $id)->when($before !== null, fn ($q) => $q->where('a.revision', '<', $before))->orderByDesc('a.revision')->limit(100)->get(['a.*', 'u.name as author_name'])->map(fn ($a) => ['revision' => (int) $a->revision, 'action' => $a->action, 'author' => $a->actor_kind === 'customer' ? 'Cliente' : ($actor ? ($a->author_name ?: 'Equipo San Rafael') : 'Equipo San Rafael'), 'kind' => $a->actor_kind, 'created_at' => \Carbon\Carbon::parse($a->created_at, config('app.timezone'))->toIso8601String(), ...$decode($a->payload)])->all();

        $proposal = $hub->proposal_revision ? DB::table('public_request_activities')->where('request_id', $id)->where('revision', $hub->proposal_revision)->first() : null;
        $proposalData = $proposal ? $decode($proposal->payload) : [];
        $prior = $proposalData['before'] ?? ($proposal ? DB::table('public_request_activities')->where('request_id', $id)->where('revision', '<', $proposal->revision)->orderByDesc('revision')->value('payload') : null);
        $prior = is_string($prior) ? ($decode($prior)['snapshot'] ?? []) : ($prior ?? $decode($hub->original_snapshot));

        $staffMessage = DB::table('public_request_activities')->where('request_id', $id)->where('actor_kind', 'staff')->whereIn('action', ['propose', 'comment', 'information'])->where('revision', '>=', $hub->proposal_revision ?? 0)->orderByDesc('revision')->first();
        $staffPayload = $staffMessage ? $decode($staffMessage->payload) : [];

        $readOnly = $paymentLocked || (bool) $request->draft_id || in_array($request->status, ['completed', 'cancelled', 'rejected']);
        $presentation = app(RequestTrackingPresentation::class);
        $original = $decode($hub->original_snapshot);
        $draft = $decode($hub->snapshot);
        $original['items'] = $presentation->items($original['items']);
        $draft['items'] = $presentation->items($draft['items']);
        $canWrite = ! $actor || $request->assigned_to === null || (int) $request->assigned_to === (int) $actor->id;
        $actions = ['can_comment' => $canWrite, 'can_edit' => ! $readOnly && $canWrite, 'can_accept' => ! $actor && ! $readOnly && $proposal?->actor_kind === 'staff' && $hub->proposal_revision && (int) $hub->proposal_revision !== (int) $hub->accepted_revision, 'can_request_changes' => ! $actor && ! $readOnly && $proposal?->actor_kind === 'staff', 'can_submit' => ! $actor && ! $readOnly && $hub->phase === 'draft'];
        $delivery = app(PublicRequestShipments::class)->view($request, $actor);
        $unreadMessages = DB::table('public_request_activities')->where('request_id', $id)->where('actor_kind', 'staff')->where('revision', '>', $hub->customer_read_revision)->whereIn('action', ['comment', 'information', 'propose'])->count();

        return ['proposal_author' => $proposal?->actor_kind, 'administrator_action' => $staffMessage?->action, 'administrator_message' => $staffPayload['message'] ?? null, 'change_summary' => $proposal?->actor_kind === 'staff' ? $this->summarize($prior, $proposalData['snapshot'] ?? []) : [], 'customer' => json_decode(Crypt::decryptString($request->customer), true, flags: JSON_THROW_ON_ERROR), 'reference' => $request->reference, 'status' => PublicRequestWorkspace::LABELS[$request->status] ?? 'Solicitud de asistencia', 'revision' => (int) $hub->revision, 'original' => $original, 'draft' => $draft, 'phase' => $hub->phase, 'proposal_revision' => $hub->proposal_revision === null ? null : (int) $hub->proposal_revision, 'accepted_revision' => $hub->accepted_revision === null ? null : (int) $hub->accepted_revision, 'accepted_at' => $hub->accepted_at ? \Carbon\Carbon::parse($hub->accepted_at, config('app.timezone'))->toIso8601String() : null, 'customer_unread' => max(0, $hub->revision - $hub->customer_read_revision), 'attention' => $hub->attention, 'history' => $history, 'history_before' => count($history) === 100 ? min(array_column($history, 'revision')) : null, 'read_only' => $readOnly, 'actions' => $actions, 'presentation' => $presentation->status($request->status), 'request_status' => $request->status, 'created_at' => \Carbon\Carbon::parse($request->created_at, config('app.timezone'))->toIso8601String(), 'updated_at' => \Carbon\Carbon::parse(max($request->updated_at, $hub->updated_at), config('app.timezone'))->toIso8601String(), 'delivery_tracking' => $delivery, 'unread_messages' => $unreadMessages, 'timezone' => 'America/Mexico_City'];
    }

    public function mutate(int $id, array $input, ?User $actor = null): array
    {
        abort_unless($this->available(), 503, 'La colaboración no está habilitada.');
        $data = Validator::make($input, [
            'revision' => ['required', 'integer', 'min:0'], 'operation_id' => ['required', 'uuid'],
            'action' => ['required', 'in:propose,comment,information,accept,request_changes,submit,resubmit'],
            'message' => ['required_unless:action,accept,submit,resubmit', 'nullable', 'string', 'min:3', 'max:2000'],
            'proposal_revision' => ['required_if:action,accept', 'nullable', 'integer', 'min:1'],
            'shipment_uuid' => ['nullable', 'uuid'],
            'draft_token' => ['required_if:action,resubmit', 'string', 'size:64'], 'selection' => ['required_if:action,resubmit', 'array'], 'draft_version' => ['required_if:action,resubmit', 'integer', 'min:0'],
            'items' => ['required_if:action,propose', 'array', 'min:1', 'max:50'],
            'items.*.presentation_id' => ['required', 'integer', 'distinct'], 'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999999'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['selection' => 'selección de productos y datos', 'draft_version' => 'borrador guardado', 'revision' => 'versión guardada', 'operation_id' => 'referencia de operación', 'action' => 'acción', 'message' => 'comentario o motivo', 'proposal_revision' => 'versión propuesta', 'items' => 'productos', 'items.*.presentation_id' => 'presentación', 'items.*.quantity' => 'cantidad'])->validate();
        $hash = hash('sha256', json_encode([$actor?->id, $data], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($id, $data, $actor, $hash) {
            $request = DB::table('public_catalog_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($request, 404);
            if ($actor) {
                $this->authorizeStaff($actor, $request, true);
            }
            $this->initialize($request);
            $hub = DB::table('public_request_collaborations')->where('request_id', $id)->lockForUpdate()->first();
            $old = DB::table('public_request_activities')->where('request_id', $id)->where('operation_id', $data['operation_id'])->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash), 409, 'La operación ya corresponde a otro cambio.');

                return $this->state($id, $actor);
            }
            $commentOnly = $data['action'] === 'comment';
            abort_if(! $commentOnly && ($request->draft_id || in_array($request->status, ['completed', 'cancelled', 'rejected'])), 409, 'La solicitud ya no admite cambios de contenido. Puedes conversar sin modificar lo enviado.');
            $shipmentContext = null;
            if (! empty($data['shipment_uuid'])) {
                abort_unless($commentOnly && app(PublicRequestShipments::class)->available(), 422, 'El contexto de entrega solo puede asociarse a un mensaje.');
                $linkedShipment = DB::table('public_request_shipments')->where('request_id', $id)->where('uuid', $data['shipment_uuid'])->firstOrFail();
                $shipmentContext = ['uuid' => $linkedShipment->uuid, 'number' => $linkedShipment->number, 'mode' => $linkedShipment->mode];
            }
            abort_unless((int) $hub->revision === $data['revision'], 409, 'Otra persona guardó cambios. Tu captura se conserva; compara antes de reenviarla.');
            $action = $data['action'];
            abort_if($actor && in_array($action, ['accept', 'request_changes', 'submit', 'resubmit']), 403, 'Esta respuesta corresponde al cliente.');
            abort_if(! $actor && $action === 'information', 403);
            $revision = $hub->revision + 1;
            $snapshot = json_decode(Crypt::decryptString($hub->snapshot), true, flags: JSON_THROW_ON_ERROR);
            $snapshot['customer'] ??= json_decode(Crypt::decryptString($request->customer), true, flags: JSON_THROW_ON_ERROR);
            $before = $snapshot;
            $update = ['revision' => $revision, 'updated_at' => now(), 'attention' => $actor ? 'customer' : 'administrator'];
            if (! $actor) {
                $update['customer_read_revision'] = $revision;
            }
            if (in_array($action, ['propose', 'resubmit'], true)) {
                app(MercadoPagoCheckout::class)->assertMutable($id);
            }
            if ($action === 'propose') {
                DB::table('public_catalog_requests')->where('id', $id)->update(['revision' => $request->revision + 1, 'status' => 'under_review', 'review_notes' => null, 'delivery_quote' => $this->invalidateDelivery($request->delivery_quote), 'updated_at' => now()]);
                $catalog = app(PublicCatalogService::class);
                $snapshot['items'] = $actor
                    ? $catalog->quoteStaffItems($actor, $data['items'], $request)
                    : $catalog->quoteCollaborationItems($data['items'], $request);
                $update += ['snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), 'proposal_revision' => $revision, 'accepted_revision' => null, 'accepted_at' => null];
            }
            if ($action === 'resubmit') {
                $revised = app(CustomerRequestDraft::class)->prepareSubmission($request, $data);
                app(MercadoPagoCheckout::class)->assertMutable($request->id);
                $snapshot = ['items' => $revised['items'], 'customer' => $revised['customer'], 'delivery' => $this->publicDelivery($revised['quote'])];
                DB::table('public_catalog_requests')->where('id', $id)->update(['items' => json_encode($revised['items'], JSON_THROW_ON_ERROR), 'customer' => Crypt::encryptString(json_encode($revised['customer'], JSON_THROW_ON_ERROR)), 'delivery_quote' => $revised['quote'] ? json_encode($revised['quote'], JSON_THROW_ON_ERROR) : null, 'status' => 'under_review', 'review_notes' => null, 'revision' => $request->revision + 1, 'updated_at' => now()]);
                app(\App\Services\Promotions\PromotionEligibilityService::class)->refreshRequest($id);
                $update += ['snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), 'proposal_revision' => $revision, 'accepted_revision' => null, 'accepted_at' => null, 'phase' => 'submitted'];
                DB::table('public_request_customer_drafts')->where('request_id', $id)->delete();
            }
            if ($action === 'accept') {
                abort_unless($hub->proposal_revision && (int) $hub->proposal_revision === $data['proposal_revision'], 409, 'La propuesta cambió. Revisa la versión más reciente.');
                abort_unless(DB::table('public_request_activities')->where('request_id', $id)->where('revision', $hub->proposal_revision)->where('actor_kind', 'staff')->exists(), 409, 'El equipo debe revisar tu propuesta antes de solicitar tu aceptación.');
                DB::table('public_catalog_requests')->where('id', $id)->update(['items' => json_encode($snapshot['items'], JSON_THROW_ON_ERROR), 'revision' => $request->revision + 1, 'status' => 'under_review', 'updated_at' => now()]);
                app(\App\Services\Promotions\PromotionEligibilityService::class)->refreshRequest($id);
                $update += ['accepted_revision' => $hub->proposal_revision, 'accepted_at' => now()];
            }
            if ($action === 'request_changes') {
                $update += ['accepted_revision' => null, 'accepted_at' => null];
            }
            if ($action === 'submit') {
                $update += ['phase' => 'submitted'];
            }
            DB::table('public_request_collaborations')->where('id', $hub->id)->update($update);
            DB::table('public_request_activities')->insert(['request_id' => $id, 'revision' => $revision, 'operation_id' => $data['operation_id'], 'payload_hash' => $hash, 'actor_kind' => $actor ? 'staff' : 'customer', 'actor_id' => $actor?->id, 'action' => $action, 'payload' => Crypt::encryptString(json_encode(['message' => $action === 'resubmit' ? 'El cliente actualizó su solicitud' : ($data['message'] ?? ''), 'before' => $before, 'snapshot' => $snapshot, 'proposal_revision' => $data['proposal_revision'] ?? null, 'shipment' => $shipmentContext], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now()]);
            if ($actor) {
                $this->notifyCustomer($request);
            }
            if (! $actor) {
                app(RequestAttention::class)->notify($request, 'collaboration:'.$revision, $action === 'resubmit' ? 'El cliente actualizó su solicitud' : 'El cliente respondió a su solicitud', $action === 'resubmit' ? ['customer_name' => $snapshot['customer']['name'], 'resubmitted_at' => now()->toIso8601String(), 'summary' => $this->summarize($before, $snapshot)] : [], $action === 'resubmit');
            }

            return $this->state($id, $actor);
        });
    }

    /** Bridge existing employee actions without replacing the original quoted request. */
    public function recordExternal(object $request, User $actor, string $action, string $message, ?array $items = null, ?array $delivery = null): void
    {
        if (! $this->available()) {
            return;
        }
        $this->initialize($request);
        $hub = DB::table('public_request_collaborations')->where('request_id', $request->id)->lockForUpdate()->first();
        $operation = (string) \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'request-external:'.$request->id.':'.$action.':'.($request->revision + 1));
        if (DB::table('public_request_activities')->where('request_id', $request->id)->where('operation_id', $operation)->exists()) {
            return;
        }
        $snapshot = json_decode(Crypt::decryptString($hub->snapshot), true, flags: JSON_THROW_ON_ERROR);
        $before = $snapshot;
        $revision = $hub->revision + 1;
        $changes = ['revision' => $revision, 'updated_at' => now(), 'attention' => 'customer'];
        if ($items !== null || $delivery !== null) {
            DB::table('public_catalog_requests')->where('id', $request->id)->update(['status' => 'under_review', 'review_notes' => null]);
            DB::table('public_catalog_requests')->where('id', $request->id)->update(['delivery_quote' => $this->invalidateDelivery($delivery !== null ? json_encode($delivery, JSON_THROW_ON_ERROR) : $request->delivery_quote)]);
            if ($items !== null) {
                $snapshot['items'] = $items;
            }
            if ($delivery !== null) {
                $snapshot['delivery'] = $this->publicDelivery($delivery);
            }
            $changes += ['snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), 'proposal_revision' => $revision, 'accepted_revision' => null, 'accepted_at' => null];
        }
        DB::table('public_request_collaborations')->where('id', $hub->id)->update($changes);
        DB::table('public_request_activities')->insert(['request_id' => $request->id, 'revision' => $revision, 'operation_id' => $operation, 'payload_hash' => hash('sha256', $operation), 'actor_kind' => 'staff', 'actor_id' => $actor->id, 'action' => ($items !== null || $delivery !== null) ? 'propose' : $action, 'payload' => Crypt::encryptString(json_encode(['message' => $message, 'before' => $before, 'snapshot' => $snapshot], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Services\Promotions\PromotionEligibilityService::class)->refreshRequest($request->id);
        $this->notifyCustomer($request);
    }

    public function notifyCustomer(object $request): void
    {
        $customer = json_decode(Crypt::decryptString($request->customer), true, flags: JSON_THROW_ON_ERROR);
        $email = $this->verificationEmail($request);
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $reference = $request->reference;
            $url = app(PublicCatalogService::class)->trackingUrl($request);
            DB::afterCommit(fn () => \Illuminate\Support\Facades\Mail::to($email)->queue(new \App\Mail\PublicRequestUpdate($reference, $url)));
        }
    }

    public function verificationEmail(object $request): ?string
    {
        $hub = DB::table('public_request_collaborations')->where('request_id', $request->id)->first();
        $original = $hub ? json_decode(Crypt::decryptString($hub->original_snapshot), true) : [];

        return $original['customer']['email'] ?? (json_decode(Crypt::decryptString($request->customer), true)['email'] ?? null);
    }

    private function summarize(array $before, array $after): array
    {
        $old = collect($before['items'] ?? [])->keyBy('presentation_id');
        $new = collect($after['items'] ?? [])->keyBy('presentation_id');
        $summary = [];
        foreach ($old->keys()->merge($new->keys())->unique() as $id) {
            $a = $old->get($id);
            $b = $new->get($id);
            $name = ($b['name'] ?? $a['name']).' · '.($b['presentation_label'] ?? $a['presentation_label']);
            if ($a === null) {
                $summary[] = 'Agregado: '.$name.' · Cantidad: '.$b['quantity'];
            } elseif ($b === null) {
                $summary[] = 'Retirado: '.$name.' · Cantidad anterior: '.$a['quantity'];
            } else {
                if ((string) $a['quantity'] !== (string) $b['quantity']) {
                    $summary[] = 'Cantidad de '.$name.': '.$a['quantity'].' → '.$b['quantity'];
                }
                if (($a['unit_price'] ?? null) !== ($b['unit_price'] ?? null)) {
                    $summary[] = 'Precio estimado de '.$name.': '.($a['unit_price'] ?? 'pendiente').' → '.($b['unit_price'] ?? 'pendiente').' MXN';
                }
            }
        }
        if (($before['delivery'] ?? null) !== ($after['delivery'] ?? null)) {
            $summary[] = 'Se actualizaron las condiciones o la tarifa de envío.';
        }
        if (($before['customer'] ?? null) !== ($after['customer'] ?? null)) {
            $summary[] = 'Se actualizaron los datos de contacto o entrega.';
        }

        return $summary ?: ['Se envió la selección para una nueva revisión.'];
    }

    private function publicDelivery(?array $quote): ?array
    {
        if ($quote === null) {
            return null;
        }

        return ['status' => $quote['status'] ?? 'manual_review', 'fee' => isset($quote['fee_cents']) ? \App\Services\Commercial\Fixed::money((int) $quote['fee_cents']) : null];
    }

    private function invalidateDelivery(?string $quote): ?string
    {
        if ($quote === null) {
            return null;
        }
        $value = json_decode($quote, true, flags: JSON_THROW_ON_ERROR);
        unset($value['authorized_by'], $value['authorized_at']);
        $value['authorized'] = false;

        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    public function markCustomerRead(int $id, int $revision): void
    {
        $hub = DB::table('public_request_collaborations')->where('request_id', $id)->first();
        abort_unless($hub && $revision >= 0 && $revision <= $hub->revision, 409);
        DB::table('public_request_collaborations')->where('id', $hub->id)->where('customer_read_revision', '<', $revision)->update(['customer_read_revision' => $revision]);
    }

    public function assertReady(int $id): void
    {
        if (! Schema::hasTable('public_request_collaborations')) {
            return;
        }
        $hub = DB::table('public_request_collaborations')->where('request_id', $id)->first();
        if ($hub) {
            $requiresAcceptance = $hub->proposal_revision && DB::table('public_request_activities')->where('request_id', $id)->where('revision', $hub->proposal_revision)->where('actor_kind', 'staff')->exists();
            abort_if($hub->phase !== 'submitted' || ($requiresAcceptance && (int) $hub->proposal_revision !== (int) $hub->accepted_revision), 409, 'El cliente debe enviar el borrador y aceptar la propuesta vigente. Esto no sustituye la revisión administrativa.');
        }
    }
}
