<?php

namespace App\Services\Website\Organizer;

use App\Models\User;
use App\Models\WebsiteCustomerAction;
use App\Models\WebsiteEventRequest;
use App\Models\WebsiteQuotationPublication;
use App\Models\WebsiteQuotationVersion;
use App\Services\Authorization\AuthorizationService;
use App\Services\Commercial\Fixed;
use App\Services\Website\WebsiteNotifications;
use App\Services\Website\WebsitePlatformService;
use App\Services\Website\WebsiteRequestLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;

final class CommercialQuotation
{
    public function publish(User $actor, int $request, array $input): WebsiteQuotationVersion
    {
        app(AuthorizationService::class)->authorize($actor, 'website.requests.view');
        app(AuthorizationService::class)->authorize($actor, 'website.quotes.manage');
        $money = ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'];
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'revision' => 'required|integer|min:1', 'description' => 'required|string|max:5000', 'items' => 'required|array|min:1|max:30', 'items.*.description' => 'required|string|max:500', 'items.*.amount' => $money, 'discount' => $money, 'travel' => $money, 'terms' => 'required|string|max:6000', 'valid_until' => 'required|date_format:Y-m-d|after_or_equal:today'])->validate();
        $hash = hash('sha256', json_encode(collect($v)->except('revision')->all(), JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $request, $v, $hash) {
            $r = WebsiteEventRequest::whereKey($request)->lockForUpdate()->firstOrFail();
            app(\App\Services\Security\EncryptedRecordReader::class)->requireReadable($r, ['contact', 'details']);
            abort_unless(isset($r->details['organizer']), 422, 'Esta solicitud utiliza la publicación de contrato anterior.');
            $old = WebsiteQuotationVersion::where('uuid', $v['request_id'])->first();
            if ($old) {
                abort_unless((int) $old->publication->request_id === $r->id && hash_equals($old->snapshot['_input_hash'] ?? '', $hash), 409, 'La clave de envío corresponde a otra propuesta.');

                return $old;
            }
            abort_unless((int) $r->revision === (int) $v['revision'], 409, 'La solicitud cambió. Recarga antes de publicar.');
            abort_unless(in_array($r->status, ['received', 'reviewing', 'information_pending', 'quotation_in_progress', 'quotation_sent', 'negotiating'], true), 422, 'La solicitud ya no admite otra propuesta.');
            $discount = Fixed::parse($v['discount']);
            $travel = Fixed::parse($v['travel']);
            if ($discount > 0) {
                app(AuthorizationService::class)->authorize($actor, 'website.discounts.authorize');
            }
            $items = array_map(fn ($l) => ['description' => $l['description'], 'amount_cents' => Fixed::parse($l['amount'])], $v['items']);
            $subtotal = array_sum(array_column($items, 'amount_cents'));
            abort_unless($discount <= $subtotal && $subtotal + $travel - $discount <= 99999999999, 422, 'Revisa los importes y el descuento.');
            $until = \Illuminate\Support\Carbon::parse($v['valid_until'], config('public-website.timezone'))->endOfDay()->utc();
            $p = WebsiteQuotationPublication::where('request_id', $r->id)->lockForUpdate()->first();
            if (! $p) {
                $p = new WebsiteQuotationPublication(['request_id' => $r->id, 'current_version' => 0]);
            }
            abort_unless(! $p->exists || $p->current_version > 0, 422, 'Conserva la cotización histórica publicada desde el evento.');
            $number = (int) $p->current_version + 1;
            $snapshot = ['package_contract'=>$r->details['selection_snapshot']['package']??null, '_input_hash' => $hash, 'folio' => 'COT-'.str_pad((string) $r->id, 6, '0', STR_PAD_LEFT).'-V'.$number, 'description' => $v['description'], 'customer' => $r->contact, 'event' => ['date' => $r->requested_date?->toDateString(), 'occasion' => $r->details['occasion'], 'state' => $r->details['state'], 'municipality' => $r->details['municipality'], 'venue_name' => $r->details['venue_name'] ?? null, 'address_reference' => $r->details['organizer']['address_reference'] ?? null], 'items' => $items, 'subtotal_cents' => $subtotal, 'discount_cents' => $discount, 'travel_cents' => $travel, 'total_cents' => $subtotal + $travel - $discount, 'currency' => 'MXN', 'terms' => $v['terms'], 'issuer' => array_intersect_key(config('cashier_receipt.issuer'), array_flip(['name', 'rfc', 'phone', 'address'])), 'professional_notice' => app(OrganizerConfiguration::class)->read()['terms']];
            $fingerprint = hash('sha256', json_encode([$snapshot, $until->toIso8601String()], JSON_THROW_ON_ERROR));
            $p->fill(['snapshot' => $snapshot, 'fingerprint' => $fingerprint, 'valid_until' => $until, 'accepted_at' => null, 'published_by' => $actor->id, 'current_version' => $number, 'commercial_status' => 'sent'])->save();
            $version = $p->versions()->create(['uuid' => strtolower($v['request_id']), 'number' => $number, 'snapshot' => $snapshot, 'fingerprint' => $fingerprint, 'valid_until' => $until, 'created_by' => $actor->id]);
            $oldStatus = $r->status;
            $r->status = 'quotation_sent';
            $r->revision++;
            $r->last_activity_at = now();
            $r->expires_at = $until;
            $r->save();
            app(WebsiteRequestLifecycle::class)->record($r, 'commercial_quotation_published', ['from' => $oldStatus, 'to' => $r->status, 'version' => $number, 'folio' => $snapshot['folio']], $actor->id);
            if ($r->user_id) {
                app(WebsiteNotifications::class)->send(User::findOrFail($r->user_id), 'commercial-quote:'.$version->id, 'quotation', 'Tu cotización está disponible', '/mi-cuenta/solicitudes/'.$r->id);
            }

            return $version;
        }, 3);
    }

    public function link(WebsiteQuotationVersion $v): string
    {
        return URL::temporarySignedRoute('organizer.quote', now()->addDays(30), ['version' => $v->uuid]);
    }

    public function respond(WebsiteQuotationVersion $v, array $input, ?User $user = null, bool $shared = false): WebsiteCustomerAction
    {
        $r = $v->publication->request;
        if (! $shared) {
            $client = $user ? app(WebsitePlatformService::class)->clientId($user) : null;
            abort_unless($user && ((int) $r->user_id === (int) $user->id || ($client && (int) $r->client_id === (int) $client)), 403);
        }
        $data = Validator::make($input, ['uuid' => 'required|uuid', 'decision' => 'required|in:accepted,rejected', 'consent' => 'required|accepted'])->validate();
        $hash = hash('sha256', json_encode([$v->uuid, $data['decision']], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($v, $r, $user, $data, $hash) {
            $r = WebsiteEventRequest::whereKey($r->id)->lockForUpdate()->firstOrFail();
            app(\App\Services\Security\EncryptedRecordReader::class)->requireReadable($r, ['contact', 'details']);
            $p = WebsiteQuotationPublication::whereKey($v->publication_id)->lockForUpdate()->firstOrFail();
            $existing = WebsiteCustomerAction::where('uuid', $data['uuid'])->first();
            if ($existing) {
                abort_unless((int) $existing->request_id === $r->id && hash_equals($existing->payload_hash, $hash), 409);

                return $existing;
            }
            abort_unless((int) $p->current_version === (int) $v->number && $p->commercial_status === 'sent' && $v->valid_until->isFuture() && in_array($r->status, ['quotation_sent', 'negotiating'], true), 409, 'Esta versión venció, cambió o ya fue respondida. Solicita la propuesta vigente.');
            $accepted = $data['decision'] === 'accepted';
            $action = WebsiteCustomerAction::create(['uuid' => $data['uuid'], 'user_id' => $user?->id, 'request_id' => $r->id, 'client_id' => $r->client_id, 'event_id' => $r->event_id, 'type' => $accepted ? 'quotation_acceptance' : 'quotation_rejection', 'payload_hash' => $hash, 'payload' => ['version' => $v->number, 'fingerprint' => $v->fingerprint], 'status' => 'recorded']);
            $p->commercial_status = $data['decision'];
            $p->accepted_at = $accepted ? now() : null;
            $p->save();
            $old = $r->status;
            $r->status = $accepted ? 'quotation_accepted' : 'rejected';
            $r->revision++;
            $r->last_activity_at = now();
            $r->expires_at = null;
            $r->save();
            app(WebsiteRequestLifecycle::class)->record($r, 'commercial_quotation_'.$data['decision'], ['from' => $old, 'to' => $r->status, 'version' => $v->number], $user?->id);
            app(WebsiteNotifications::class)->administrators('commercial-response:'.$action->id, 'quotation_response', 'Respuesta a una cotización', '/panel/organizador?request='.$r->id);

            return $action;
        }, 3);
    }

    public function summary(WebsiteEventRequest $r): ?array
    {
        $p = WebsiteQuotationPublication::where('request_id', $r->id)->where('current_version', '>', 0)->first();
        if (! $p) {
            return null;
        }
        $v = $p->versions()->where('number', $p->current_version)->firstOrFail();
        $s = $v->snapshot;

        return ['commercial' => true, 'document_url' => $this->link($v), 'description' => $s['description'], 'total' => Fixed::money($s['total_cents']), 'deposit_recorded' => '0.00', 'deposit_percent' => 0, 'fingerprint' => $v->fingerprint, 'valid_until' => $v->valid_until, 'accepted_at' => $p->accepted_at, 'eligible' => $p->commercial_status === 'sent' && $v->valid_until->isFuture() && in_array($r->status, ['quotation_sent', 'negotiating'], true), 'version' => $v];
    }
}
