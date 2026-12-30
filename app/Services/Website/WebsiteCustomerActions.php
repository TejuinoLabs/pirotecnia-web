<?php

namespace App\Services\Website;

use App\Models\Event;
use App\Models\User;
use App\Models\WebsiteCustomerAction;
use App\Models\WebsiteEventRequest;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class WebsiteCustomerActions
{
    public function fingerprint(int $eventId): string
    {
        $event = Event::with(['packages' => fn ($q) => $q->orderBy('packages.id')])->findOrFail($eventId);

        return hash('sha256', json_encode([$event->only(['status', 'price', 'discount', 'travel_expenses', 'advance', 'event_date', 'event_address', 'package_id', 'contract_description']), $event->packages->map(fn ($p) => [$p->id, $p->name, $p->description, $p->price, $p->pivot->price, $p->pivot->quantity])->all()], JSON_THROW_ON_ERROR));
    }

    public function publishQuotation(User $actor, int $requestId, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'events.manage');
        $data = Validator::make($input, ['valid_until' => ['required', 'date', 'after:now'], 'description' => ['required', 'string', 'max:3000'], 'financial_verified' => ['required', 'accepted']])->validate();
        DB::transaction(function () use ($actor, $requestId, $data) {
            $request = WebsiteEventRequest::whereKey($requestId)->lockForUpdate()->firstOrFail();
            abort_if(in_array($request->status, ['expired', 'cancelled', 'rejected', 'completed', 'closed'], true), 422, 'Reactiva o revisa la solicitud antes de publicar una propuesta.');
            abort_unless($request->event_id, 422, 'Vincula la propuesta existente antes de publicarla.');
            $event = Event::whereKey($request->event_id)->lockForUpdate()->firstOrFail();
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($actor, $event->id);
            abort_unless(in_array($event->status, ['draft', 'quote', 'quotation', 'pending'], true), 422, 'El evento ya no es una propuesta elegible.');
            abort_if(DB::table('website_quotation_publications')->where('request_id', $requestId)->whereNotNull('accepted_at')->exists(), 422, 'Conserva la aceptación anterior; revisa cualquier modificación mediante el flujo del evento.');
            $previousPublication = DB::table('website_quotation_publications')->where('request_id', $requestId)->first();
            abort_if(($previousPublication->current_version ?? 0) > 0, 422, 'Esta propuesta se versiona desde el Organizador comercial.');
            $snapshot = app(\App\Http\Controllers\Panel\EventController::class)->customerSummary($event->id) + ['description' => $data['description'], 'deposit_percent' => app(WebsiteSettings::class)->read()['configuration']['deposit_percent'], 'event_fingerprint' => $this->fingerprint($event->id)];
            $publicationFingerprint = hash('sha256', json_encode([$snapshot, (string) $data['valid_until'], $request->revision + 1], JSON_THROW_ON_ERROR));
            abort_if((float) $snapshot['total'] < 0, 422, 'Revisa el importe del contrato antes de publicar.');
            DB::table('website_quotation_publications')->updateOrInsert(['request_id' => $requestId], ['event_id' => $event->id, 'snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)), 'fingerprint' => $publicationFingerprint, 'valid_until' => \Illuminate\Support\Carbon::parse($data['valid_until'], config('public-website.timezone'))->utc(), 'published_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            if (! $previousPublication) {
                app(WebsitePlatformService::class)->increment('quotation_publications');
            }
            $request->forceFill(['status' => 'quotation_sent', 'revision' => $request->revision + 1, 'last_activity_at' => now(), 'expires_at' => app(WebsiteRequestLifecycle::class)->expires($request->requested_date?->toDateString())])->save();
            app(WebsiteRequestLifecycle::class)->record($request, 'quotation_published', ['event_id' => $event->id], $actor->id);
            if ($request->user_id) {
                app(WebsiteNotifications::class)->send(User::findOrFail($request->user_id), 'quote:'.$requestId.':'.$request->revision, 'quotation', 'Tu cotización está disponible', '/mi-cuenta?section=quotations');
            } elseif ($request->client_id) {
                app(WebsiteNotifications::class)->customer($request->client_id, 'quote:'.$requestId.':'.$request->revision, 'quotation', 'Tu cotización está disponible', '/mi-cuenta?section=quotations');
            }
            app(AuditService::class)->record($actor->id, 'website.quotation.published', 'event', $event->id, ['request_id' => $requestId, 'fingerprint' => $publicationFingerprint, 'snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR))], $previousPublication ? ['fingerprint' => $previousPublication->fingerprint, 'snapshot' => $previousPublication->snapshot] : []);
        });
    }

    public function quotation(WebsiteEventRequest $request): ?array
    {
        if (\Illuminate\Support\Facades\Schema::hasColumn('website_quotation_publications', 'current_version')) {
            $modern = app(\App\Services\Website\Organizer\CommercialQuotation::class)->summary($request);
            if ($modern) {
                return $modern;
            }
        }
        $row = DB::table('website_quotation_publications')->where('request_id', $request->id)->first();
        if (! $row) {
            return null;
        }
        $snapshot = json_decode(Crypt::decryptString($row->snapshot), true, flags: JSON_THROW_ON_ERROR);

        return $snapshot + ['fingerprint' => $row->fingerprint, 'valid_until' => $row->valid_until, 'accepted_at' => $row->accepted_at, 'eligible' => $request->fresh()->status === 'quotation_sent' && (! $request->requested_date || $request->requested_date->copy()->endOfDay()->gte(now(config('public-website.timezone')))) && ! $row->accepted_at && now()->lt($row->valid_until) && hash_equals($snapshot['event_fingerprint'] ?? $row->fingerprint, $this->fingerprint($row->event_id))];
    }

    public function accept(WebsiteEventRequest $request, ?User $user, array $input): WebsiteCustomerAction
    {
        if (\Illuminate\Support\Facades\Schema::hasColumn('website_quotation_publications', 'current_version')) {
            $modern = app(\App\Services\Website\Organizer\CommercialQuotation::class)->summary($request);
            if ($modern) {
                Validator::make($input, ['uuid' => 'required|uuid', 'fingerprint' => 'required|string|size:64', 'accepted' => 'required|accepted'])->validate();
                abort_unless(hash_equals($modern['fingerprint'], $input['fingerprint']), 409);

                // This adapter is used only after the existing portal/guest verification boundary.
                return app(\App\Services\Website\Organizer\CommercialQuotation::class)->respond($modern['version'], ['uuid' => $input['uuid'], 'decision' => 'accepted', 'consent' => $input['accepted']], $user, true);
            }
        }
        $data = Validator::make($input, ['uuid' => ['required', 'uuid'], 'fingerprint' => ['required', 'string', 'size:64'], 'accepted' => ['required', 'accepted']])->validate();

        return DB::transaction(function () use ($request, $user, $data) {
            $request = WebsiteEventRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode([$request->id, $data['fingerprint']], JSON_THROW_ON_ERROR));
            $old = WebsiteCustomerAction::where('uuid', $data['uuid'])->first();
            if ($old) {
                abort_unless($old->type === 'quotation_acceptance' && hash_equals($old->payload_hash, $hash) && $old->request_id === $request->id, 409);

                return $old;
            }
            abort_unless($request->status === 'quotation_sent' && (! $request->requested_date || $request->requested_date->copy()->endOfDay()->gte(now(config('public-website.timezone')))), 409, 'La solicitud ya no admite aceptación. Solicita revisión.');
            $row = DB::table('website_quotation_publications')->where('request_id', $request->id)->lockForUpdate()->first();
            if ($row) {
                Event::whereKey($row->event_id)->lockForUpdate()->firstOrFail();
            }
            $snapshot = $row ? json_decode(Crypt::decryptString($row->snapshot), true, flags: JSON_THROW_ON_ERROR) : [];
            abort_unless($row && ! $row->accepted_at && now()->lt($row->valid_until) && hash_equals($data['fingerprint'], $row->fingerprint) && hash_equals($snapshot['event_fingerprint'] ?? $row->fingerprint, $this->fingerprint($row->event_id)), 409, 'La propuesta cambió, venció o ya fue aceptada. Solicita una revisión.');
            $action = WebsiteCustomerAction::create(['uuid' => $data['uuid'], 'user_id' => $user?->id, 'request_id' => $request->id, 'client_id' => $request->client_id, 'event_id' => $row->event_id, 'type' => 'quotation_acceptance', 'payload_hash' => $hash, 'payload' => ['fingerprint' => $row->fingerprint], 'status' => 'recorded']);
            DB::table('website_quotation_publications')->where('id', $row->id)->update(['accepted_at' => now(), 'updated_at' => now()]);
            $request->forceFill(['status' => 'quotation_accepted', 'revision' => $request->revision + 1, 'last_activity_at' => now(), 'expires_at' => null])->save();
            app(WebsiteRequestLifecycle::class)->record($request, 'quotation_accepted', ['fingerprint' => $row->fingerprint], $user?->id);
            app(WebsiteNotifications::class)->administrators('accept:'.$action->id, 'quotation_accepted', 'Cotización aceptada por el cliente', '/panel/website?tab=requests&edit='.$request->id);
            app(WebsitePlatformService::class)->increment('quotation_acceptances');

            return $action;
        });
    }

    public function submit(User $user, string $type, array $input): WebsiteCustomerAction
    {
        abort_unless(in_array($type, ['event_change', 'classification_change', 'evaluation'], true), 404);
        $data = Validator::make($input, ['uuid' => ['required', 'uuid'], 'event_id' => [$type === 'classification_change' ? 'nullable' : 'required', 'integer'], 'event_date' => ['nullable', 'date'], 'event_address' => ['nullable', 'string', 'max:2000'], 'client_type_id' => [$type === 'classification_change' ? 'required' : 'nullable', 'integer', 'exists:client_types,id'], 'reason' => ['nullable', 'string', 'max:2000'], 'rating' => [$type === 'evaluation' ? 'required' : 'nullable', 'integer', 'between:1,5'], 'public_consent' => ['sometimes', 'boolean']])->validate();
        $client = app(WebsitePlatformService::class)->clientId($user);
        abort_unless($client, 403, 'Solicita la vinculación administrativa de tu cliente.');
        $event = ! empty($data['event_id']) ? app(WebsitePlatformService::class)->eventQuery($user)->findOrFail($data['event_id']) : null;
        if ($type === 'event_change') {
            abort_unless(! empty($data['event_date']) || ! empty($data['event_address']), 422, 'Indica el cambio solicitado.');
            abort_if(in_array($event->status, ['closed', 'completed', 'cancelled'], true), 422, 'El evento ya no admite cambios.');
        }
        if ($type === 'evaluation') {
            abort_unless(in_array($event->status, ['closed', 'completed'], true), 422, 'Solo puedes evaluar servicios finalizados.');
        }
        $hash = hash('sha256', json_encode([$type, $user->id, $client, $data], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $client, $type, $data, $event, $hash) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless(app(WebsitePlatformService::class)->clientId($user) === $client, 403);
            if ($event) {
                $event = app(WebsitePlatformService::class)->eventQuery($user)->whereKey($event->id)->lockForUpdate()->firstOrFail();
                if ($type === 'evaluation') {
                    abort_unless(in_array($event->status, ['closed', 'completed'], true), 422, 'Solo puedes evaluar servicios finalizados.');
                }
                if ($type === 'event_change') {
                    abort_if(in_array($event->status, ['closed', 'completed', 'cancelled'], true), 422, 'El evento ya no admite cambios.');
                }
            }
            $existing = WebsiteCustomerAction::where('uuid', $data['uuid'])->first();
            if ($existing) {
                abort_unless($existing->user_id === $user->id && hash_equals($existing->payload_hash, $hash), 409);

                return $existing;
            }
            if ($type === 'evaluation') {
                abort_if(WebsiteCustomerAction::where('client_id', $client)->where('event_id', $event->id)->where('type', 'evaluation')->exists(), 422, 'Este servicio ya tiene una evaluación.');
            }
            $payload = collect($data)->except(['uuid', 'event_id'])->all();
            if ($event) {
                $payload['event_fingerprint'] = $this->fingerprint($event->id);
            }
            $action = WebsiteCustomerAction::create(['uuid' => $data['uuid'], 'user_id' => $user->id, 'client_id' => $client, 'event_id' => $event?->id, 'type' => $type, 'payload' => $payload, 'payload_hash' => $hash]);
            app(WebsiteNotifications::class)->administrators('action:'.$action->id, $type, ['event_change' => 'Cambio de evento solicitado', 'classification_change' => 'Cambio de clasificación solicitado', 'evaluation' => 'Evaluación recibida'][$type], '/panel/website?tab=actions&edit='.$action->id);

            return $action;
        });
    }

    public function review(User $actor, int $id, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'events.manage');
        $data = Validator::make($input, ['status' => ['required', 'in:approved,rejected'], 'notes' => ['required', 'string', 'max:2000']])->validate();
        DB::transaction(function () use ($actor, $id, $data) {
            $action = WebsiteCustomerAction::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($action->status === 'pending', 409, 'La solicitud ya fue revisada.');
            if ($data['status'] === 'approved' && $action->type === 'event_change') {
                app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($actor, $action->event_id);
                abort_unless(hash_equals($action->payload['event_fingerprint'], $this->fingerprint($action->event_id)), 409, 'El evento cambió; revisa nuevamente la solicitud.');
                app(\App\Services\Admin\AdminEventService::class)->update($action->event_id, collect($action->payload)->only(['event_date', 'event_address'])->filter(fn ($v) => $v !== null && $v !== '')->all(), $actor->id);
            }
            if ($data['status'] === 'approved' && $action->type === 'classification_change') {
                app(AuthorizationService::class)->authorize($actor, 'customers.manage');
                $client = (array) DB::table('clients')->where('id', $action->client_id)->lockForUpdate()->first();
                app(\App\Services\Cashier\PosCustomerService::class)->save($actor, collect($client)->only(['name', 'email', 'phone', 'address', 'active'])->all() + ['request_id' => $action->uuid, 'client_type_id' => $action->payload['client_type_id']], $action->client_id);
            }
            $action->forceFill(['status' => $data['status'], 'reviewed_by' => $actor->id, 'review_notes' => $data['notes']])->save();
            app(AuditService::class)->record($actor->id, 'website.customer_action.reviewed', 'website_customer_action', $id, ['status' => $data['status'], 'type' => $action->type]);
            if ($action->user_id) {
                app(WebsiteNotifications::class)->send(User::findOrFail($action->user_id), 'action-reviewed:'.$id, 'request_updated', 'Tu solicitud fue revisada', '/mi-cuenta?section=requests');
            }
        });
    }
}
