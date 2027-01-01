<?php

namespace App\Services\Website\Organizer;

use App\Models\Clients as Client;
use App\Models\Event;
use App\Models\Package;
use App\Models\User;
use App\Models\WebsiteEventRequest;
use App\Models\WebsiteQuotationPublication;
use App\Services\Authorization\AuthorizationService;
use App\Services\Commercial\Fixed;
use App\Services\Website\WebsiteRequestLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ConvertCommercialRequest
{
    public function convert(User $actor, int $id, array $input): Event
    {
        $auth = app(AuthorizationService::class);
        $auth->authorize($actor, 'website.requests.view');
        $auth->authorize($actor, 'website.requests.convert');
        $auth->authorize($actor, 'events.create');
        $v = Validator::make($input, ['revision' => 'required|integer|min:1', 'package_id' => 'required|integer|exists:packages,id', 'client_id' => 'nullable|integer|exists:clients,id'])->validate();

        return DB::transaction(function () use ($actor, $id, $v) {
            $r = WebsiteEventRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            app(\App\Services\Security\EncryptedRecordReader::class)->requireReadable($r, ['contact', 'details']);
            if ($r->status === 'converted' && $r->event_id) {
                return Event::findOrFail($r->event_id);
            }
            abort_unless(isset($r->details['organizer']) && (int) $r->revision === (int) $v['revision'] && $r->status === 'quotation_accepted' && ! $r->event_id, 409, 'Revisa la aceptación y la versión vigente antes de convertir.');
            abort_unless($r->requested_date, 422, 'Confirma una fecha real con el cliente antes de convertir la solicitud.');
            $p = WebsiteQuotationPublication::where('request_id', $r->id)->lockForUpdate()->firstOrFail();
            abort_unless($p->current_version > 0 && $p->commercial_status === 'accepted' && $p->accepted_at, 422, 'La cotización vigente debe estar aceptada.');
            $version = $p->versions()->where('number', $p->current_version)->firstOrFail();
            $snapshot = $version->snapshot;
            Package::findOrFail($v['package_id']);
            $contact = $r->contact;
            $phone = \App\Services\Cashier\PosCustomerService::phoneKey($contact['phone']);
            $identity = hash_hmac('sha256', $phone, config('app.key'));
            DB::table('website_commercial_identities')->insertOrIgnore(['identity_hash' => $identity, 'client_id' => null]);
            $guard = DB::table('website_commercial_identities')->where('identity_hash', $identity)->lockForUpdate()->firstOrFail();
            if (! empty($v['client_id'])) {
                app(AuthorizationService::class)->authorize($actor, 'customers.manage');
                $client = Client::findOrFail($v['client_id']);
                abort_unless(! $guard->client_id || (int) $guard->client_id === $client->id, 409, 'Este contacto ya está asociado a otro cliente. Revisa la asociación.');
            } elseif ($guard->client_id) {
                $client = Client::findOrFail($guard->client_id);
            } else {
                $normalized = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
                $matches = Client::where(fn ($q) => $q->where('pos_phone_key', $phone)->orWhereRaw($normalized.' IN (?, ?, ?)', [$phone, '52'.$phone, '521'.$phone]))->lockForUpdate()->get();
                if (! empty($contact['email'])) {
                    $matches = $matches->merge(Client::whereRaw('LOWER(email) = ?', [mb_strtolower($contact['email'])])->lockForUpdate()->get())->unique('id');
                }
                abort_unless($matches->count() <= 1, 422, 'Hay varios clientes con este contacto. Selecciona el cliente correcto.');
                $client = $matches->first();
                if (! $client) {
                    app(AuthorizationService::class)->authorize($actor, 'customers.manage');
                    $client = new Client;
                    $client->forceFill(['name' => $contact['name'], 'phone' => $contact['phone'], 'email' => $contact['email'] ?? null, 'address' => null, 'active' => true, 'pos_phone_key' => $phone])->save();
                }
            }
            abort_unless($client->active, 422, 'El cliente está inactivo. Revisa su cuenta antes de convertir.');
            DB::table('website_commercial_identities')->where('identity_hash', $identity)->update(['client_id' => $client->id]);
            $details = $r->details;
            $event = new Event;
            $event->forceFill(['package_id' => $v['package_id'], 'event_type_id' => $r->event_type_id, 'date' => now(config('public-website.timezone'))->toDateString(), 'phone' => $contact['phone'], 'client_name' => $contact['name'], 'client_address' => $client->address, 'event_address' => $details['organizer']['address_reference'] ?? ($details['venue_name'] ?? $details['municipality']), 'event_date' => $r->requested_date->format('Y-m-d').' '.($details['estimated_time'] ?? '00:00').':00', 'status' => 'pending', 'price' => Fixed::money($snapshot['total_cents']), 'discount' => '0.00', 'advance' => '0.00', 'travel_expenses' => '0.00', 'contract_description' => $snapshot['description'], 'notes' => 'Propuesta comercial '.$snapshot['folio'].'. Fecha, horario, logística y disponibilidad pendientes de validación.'])->save();
            // Linking a package is descriptive. Do not invoke reservation, scheduling, staff, equipment or preparation services.
            $commercial = $snapshot['package_contract'] ?? null;
            $contractVersion = null;
            if ($commercial) {
                abort_unless((int) $commercial['package_id'] === (int) $v['package_id'], 422, 'La propuesta aceptada corresponde a otro paquete. Publica y acepta una modificación comercial.');
                if (! empty($commercial['package_version_id'])) {
                    $contractVersion = \App\Models\PackageVersion::whereKey($commercial['package_version_id'])->where('package_id', $v['package_id'])->firstOrFail();
                }
            }
            $pivot = ['quantity' => 1, 'price' => Fixed::money($snapshot['total_cents'])];
            if (app(\App\Services\Packages\PackageEditions::class)->available()) {
                $pivot['package_version_id'] = $contractVersion?->id;
                $pivot['selected_options'] = array_column($commercial['selected_options'] ?? [], 'key');
                $pivot['contract_snapshot'] = ['provenance' => 'accepted_commercial_quote', 'version_id' => $contractVersion?->id, 'version_number' => $contractVersion?->number, 'quotation_version_id' => $version->id, 'commercial' => ['name' => $commercial['name'] ?? $snapshot['description'], 'description' => $snapshot['description'], 'duration' => $commercial['duration'] ?? null, 'terms' => $snapshot['terms'] ?? null], 'selected_options' => $commercial['selected_options'] ?? [], 'agreed_unit_price_cents' => $snapshot['total_cents']];
            }
            $event->packages()->attach($v['package_id'], $pivot);
            $r->event_id = $event->id;
            $r->client_id = $client->id;
            $r->status = 'converted';
            $r->revision++;
            $r->last_activity_at = now();
            $r->save();
            $p->event_id = $event->id;
            $p->save();
            app(WebsiteRequestLifecycle::class)->record($r, 'commercial_converted', ['event_id' => $event->id, 'client_id' => $client->id, 'version' => $version->number, 'status' => 'pending'], $actor->id);

            return $event;
        }, 3);
    }
}
