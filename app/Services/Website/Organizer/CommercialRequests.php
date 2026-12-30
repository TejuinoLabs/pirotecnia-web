<?php

namespace App\Services\Website\Organizer;

use App\Models\User;
use App\Models\WebsiteEventRequest;
use App\Services\Authorization\AuthorizationService;
use App\Services\Website\WebsiteNotifications;
use App\Services\Website\WebsiteRequestLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CommercialRequests
{
    public const LABELS = ['received' => 'Nueva', 'reviewing' => 'En revisión', 'information_pending' => 'Información pendiente', 'quotation_in_progress' => 'Cotización en preparación', 'quotation_sent' => 'Cotizada', 'negotiating' => 'En negociación', 'quotation_accepted' => 'Aceptada', 'converted' => 'Convertida en evento', 'rejected' => 'Rechazada', 'cancelled' => 'Cancelada', 'expired' => 'Vencida'];

    public const TRANSITIONS = ['received' => ['reviewing', 'information_pending', 'rejected', 'cancelled'], 'reviewing' => ['information_pending', 'quotation_in_progress', 'rejected', 'cancelled'], 'information_pending' => ['reviewing', 'quotation_in_progress', 'cancelled', 'rejected'], 'quotation_in_progress' => ['reviewing', 'information_pending', 'cancelled', 'rejected'], 'quotation_sent' => ['negotiating', 'quotation_in_progress', 'rejected', 'cancelled'], 'negotiating' => ['quotation_in_progress', 'reviewing', 'rejected', 'cancelled'], 'quotation_accepted' => ['cancelled']];

    public function inbox(User $actor, array $filters = [])
    {
        app(AuthorizationService::class)->authorize($actor, 'website.requests.view');
        $v = Validator::make($filters, ['q' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in(array_keys(self::LABELS))], 'event_type_id' => 'nullable|integer', 'municipality' => 'nullable|string|max:120', 'assigned_to' => 'nullable|integer', 'sort' => 'nullable|in:newest,date,oldest'])->validate();
        $query = WebsiteEventRequest::with(['eventType', 'package'])->when(! empty($v['status']), fn ($q) => $q->where('status', $v['status']))->when(! empty($v['event_type_id']), fn ($q) => $q->where('event_type_id', $v['event_type_id']))->when(! empty($v['municipality']), fn ($q) => $q->where('municipality', $v['municipality']))->when(! empty($v['assigned_to']), fn ($q) => $q->where('assigned_to', $v['assigned_to']));
        if (! empty($v['q'])) {
            $search = trim($v['q']);
            if (preg_match('/^[+0-9 ()-]{7,25}$/D', $search)) {
                $search = preg_replace('/\D/', '', $search);
            }
            if (preg_match('/^(?:EVT-0*([1-9][0-9]*)|0*([1-9][0-9]{0,5}))$/i', $search, $m)) {
                $query->where('id', $m[1] ?: $m[2]);
            } else {
                $query->whereIn('id', DB::table('website_request_search_terms')->where('term_hash', app(RequestSearch::class)->hash($search))->select('request_id'));
            }
        }

        return $query->orderBy(($v['sort'] ?? 'newest') === 'date' ? 'requested_date' : 'id', ($v['sort'] ?? 'newest') === 'newest' ? 'desc' : 'asc')->paginate(20)->withQueryString();
    }

    /** Keep historical unreadable ciphertext intact; a bad legacy key must not hide the rest of the inbox. */
    public function preview(WebsiteEventRequest $request): array
    {
        $result = app(\App\Services\Security\EncryptedRecordReader::class)->read($request, ['contact', 'details']);

        return $result['readable'] ? ['readable' => true, 'contact' => $result['values']['contact'], 'details' => $result['values']['details'], 'reference' => null] : ['readable' => false, 'contact' => ['name' => 'Datos cifrados no disponibles', 'phone' => ''], 'details' => ['occasion' => 'Por revisar', 'municipality' => $request->municipality ?? 'Por revisar'], 'reference' => $result['reference']];
    }

    public function review(User $actor, int $id, array $input): WebsiteEventRequest
    {
        app(AuthorizationService::class)->authorize($actor, 'website.requests.manage');
        $v = Validator::make($input, ['requested_date' => 'nullable|date_format:Y-m-d|after_or_equal:today', 'revision' => 'required|integer|min:1', 'status' => ['required', Rule::in(array_keys(self::LABELS))], 'assigned_to' => 'nullable|integer|exists:users,id', 'comment' => 'nullable|string|max:3000'])->validate();

        return DB::transaction(function () use ($actor, $id, $v) {
            $r = WebsiteEventRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            app(\App\Services\Security\EncryptedRecordReader::class)->requireReadable($r, ['contact', 'details']);
            abort_unless(isset($r->details['organizer']), 422, 'Esta solicitud conserva su flujo anterior; ábrela en el panel del sitio.');
            abort_unless((int) $r->revision === (int) $v['revision'], 409, 'La solicitud cambió. Recarga antes de guardar.');
            abort_unless($v['status'] === $r->status || in_array($v['status'], self::TRANSITIONS[$r->status] ?? [], true), 422, 'El cambio de estado no está permitido. Publica o acepta la cotización mediante su flujo.');
            $assignee = array_key_exists('assigned_to', $v) ? $v['assigned_to'] : $r->assigned_to;
            if ((int) $assignee !== (int) $r->assigned_to) {
                app(AuthorizationService::class)->authorize($actor, 'website.requests.assign');
                if ($assignee) {
                    abort_unless(app(AuthorizationService::class)->allows(User::findOrFail($assignee), 'website.requests.view'), 422, 'El responsable debe tener acceso a solicitudes.');
                }
            }
            if (! empty($v['requested_date'])) {
                abort_if($r->requested_date && $r->requested_date->toDateString() !== $v['requested_date'], 422, 'Utiliza el flujo de reprogramación para cambiar una fecha ya registrada.');
                $r->requested_date = $v['requested_date'];
                $r->expires_at = app(WebsiteRequestLifecycle::class)->expires($v['requested_date']);
            }
            $old = $r->status;
            $r->status = $v['status'];
            $r->assigned_to = $assignee;
            $r->revision++;
            $r->last_activity_at = now();
            $r->save();
            // Comments may contain private customer information; keep them encrypted in history.
            app(WebsiteRequestLifecycle::class)->record($r, 'commercial_review', ['from' => $old, 'to' => $r->status, 'assigned_to' => $assignee, 'date_confirmed' => ! empty($v['requested_date']), 'comment' => isset($v['comment']) ? \Illuminate\Support\Facades\Crypt::encryptString($v['comment']) : null], $actor->id);
            if ($assignee) {
                app(WebsiteNotifications::class)->send(User::findOrFail($assignee), 'commercial-assigned:'.$r->id.':'.$r->revision, 'assignment', 'Solicitud de cotización asignada', '/panel/organizador?request='.$r->id);
            }

            return $r;
        });
    }
}
