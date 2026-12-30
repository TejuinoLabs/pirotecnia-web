<?php

namespace App\Services\Website\Organizer;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use App\Services\Website\WebsiteSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class OrganizerConfiguration
{
    public function read(): array
    {
        return array_replace(['event_type_options' => [], 'palette' => [], 'styles' => [], 'moment_options' => [], 'budget_bands' => [], 'packages_header_profile_id' => null, 'quote_valid_days' => 15, 'portfolio_categories' => [], 'visual_categories' => [], 'video_hosts' => [], 'travel_rates' => [], 'notification_user_ids' => [], 'terms' => 'La propuesta está sujeta a disponibilidad, condiciones del recinto, logística y revisión profesional.', 'intro' => 'Cuéntanos qué quieres celebrar. El equipo revisará tu propuesta antes de confirmar.'], app(WebsiteSettings::class)->read()['configuration']['organizer'] ?? []);
    }

    public function save(User $actor, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'website.organizer.configure');
        $v = Validator::make($input, ['event_type_options' => 'sometimes|array|max:100', 'event_type_options.*.enabled' => 'required|boolean', 'event_type_options.*.icon' => 'required|in:sparkles,heart,cake,building,star,gift,church,graduation,music', 'event_type_options.*.sort_order' => 'required|integer|between:0,100000', 'palette' => 'sometimes|array|max:12', 'palette.*.name' => 'required|string|max:50', 'palette.*.hex' => ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'], 'styles' => 'sometimes|array|max:20', 'styles.*' => 'required|string|max:100|distinct', 'moment_options' => 'sometimes|array|max:20', 'moment_options.*' => 'required|string|max:100|distinct', 'budget_bands' => 'sometimes|array|max:24', 'budget_bands.*.id' => 'required|alpha_dash|max:60|distinct', 'budget_bands.*.label' => 'required|string|max:100', 'budget_bands.*.min_cents' => 'required|integer|min:0|max:99999999999', 'budget_bands.*.max_cents' => 'required|integer|min:1|max:99999999999', 'packages_header_profile_id' => 'nullable|integer|min:1', 'revision' => 'required|integer|min:0', 'quote_valid_days' => 'required|integer|between:1,365', 'portfolio_categories' => 'present|array|max:40', 'portfolio_categories.*' => 'string|max:100|distinct', 'visual_categories' => 'present|array|max:40', 'visual_categories.*' => 'string|max:100|distinct', 'video_hosts' => 'present|array|max:20', 'video_hosts.*' => ['string', 'max:253', 'regex:/^(?!localhost$)(?![0-9.]+$)[a-z0-9]+(?:[.-][a-z0-9]+)*\.[a-z]{2,}$/D'], 'travel_rates' => 'present|array|max:100', 'travel_rates.*.state' => 'required|string|max:120', 'travel_rates.*.municipality' => 'required|string|max:120', 'travel_rates.*.price_cents' => 'required|integer|min:0|max:99999999999', 'notification_user_ids' => 'present|array|max:30', 'notification_user_ids.*' => 'integer|distinct|exists:users,id', 'terms' => 'required|string|max:5000', 'intro' => 'required|string|max:2000'])->validate();
        foreach ($v['budget_bands'] ?? [] as $band) {
            abort_unless($band['max_cents'] >= $band['min_cents'], 422, 'Revisa los límites de los rangos de presupuesto.');
        }
        foreach (array_keys($v['event_type_options'] ?? []) as $id) {
            abort_unless(\App\Models\EventType::whereKey($id)->exists(), 422, 'Selecciona un tipo de evento existente.');
        }
        if (! empty($v['packages_header_profile_id'])) {
            abort_unless(\App\Models\WebsiteCommercialProfile::whereKey($v['packages_header_profile_id'])->whereNotNull('package_id')->where('status', 'published')->exists(), 422, 'Selecciona una experiencia publicada para el encabezado.');
        }
        foreach ($v['notification_user_ids'] as $id) {
            abort_unless(app(AuthorizationService::class)->allows(User::findOrFail($id), 'website.requests.view'), 422, 'El destinatario debe poder consultar solicitudes.');
        }
        DB::transaction(function () use ($actor, $v) {
            $row = DB::table('website_platform_settings')->where('id', 1)->lockForUpdate()->first();
            abort_unless((int) ($row->revision ?? 0) === (int) $v['revision'], 409, 'La configuración cambió. Recarga antes de guardar.');
            $all = app(WebsiteSettings::class)->read()['configuration'];
            $all['organizer'] = array_replace($all['organizer'] ?? [], collect($v)->except('revision')->all());
            DB::table('website_platform_settings')->updateOrInsert(['id' => 1], ['configuration' => json_encode($all, JSON_THROW_ON_ERROR), 'revision' => (int) $v['revision'] + 1, 'updated_by' => $actor->id, 'created_at' => $row->created_at ?? now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'website.organizer.configuration', 'website_platform_settings', 1, ['revision' => $v['revision'] + 1]);
        });
    }
}
