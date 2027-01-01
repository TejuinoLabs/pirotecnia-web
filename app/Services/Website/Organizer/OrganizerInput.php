<?php

namespace App\Services\Website\Organizer;

use App\Models\EventType;
use Illuminate\Support\Facades\Validator;

final class OrganizerInput
{
    public function validate(array $input): array
    {
        $validator = Validator::make($input, ['package_option_keys' => 'nullable|array|max:60', 'package_option_keys.*' => 'uuid|distinct', 'product_reference_ids' => 'nullable|array|max:12', 'product_reference_ids.*' => 'integer|distinct|min:1', 'flow_version' => 'sometimes|integer|in:2', 'date_pending' => 'sometimes|boolean', 'state_id' => 'required_if:flow_version,2|nullable|string|size:2', 'municipality_id' => 'required_if:flow_version,2|nullable|string|size:5', 'budget_band_id' => 'nullable|string|max:60', 'moment_choices' => 'nullable|array|max:12', 'moment_choices.*' => 'string|max:100', 'visual_reference_ids' => 'nullable|array|max:12', 'visual_reference_ids.*' => 'integer|distinct', 'event_type_id' => 'required|integer|exists:event_types,id', 'package_id' => 'nullable|integer|exists:packages,id', 'portfolio_id' => 'nullable|integer|exists:website_portfolio_events,id', 'experience' => 'required|in:packages,custom,budget', 'colors' => 'nullable|array|max:12', 'colors.*' => 'nullable|string|max:50', 'style' => 'nullable|string|max:100', 'moments' => 'nullable|string|max:1000', 'intensity' => 'nullable|in:suave,moderada,intensa', 'lower_sound' => 'sometimes|boolean', 'references' => 'nullable|array|max:5', 'references.*' => 'nullable|string|max:2048', 'budget_flexible' => 'sometimes|boolean', 'service_ids' => 'nullable|array|max:20', 'service_ids.*' => 'integer|distinct|exists:website_commercial_services,id', 'address_reference' => 'nullable|string|max:500', 'preferred_contact' => 'required|in:whatsapp,phone,email', 'estimate' => 'prohibited', 'technical_parameters' => 'prohibited', 'sequence' => 'prohibited', 'quantities' => 'prohibited']);
        if ($validator->fails()) {
            throw \Illuminate\Validation\ValidationException::withMessages(collect($validator->errors()->messages())->mapWithKeys(fn ($messages, $key) => ['organizer.'.$key => $messages])->all());
        }
        $v = $validator->validated();
        if (count($v['visual_reference_ids'] ?? []) + count($v['product_reference_ids'] ?? []) > 12) {
            throw \Illuminate\Validation\ValidationException::withMessages(['organizer.product_reference_ids' => 'Selecciona hasta doce referencias visuales en total.']);
        }
        if (! app(OrganizerPresentation::class)->eventTypes()->contains('id', (int) $v['event_type_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['organizer.event_type_id' => 'Elige un tipo de celebración disponible.']);
        }
        if (($v['flow_version'] ?? null) === 2 || (string) ($v['flow_version'] ?? '') === '2') {
            app(OrganizerGeography::class)->resolve($v['state_id'], $v['municipality_id']);
            if ($v['experience'] === 'packages' && empty($v['package_id'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['organizer.package_id' => 'Selecciona una experiencia publicada o personaliza tu propuesta.']);
            }
            if ($v['experience'] !== 'packages' && ! empty($v['package_id'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['organizer.package_id' => 'Elige Explorar experiencias para solicitar un paquete.']);
            }
        }
        if (! empty($v['visual_reference_ids']) && \App\Models\WebsitePortfolioEvent::whereIn('id', $v['visual_reference_ids'])->where('status', 'published')->count() !== count($v['visual_reference_ids'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['organizer.visual_reference_ids' => 'Una referencia visual dejó de estar disponible. Revisa la selección.']);
        }
        if (! empty($v['product_reference_ids']) && app(\App\Services\Products\ProductContentService::class)->publicProducts()->whereIn('id', $v['product_reference_ids'])->count() !== count($v['product_reference_ids'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['organizer.product_reference_ids' => 'Una referencia de producto dejó de estar publicada o autorizada. Revisa tu selección.']);
        }
        $v['colors'] = array_values(array_filter($v['colors'] ?? []));
        foreach ($v['references'] ?? [] as $url) {
            if ($url) {
                app(VideoUrl::class)->normalize($url);
            }
        }
        if (! empty($v['portfolio_id'])) {
            abort_unless(\App\Models\WebsitePortfolioEvent::whereKey($v['portfolio_id'])->where('status', 'published')->exists(), 422, 'La referencia de portafolio dejó de estar publicada.');
        }

        return $v;
    }

    public function budget(array $input, ?string $amount): ?string
    {
        if (empty($input['budget_band_id'])) {
            return $amount;
        }
        $band = collect(app(OrganizerConfiguration::class)->read()['budget_bands'])->firstWhere('id', $input['budget_band_id']);
        if (! $band || $amount === null || \App\Services\Commercial\Fixed::parse($amount) !== (int) $band['max_cents']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['organizer.budget_band_id' => 'El rango de presupuesto cambió. Revisa la opción o escribe tu presupuesto.']);
        }

        return $amount;
    }

    public function occasion(int $id): string
    {
        return EventType::findOrFail($id)->name;
    }
}
