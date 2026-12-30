<?php

namespace App\Services\Website;

use App\Models\Event;
use App\Models\User;
use App\Models\WebsiteEventRequest;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsitePlatformService
{
    public const STATUSES = ['received' => 'Solicitud recibida', 'reviewing' => 'En revisión', 'linked' => 'Evento vinculado', 'closed' => 'Atención finalizada', 'pending_assignment' => 'Pendiente de asignación', 'assigned' => 'Asignada', 'quotation_in_progress' => 'Cotización en preparación', 'quotation_sent' => 'Cotización enviada', 'quotation_accepted' => 'Cotización aceptada', 'pending_confirmation' => 'Pendiente de confirmación', 'converted' => 'Convertida a evento', 'confirmed' => 'Evento confirmado', 'completed' => 'Servicio finalizado', 'cancelled' => 'Cancelada', 'rejected' => 'Rechazada', 'expired' => 'Solicitud vencida', 'information_pending' => 'Información pendiente', 'negotiating' => 'En negociación'];

    public const EVENT_STATUSES = ['pending' => 'En revisión', 'confirmed' => 'Confirmado', 'cancelled' => 'Cancelado', 'closed' => 'Finalizado', 'completed' => 'Finalizado', 'draft' => 'Propuesta en preparación', 'quote' => 'Cotización en preparación', 'quotation' => 'Cotización en preparación'];

    public const AVAILABILITY = ['available' => 'Disponible', 'limited' => 'Disponibilidad limitada', 'unavailable' => 'No disponible'];

    public function submit(Request $request): WebsiteEventRequest
    {
        $request->validate(['organizer' => ['sometimes', 'array']]);
        $request->validate(['request_id' => 'required|uuid']);
        $flowV2 = (string) $request->input('organizer.flow_version') === '2';
        $submissionHash = null;
        if ($flowV2) {
            $raw = $request->only(['request_id', 'organizer', 'name', 'phone', 'email', 'requested_date', 'estimated_time', 'state', 'municipality', 'venue_name', 'budget', 'notes', 'consent', 'venue_photos']);
            $raw['request_id'] = strtolower($raw['request_id']);
            $normalize = function ($value) use (&$normalize) {
                if ($value instanceof \Illuminate\Http\UploadedFile) {
                    return ['file_hash' => hash_file('sha256', $value->getRealPath()), 'name' => $value->getClientOriginalName()];
                }if (is_array($value)) {
                    if (! array_is_list($value)) {
                        ksort($value);
                    }

                    return array_map($normalize, $value);
                }

                return $value === null ? '' : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);
            };
            $submissionHash = hash_hmac('sha256', json_encode([$normalize($raw), $request->user()?->id], JSON_THROW_ON_ERROR), config('app.key'));
            if ($existing = WebsiteEventRequest::where('uuid', $raw['request_id'])->first()) {
                abort_unless(hash_equals($existing->request_hash, $submissionHash), 409, 'Esta clave ya corresponde a una solicitud diferente. Recupera el mismo envío.');

                return $existing;
            }
        }

        $organizer = $request->has('organizer') ? app(\App\Services\Website\Organizer\OrganizerInput::class)->validate($request->input('organizer', [])) : null;
        if ($organizer) {
            $request->merge(['occasion' => app(\App\Services\Website\Organizer\OrganizerInput::class)->occasion($organizer['event_type_id'])]);
        }
        if ($flowV2) {
            $request->merge(app(\App\Services\Website\Organizer\OrganizerGeography::class)->resolve($organizer['state_id'], $organizer['municipality_id']));
        }
        $datePending = $flowV2 && $organizer && ! empty($organizer['date_pending']);
        if ($datePending && $request->filled('requested_date')) {
            throw ValidationException::withMessages(['requested_date' => 'Elige una fecha o indica que está por definir.']);
        }
        $data = $request->validate([
            'request_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:180'],
            'phone' => ['required', 'string', 'regex:/^(?=(?:\D*\d){10,15}\D*$)[+0-9 ()-]{10,25}$/D'], 'email' => [$organizer ? 'nullable' : 'required', 'email:rfc', 'max:255'],
            'requested_date' => [Rule::requiredIf(! $datePending), 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.now(config('public-website.timezone'))->toDateString()],
            'state' => ['required', 'string', 'max:120'], 'alternative_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now(config('public-website.timezone'))->toDateString(), 'different:requested_date'], 'estimated_time' => ['nullable', 'date_format:H:i'], 'venue_name' => ['nullable', 'string', 'max:255'], 'guests' => ['nullable', 'integer', 'between:1,1000000'], 'budget' => ['nullable', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'venue_photos' => ['nullable', 'array', 'max:5'], 'venue_photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'], 'municipality' => ['required', 'string', 'max:120'], 'occasion' => ['required', 'string', 'max:180'],
            'notes' => ['nullable', 'string', 'max:3000'], 'consent' => ['required', 'accepted'], 'company_url' => ['prohibited'],
        ], ['required' => 'Completa :attribute.', 'accepted' => 'Autoriza el uso de tus datos para atender esta solicitud.', 'after_or_equal' => 'Selecciona una fecha actual o futura.', 'date_format' => 'Revisa la fecha solicitada.', 'regex' => 'Revisa el teléfono.', 'email' => 'Escribe un correo válido.', 'max' => ':attribute excede el tamaño permitido.'],
            ['name' => 'tu nombre', 'phone' => 'tu teléfono', 'requested_date' => 'la fecha', 'municipality' => 'el municipio', 'occasion' => 'la ocasión']);
        if ($organizer) {
            if ($organizer['preferred_contact'] === 'email' && empty($data['email'])) {
                throw ValidationException::withMessages(['email' => 'Agrega un correo o elige teléfono/WhatsApp.']);
            }
            $data['budget'] = app(\App\Services\Website\Organizer\OrganizerInput::class)->budget($organizer, isset($data['budget']) ? (string) $data['budget'] : null);
            $data['organizer'] = $organizer;
        }
        $photos = $data['venue_photos'] ?? [];
        unset($data['venue_photos']);
        $photoHashes = array_map(fn ($photo) => hash_file('sha256', $photo->getRealPath()), $photos);
        $data['request_id'] = strtolower($data['request_id']);
        $user = $request->user()?->id;
        $hash = $submissionHash ?? hash_hmac('sha256', json_encode([$data, $user, $photoHashes], JSON_THROW_ON_ERROR), config('app.key'));

        try {
            return DB::transaction(function () use ($data, $user, $hash, $photos, $photoHashes) {
                // The unique UUID also prevents concurrent duplicates. Replays never change the original request.
                $existing = WebsiteEventRequest::where('uuid', $data['request_id'])->lockForUpdate()->first();
                if ($existing) {
                    abort_unless(hash_equals($existing->request_hash, $hash), 409, 'La solicitud cambió. Recarga el formulario antes de enviarla.');

                    return $existing;
                }
                $estimate = isset($data['organizer']) ? app(\App\Services\Website\Organizer\CommercialEstimate::class)->calculate($data['organizer'] + ['state' => $data['state'], 'municipality' => $data['municipality'], 'budget' => $data['budget'] ?? null]) : null;
                $details = array_intersect_key($data, array_flip(['state', 'municipality', 'occasion', 'alternative_date', 'estimated_time', 'venue_name', 'guests', 'budget', 'notes']));
                if ($estimate) {
                    $details += ['organizer' => $data['organizer'], 'original_estimate' => $estimate];
                    if (($data['organizer']['flow_version'] ?? null) == 2) {
                        $details['selection_snapshot'] = app(\App\Services\Website\Organizer\OrganizerPresentation::class)->snapshot($data['organizer']);
                    }
                }
                $request = WebsiteEventRequest::firstOrCreate(['uuid' => $data['request_id']], ['request_hash' => $hash, 'user_id' => $user,
                    'requested_date' => $data['requested_date'] ?? null, 'expires_at' => app(WebsiteRequestLifecycle::class)->expires($data['requested_date'] ?? null), 'last_activity_at' => now(), 'contact' => array_intersect_key($data, array_flip(['name', 'phone', 'email'])),
                    'details' => $details,
                    ...($estimate ? ['event_type_id' => $data['organizer']['event_type_id'], 'package_id' => $data['organizer']['package_id'] ?? null, 'portfolio_id' => $data['organizer']['portfolio_id'] ?? null, 'municipality' => $data['municipality'], 'estimate_cents' => $estimate['known_total_cents'] > 0 ? $estimate['known_total_cents'] : null] : []),
                ]);
                abort_unless(hash_equals($request->request_hash, $hash), 409, 'La solicitud cambió. Recarga el formulario antes de enviarla.');
                if ($request->wasRecentlyCreated) {
                    if ($estimate) {
                        app(\App\Services\Website\Organizer\RequestSearch::class)->index($request);
                        foreach (app(\App\Services\Website\Organizer\OrganizerConfiguration::class)->read()['notification_user_ids'] as $recipient) {
                            $recipient = User::find($recipient);
                            if (! $recipient || ! app(AuthorizationService::class)->allows($recipient, 'website.requests.view')) {
                                continue;
                            }
                            app(WebsiteNotifications::class)->send($recipient, 'organizer:'.$request->id, 'event_request', 'Nueva solicitud de cotización', '/panel/organizador?tab=requests&request='.$request->id);
                        }
                    }
                    $this->increment('event_requests');
                    foreach ($photos as $index => $photo) {
                        $path = 'website-request-media/'.$request->uuid.'/'.$index.'-'.$photoHashes[$index].'.'.$photo->guessExtension();
                        if (! \Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
                            if (! \Illuminate\Support\Facades\Storage::disk('local')->putFileAs(dirname($path), $photo, basename($path))) {
                                throw new \RuntimeException('No se pudo guardar la fotografía privada. Reintenta la solicitud.');
                            }
                        }
                        DB::table('website_request_media')->insert(['request_id' => $request->id, 'path' => $path, 'mime' => $photo->getMimeType(), 'name' => basename($photo->getClientOriginalName()), 'created_at' => now()]);
                    }
                    app(WebsiteRequestLifecycle::class)->record($request, 'received');
                    app(WebsiteNotifications::class)->administrators('request:'.$request->id, 'event_request', 'Nueva solicitud de evento', $estimate ? '/panel/organizador?request='.$request->id : '/panel/website?tab=requests&edit='.$request->id);

                }

                return $request;
            }, 3);
        } catch (\Throwable $error) {
            foreach ($photos as $index => $photo) {
                $path = 'website-request-media/'.$data['request_id'].'/'.$index.'-'.$photoHashes[$index].'.'.$photo->guessExtension();
                try {
                    if (! DB::table('website_request_media')->where('path', $path)->exists()) {
                        \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
                    }
                } catch (\Throwable) { /* Preserve the original failure; deterministic paths permit a safe retry. */
                }
            }
            throw $error;
        }
    }

    public function trackingUrl(WebsiteEventRequest $request): string
    {
        return route('website.event-tracking', ['token' => rtrim(strtr(Crypt::encryptString('website-event-request:v1:'.$request->uuid), '+/', '-_'), '=')]);
    }

    public function tracked(string $token): WebsiteEventRequest
    {
        try {
            $value = Crypt::decryptString(strtr($token, '-_', '+/'));
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            abort(404);
        }
        abort_unless(preg_match('/^website-event-request:v1:([a-f0-9-]{36})$/D', $value, $matches), 404);

        return WebsiteEventRequest::where('uuid', $matches[1])->firstOrFail();
    }

    public function review(User $actor, int $id, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'events.manage');
        $data = Validator::make($input, [
            'revision' => ['required', 'integer', 'min:1'], 'status' => ['required', Rule::in(array_keys(self::STATUSES))],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'], 'event_id' => ['nullable', 'integer', 'exists:events,id'], 'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
        ])->validate();
        DB::transaction(function () use ($actor, $id, $data) {
            $request = WebsiteEventRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            app(\App\Services\Security\EncryptedRecordReader::class)->requireReadable($request, ['contact', 'details']);
            abort_if(isset($request->details['organizer']), 422, 'Gestiona esta solicitud desde el Organizador comercial para conservar sus estados y cotizaciones.');
            abort_unless($request->revision === (int) $data['revision'], 409, 'La solicitud cambió. Recupera la versión actual.');
            if ($data['status'] === 'linked' && (empty($data['event_id']) || empty($data['client_id']))) {
                throw ValidationException::withMessages(['event_id' => 'Selecciona el evento existente y su cliente antes de vincular.']);
            }
            if (! empty($data['assigned_to'])) {
                $assignee = User::findOrFail($data['assigned_to']);
                abort_unless(app(AuthorizationService::class)->allows($assignee, 'events.manage'), 422, 'Selecciona una cuenta activa autorizada para atender eventos.');
            }
            if ($request->status === 'expired') {
                abort_unless(($request->requested_date?->endOfDay()->gte(now(config('public-website.timezone'))) ?? false) && in_array($data['status'], ['received', 'pending_assignment', 'assigned', 'reviewing'], true), 422, 'Esta solicitud ya no admite reactivación.');
            }
            $eventId = array_key_exists('event_id', $data) ? $data['event_id'] : $request->event_id;
            if (DB::table('website_quotation_publications')->where('request_id', $request->id)->exists()) {
                abort_unless((int) $eventId === (int) $request->event_id, 422, 'Conserva la referencia de la propuesta publicada; revisa los cambios desde el evento existente.');
            }
            $eventStatus = $eventId ? Event::whereKey($eventId)->value('status') : null;
            if (in_array($data['status'], ['confirmed', 'completed'], true)) {
                abort_unless($eventStatus === ($data['status'] === 'confirmed' ? 'confirmed' : 'closed'), 422, 'El estado debe corresponder al evento existente.');
            }
            if (in_array($data['status'], ['quotation_sent', 'quotation_accepted'], true)) {
                $publication = DB::table('website_quotation_publications')->where('request_id', $request->id)->where('event_id', $eventId)->first();
                abort_unless($publication && ($data['status'] !== 'quotation_accepted' || $publication->accepted_at), 422, 'Utiliza el flujo de publicación y aceptación de la cotización.');
            }
            $old = $request->only(['status', 'client_id', 'event_id', 'revision']);
            $request->fill($data);
            $request->revision++;
            $request->last_activity_at = now();
            $request->expires_at = app(WebsiteRequestLifecycle::class)->expires($request->requested_date?->toDateString());
            $request->save();
            $notices = app(WebsiteNotifications::class);
            if ($request->user_id) {
                $notices->send(User::findOrFail($request->user_id), 'request-review:'.$request->id.':'.$request->revision, 'request_updated', 'Tu solicitud fue actualizada', '/mi-cuenta/solicitudes/'.$request->id);
            } elseif ($request->client_id) {
                $notices->customer($request->client_id, 'request-review:'.$request->id.':'.$request->revision, 'request_updated', 'Tu solicitud fue actualizada', '/mi-cuenta/solicitudes/'.$request->id);
            }
            if ($request->assigned_to) {
                $notices->send(User::findOrFail($request->assigned_to), 'assignment:'.$request->id.':'.$request->revision, 'assignment', 'Solicitud asignada para atención', '/panel/website?tab=requests&edit='.$request->id);
            }
            app(WebsiteRequestLifecycle::class)->record($request, 'reviewed', ['from' => $old['status'], 'to' => $request->status, 'assigned_to' => $request->assigned_to], $actor->id);
            app(AuditService::class)->record($actor->id, 'website.event_request.review', 'website_event_request', $id, $request->only(['status', 'client_id', 'event_id', 'revision']), $old);
        });
    }

    public function setCustomerAccess(User $actor, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
        app(AuthorizationService::class)->authorize($actor, 'users.update');
        $data = Validator::make($input, ['user_id' => ['required', 'integer', 'exists:users,id'], 'client_id' => ['nullable', 'integer', 'exists:clients,id']])->validate();
        DB::transaction(function () use ($actor, $data) {
            DB::table('roles')->orderBy('id')->lockForUpdate()->get();
            $target = User::whereKey($data['user_id'])->lockForUpdate()->firstOrFail();
            app(\App\Services\Authorization\AuthorizationAdmin::class)->assertCanManage($actor, $target);
            $old = DB::table('website_customer_links')->where('user_id', $data['user_id'])->first();
            if (! empty($data['client_id'])) {
                DB::table('clients')->where('id', $data['client_id'])->lockForUpdate()->firstOrFail();
                abort_if(DB::table('website_customer_links')->where('client_id', $data['client_id'])->where('user_id', '!=', $data['user_id'])->lockForUpdate()->first(), 422, 'Las cuentas comerciales multiusuario requieren reglas y autorización adicionales.');
            }
            if (empty($data['client_id'])) {
                DB::table('website_customer_links')->where('user_id', $data['user_id'])->delete();
            } else {
                DB::table('website_customer_links')->updateOrInsert(['user_id' => $data['user_id']], ['client_id' => $data['client_id'], 'granted_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            app(AuditService::class)->record($actor->id, 'website.customer_access.changed', 'user', $data['user_id'], $data, (array) $old);
        });
    }

    public function setEventAccess(User $actor, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
        app(AuthorizationService::class)->authorize($actor, 'events.manage');
        $data = Validator::make($input, ['event_id' => ['required', 'integer', 'exists:events,id'], 'client_id' => ['required', 'integer', 'exists:clients,id'], 'grant' => ['required', 'boolean']])->validate();
        DB::transaction(function () use ($actor, $data) {
            Event::whereKey($data['event_id'])->lockForUpdate()->firstOrFail();
            $query = DB::table('website_event_access')->where('client_id', $data['client_id'])->where('event_id', $data['event_id']);
            if ($data['grant']) {
                DB::table('website_event_notice_states')->insertOrIgnore(['event_id' => $data['event_id'], 'status' => Event::whereKey($data['event_id'])->value('status'), 'created_at' => now(), 'updated_at' => now()]);
                app(WebsiteNotifications::class)->customer($data['client_id'], 'event-access:'.$data['event_id'], 'contract', 'Tienes un evento autorizado para consultar', '/mi-cuenta/eventos/'.$data['event_id']);
                DB::table('website_event_access')->updateOrInsert(['client_id' => $data['client_id'], 'event_id' => $data['event_id']], ['granted_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $query->delete();
            }
            app(AuditService::class)->record($actor->id, 'website.event_access.changed', 'event', $data['event_id'], $data);
        });
    }

    public function clientId(User $user): ?int
    {
        $id = DB::table('website_customer_links as l')->join('clients as c', 'c.id', '=', 'l.client_id')->where('l.user_id', $user->id)->where('c.active', true)->value('l.client_id');

        return $id === null ? null : (int) $id;
    }

    public function eventQuery(User $user)
    {
        $client = $this->clientId($user);

        return Event::query()->whereIn('id', DB::table('website_event_access')->where('client_id', $client ?? 0)->select('event_id'));
    }

    public function pageView(Request $request, string $page): void
    {
        if (! $request->isMethod('GET') || $request->header('DNT') === '1' || $request->header('Sec-GPC') === '1' || preg_match('/bot|crawler|spider|headless/i', $request->userAgent() ?? '')) {
            return;
        }
        $this->increment('page_'.$page);
    }

    public function increment(string $metric): void
    {
        if (! config('public-website.analytics_enabled') || ! Schema::hasTable('website_daily_metrics')) {
            return;
        }
        $key = ['date' => now(config('public-website.timezone'))->toDateString(), 'metric' => $metric];
        DB::table('website_daily_metrics')->insertOrIgnore($key + ['count' => 0]);
        DB::table('website_daily_metrics')->where($key)->increment('count');
    }
}
