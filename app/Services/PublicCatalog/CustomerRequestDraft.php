<?php

namespace App\Services\PublicCatalog;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Unsubmitted customer capture, isolated from ordinary public/POS carts and published revisions. */
class CustomerRequestDraft
{
    public function open(object $request): array
    {
        $this->available();

        return DB::transaction(function () use ($request) {
            DB::table('public_catalog_requests')->where('id', $request->id)->lockForUpdate()->firstOrFail();
            $state = app(RequestCollaboration::class)->state($request->id);
            abort_if($state['read_only'], 409, 'Esta solicitud ya no admite modificaciones.');
            if (! DB::table('public_request_customer_drafts')->where('request_id', $request->id)->exists()) {
                $customer = $state['customer'];
                $customer['delivery'] = $state['draft']['delivery'] !== null;
                DB::table('public_request_customer_drafts')->insert(['request_id' => $request->id, 'base_revision' => $state['revision'], 'payload' => Crypt::encryptString(json_encode(['items' => $state['draft']['items'], 'customer' => $customer], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now()]);
            }

            return $this->read($request);
        });
    }

    public function read(object $request): array
    {
        $this->available();
        $draft = DB::table('public_request_customer_drafts')->where('request_id', $request->id)->first();
        abort_unless($draft, 404, 'El borrador se envió o se descartó. Vuelve al seguimiento de tu solicitud.');
        $state = app(RequestCollaboration::class)->state($request->id);

        $payload = json_decode(Crypt::decryptString($draft->payload), true, flags: JSON_THROW_ON_ERROR);
        $restored = app(PublicCartService::class)->restore($payload['items'], $request);
        $payload['items'] = $restored['items'];

        return ['draft_token' => $this->token($draft), 'removed' => $restored['removed'], 'version' => (int) $draft->version, 'base_revision' => (int) $draft->base_revision, 'latest_revision' => $state['revision'], 'reference' => $request->reference, 'payload' => $payload, 'latest' => ['items' => $state['draft']['items'], 'customer' => [...$state['customer'], 'delivery' => $state['draft']['delivery'] !== null]], 'read_only' => $state['read_only'], 'local_key' => 'psr.request.draft.'.$request->uuid, 'encryption_key' => base64_encode(hash_hmac('sha256', 'customer-draft:'.$request->uuid, config('app.key'), true))];
    }

    public function save(object $request, array $input): array
    {
        $this->available();
        $data = Validator::make($input, [
            'draft_token' => ['required', 'string', 'size:64'], 'version' => ['required', 'integer', 'min:0'], 'operation_id' => ['required', 'uuid'], 'base_revision' => ['required', 'integer', 'min:0'], 'rebase_revision' => ['sometimes', 'integer', 'min:0'],
            'payload' => ['required', 'array'], 'payload.items' => ['present', 'array', 'max:50'], 'payload.items.*.presentation_id' => ['required', 'integer', 'min:1', 'distinct'], 'payload.items.*.quantity' => ['required', 'integer', 'between:1,999999'],
            'payload.customer.delivery_method' => ['sometimes', 'in:rapid,scheduled,pickup,legacy'], 'payload.customer.payment_method' => ['sometimes', 'in:cash,transfer,mercadopago'], 'payload.customer' => ['required', 'array'], 'payload.customer.name' => ['nullable', 'string', 'max:255'], 'payload.customer.phone' => ['nullable', 'string', 'max:100'], 'payload.customer.email' => ['nullable', 'string', 'max:255'], 'payload.customer.address' => ['nullable', 'string', 'max:255'], 'payload.customer.address_references' => ['nullable', 'string', 'max:500'], 'payload.customer.notes' => ['nullable', 'string', 'max:1000'], 'payload.customer.delivery' => ['required', 'boolean'], 'payload.customer.privacy_consent' => ['sometimes', 'boolean'], 'payload.customer.latitude' => ['nullable', 'numeric', 'between:-90,90'], 'payload.customer.longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['version' => 'borrador guardado', 'base_revision' => 'actualización de la solicitud', 'rebase_revision' => 'actualización revisada', 'operation_id' => 'referencia de guardado', 'payload' => 'borrador', 'payload.items' => 'productos', 'payload.items.*.presentation_id' => 'presentación', 'payload.items.*.quantity' => 'cantidad', 'payload.customer' => 'datos de contacto', 'payload.customer.name' => 'nombre', 'payload.customer.phone' => 'teléfono', 'payload.customer.email' => 'correo electrónico', 'payload.customer.address' => 'dirección', 'payload.customer.address_references' => 'referencias de la dirección', 'payload.customer.notes' => 'comentarios', 'payload.customer.delivery' => 'envío', 'payload.customer.privacy_consent' => 'consentimiento de privacidad', 'payload.customer.latitude' => 'latitud', 'payload.customer.longitude' => 'longitud'])->validate();
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $data, $hash) {
            DB::table('public_catalog_requests')->where('id', $request->id)->lockForUpdate()->firstOrFail();
            $state = app(RequestCollaboration::class)->state($request->id);
            abort_if($state['read_only'], 409, 'Esta solicitud ya no admite modificaciones.');
            $draft = DB::table('public_request_customer_drafts')->where('request_id', $request->id)->lockForUpdate()->first();
            abort_unless($draft, 409, 'El borrador se envió o se descartó. Tu captura se conserva.');
            if ($draft->last_operation_id === $data['operation_id']) {
                abort_unless(hash_equals($draft->last_payload_hash, $hash), 409, 'Este guardado ya corresponde a otro cambio.');

                return $this->read($request);
            }
            abort_unless(hash_equals($this->token($draft), $data['draft_token']) && (int) $draft->version === $data['version'] && (int) $draft->base_revision === $data['base_revision'], 409, 'Otro dispositivo modificó el borrador. Tu captura se conserva; compara antes de continuar.');
            if (isset($data['rebase_revision'])) {
                abort_unless($data['rebase_revision'] === $state['revision'], 409, 'El equipo volvió a actualizar la solicitud. Revisa los cambios más recientes.');
            }
            // Reuse trusted product metadata; the browser only chooses identifiers and quantities.
            $known = collect([...$state['draft']['items'], ...json_decode(Crypt::decryptString($draft->payload), true)['items']])->keyBy('presentation_id');
            $items = array_map(fn ($i) => array_replace($known->get($i['presentation_id'], ['name' => 'Producto seleccionado', 'presentation_label' => '', 'unit_price' => null]), $i), $data['payload']['items']);
            DB::table('public_request_customer_drafts')->where('id', $draft->id)->update(['version' => $draft->version + 1, 'base_revision' => $data['rebase_revision'] ?? $draft->base_revision, 'payload' => Crypt::encryptString(json_encode(['items' => $items, 'customer' => $data['payload']['customer']], JSON_THROW_ON_ERROR)), 'last_operation_id' => $data['operation_id'], 'last_payload_hash' => $hash, 'updated_at' => now()]);

            return $this->read($request);
        });
    }

    public function cancel(object $request, int $version, string $token): void
    {
        $this->available();
        DB::transaction(function () use ($request, $version, $token) {
            DB::table('public_catalog_requests')->where('id', $request->id)->lockForUpdate()->firstOrFail();
            $draft = DB::table('public_request_customer_drafts')->where('request_id', $request->id)->lockForUpdate()->first();
            if (! $draft) {
                return;
            }
            abort_unless(hash_equals($this->token($draft), $token) && (int) $draft->version === $version, 409, 'Otro dispositivo modificó el borrador. Revisa su contenido antes de descartarlo.');
            DB::table('public_request_customer_drafts')->where('id', $draft->id)->delete();
        });
    }

    public function prepareSubmission(object $request, array $input): array
    {
        $draft = DB::table('public_request_customer_drafts')->where('request_id', $request->id)->lockForUpdate()->first();
        abort_unless($draft && hash_equals($this->token($draft), $input['draft_token']) && (int) $draft->version === $input['draft_version'] && (int) $draft->base_revision === $input['revision'], 409, 'Tu borrador o la propuesta cambiaron. Conservamos tu captura para que puedas revisarla.');
        abort_unless(app(PublicCatalogService::class)->settings()['enabled'], 422, 'El catálogo no admite solicitudes por el momento. Conservamos tu borrador.');
        $selection = app(PublicCatalogService::class)->validateCustomerRequest(array_replace($input['selection'], ['request_id' => $request->uuid]));
        $items = app(PublicCatalogService::class)->quoteCollaborationItems($selection['items'], $request);
        $customer = array_intersect_key($selection, array_flip(['name', 'phone', 'email', 'address', 'address_references', 'notes', 'latitude', 'longitude', 'privacy_consent', 'delivery_method', 'payment_method']));
        $old = $request->delivery_quote ? json_decode($request->delivery_quote, true) : null;
        $previous = json_decode(Crypt::decryptString($request->customer), true);
        $sameAddress = collect(['address', 'address_references', 'latitude', 'longitude'])->every(fn ($key) => ($customer[$key] ?? null) === ($previous[$key] ?? null));
        $quote = $selection['delivery'] ? ($old && $sameAddress && (($selection['delivery_method'] ?? null) === 'legacy' ? null : ($selection['delivery_method'] ?? null)) === ($previous['delivery_method'] ?? null) ? $old : app(DeliveryFeeService::class)->quote($old['configuration'] ?? app(PublicCatalogService::class)->settings(), $selection)) : null;
        if ($quote) {
            unset($quote['authorized_by'],$quote['authorized_at']);
            $quote['authorized'] = false;
        }

        return compact('items', 'customer', 'quote');
    }

    private function token(object $draft): string
    {
        return hash_hmac('sha256', 'customer-draft-instance:'.$draft->request_id.':'.$draft->id, config('app.key'));
    }

    private function available(): void
    {
        abort_unless(app(RequestCollaboration::class)->available() && Schema::hasTable('public_request_customer_drafts'), 503, 'La edición de solicitudes no está disponible por el momento.');
    }
}
