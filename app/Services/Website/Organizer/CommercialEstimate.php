<?php

namespace App\Services\Website\Organizer;

use App\Models\WebsiteCommercialProfile;
use App\Services\Commercial\Fixed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CommercialEstimate
{
    public function calculate(array $input): array
    {
        $lines = [];
        $unknown = [];
        $total = 0;
        if (! empty($input['package_id'])) {
            $p = WebsiteCommercialProfile::where('package_id', $input['package_id'])->where('status', 'published')->first();
            if (! $p) {
                throw ValidationException::withMessages(['organizer.package_id' => 'El paquete ya no está publicado. Selecciona otro o solicita una recomendación.']);
            }
            $price = CommercialPrice::project($p)['amount_cents'];
            $publicVersion = app(\App\Services\Packages\PackagePublicContent::class)->project($p)['package_version_id'] ?? null;
            $version = $publicVersion ? \App\Models\PackageVersion::whereKey($publicVersion)->where('package_id', $p->package_id)->firstOrFail() : null;
            $selection = $version ? app(\App\Services\Packages\PackageContracts::class)->selection($version->content, $input['package_option_keys'] ?? []) : ['selected_options' => [], 'amount_cents' => $price];
            if ($price !== null) {
                $price = $selection['amount_cents'];
            }
            $lines[] = ['kind' => 'package', 'id' => $p->package_id, 'version_id' => $version?->id, 'name' => $p->name, 'amount_cents' => $price, 'selected_options' => array_map(fn ($o) => $price !== null ? $o : array_diff_key($o, ['price_delta_cents' => true]), $selection['selected_options'])];
            if ($price === null) {
                $unknown[] = 'Precio del paquete sujeto a cotización';
            } else {
                $total += $price;
            }
        } else {
            $unknown[] = 'Selección y evaluación del espectáculo';
        }
        $ids = array_values(array_unique($input['service_ids'] ?? []));
        $services = DB::table('website_commercial_services')->whereIn('id', $ids)->where('published', true)->orderBy('sort_order')->get();
        if ($services->count() !== count($ids)) {
            throw ValidationException::withMessages(['organizer.service_ids' => 'Un servicio dejó de estar publicado. Revisa la selección.']);
        }
        foreach ($services as $s) {
            $amount = $s->price_cents === null ? null : (int) $s->price_cents;
            $lines[] = ['kind' => 'service', 'id' => $s->id, 'name' => $s->name, 'amount_cents' => $amount];
            if ($amount === null) {
                $unknown[] = $s->name;
            } else {
                $total += $amount;
            }
        }
        $normalize = fn ($s) => Str::lower(Str::ascii(Str::squish($s ?? '')));
        $rate = collect(app(OrganizerConfiguration::class)->read()['travel_rates'])->first(fn ($r) => $normalize($r['state']) === $normalize($input['state'] ?? '') && $normalize($r['municipality']) === $normalize($input['municipality'] ?? ''));
        if ($rate) {
            $total += (int) $rate['price_cents'];
            $lines[] = ['kind' => 'travel', 'name' => 'Traslado comercial de referencia', 'amount_cents' => (int) $rate['price_cents']];
        } else {
            $unknown[] = 'Traslado y condiciones del recinto';
        }
        $recommendations = [];
        if (isset($input['budget']) && is_numeric($input['budget'])) {
            $budget = Fixed::parse(number_format((float) $input['budget'], 2, '.', ''));
            $recommendations = WebsiteCommercialProfile::whereNotNull('package_id')->where('status', 'published')->where('show_price', true)->where('price_cents', '>', 0)->where(fn ($q) => $q->whereNull('price_mode')->orWhereIn('price_mode', ['fixed', 'from']))->where('price_cents', '<=', $budget)->where(fn ($q) => $q->doesntHave('eventTypes')->orWhereHas('eventTypes', fn ($t) => $t->where('event_types.id', $input['event_type_id'] ?? 0)))->orderByDesc('price_cents')->limit(3)->get(['package_id', 'name', 'price_cents', 'show_price', 'price_mode'])->map(fn ($profile) => $profile->only(['package_id', 'name', 'price_cents']) + ['price_label' => CommercialPrice::project($profile)['label']])->all();
        }

        return ['recommended_packages' => $recommendations, 'currency' => 'MXN', 'label' => 'Estimación comercial preliminar', 'known_total_cents' => $total, 'formatted_total' => Fixed::money($total), 'complete' => ! $unknown, 'lines' => $lines, 'subject_to_review' => array_values(array_unique($unknown)), 'notice' => app(OrganizerConfiguration::class)->read()['terms']];
    }
}
