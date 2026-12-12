<?php

namespace App\Services\Website;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class WebsiteSettings
{
    public const DEFAULTS = [
        'limited_from' => 1, 'consult_from' => 3, 'request_expiration_days' => 7,
        'deposit_percent' => 30, 'deposit_required_before_confirmation' => null,
        'ga4_measurement_id' => null, 'analytics_privacy_approved' => false, 'analytics_enhanced_measurement_disabled' => false,
        'recognition_levels' => ['Miembro', 'Distinguido', 'Embajador'], 'hidden_family_ids' => [],
    ];

    public function read(): array
    {
        $row = Schema::hasTable('website_platform_settings') ? DB::table('website_platform_settings')->where('id', 1)->first() : null;

        return ['revision' => $row?->revision ?? 0, 'configuration' => array_replace(self::DEFAULTS, $row ? json_decode($row->configuration, true, flags: JSON_THROW_ON_ERROR) : [])];
    }

    public function save(User $actor, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
        $data = Validator::make($input, [
            'revision' => ['required', 'integer', 'min:0'], 'limited_from' => ['required', 'integer', 'min:1', 'max:100000'],
            'consult_from' => ['required', 'integer', 'gt:limited_from', 'max:100001'],
            'request_expiration_days' => ['required', 'integer', 'between:1,365'], 'deposit_percent' => ['required', 'integer', 'between:0,100'],
            'deposit_required_before_confirmation' => ['nullable', 'boolean'], 'ga4_measurement_id' => ['nullable', 'regex:/^G-[A-Z0-9]{6,20}$/D'],
            'analytics_privacy_approved' => ['required', 'boolean'], 'analytics_enhanced_measurement_disabled' => ['sometimes', 'boolean'], 'recognition_levels' => ['sometimes', 'array', 'min:1', 'max:10'],
            'hidden_family_ids' => ['sometimes', 'array', 'max:500'], 'hidden_family_ids.*' => ['integer', 'distinct', 'exists:product_families,id'],
            'recognition_levels.*' => ['required', 'string', 'max:60', 'distinct'],
        ])->validate();
        foreach (['limited_from', 'consult_from', 'request_expiration_days', 'deposit_percent'] as $key) {
            $data[$key] = (int) $data[$key];
        }
        if (isset($data['analytics_enhanced_measurement_disabled'])) {
            $data['analytics_enhanced_measurement_disabled'] = (bool) (int) $data['analytics_enhanced_measurement_disabled'];
        }
        $data['analytics_privacy_approved'] = (bool) (int) $data['analytics_privacy_approved'];
        if (array_key_exists('deposit_required_before_confirmation', $data)) {
            $data['deposit_required_before_confirmation'] = $data['deposit_required_before_confirmation'] === null ? null : (bool) (int) $data['deposit_required_before_confirmation'];
        }
        DB::transaction(function () use ($actor, $data) {
            $old = DB::table('website_platform_settings')->where('id', 1)->lockForUpdate()->first();
            abort_unless((int) ($old?->revision ?? 0) === (int) $data['revision'], 409, 'La configuración cambió. Recarga antes de guardar.');
            $values = array_replace($this->read()['configuration'], collect($data)->except('revision')->all());
            DB::table('website_platform_settings')->updateOrInsert(['id' => 1], ['configuration' => json_encode($values, JSON_THROW_ON_ERROR), 'revision' => (int) $data['revision'] + 1, 'updated_by' => $actor->id, 'created_at' => $old?->created_at ?? now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'website.settings.changed', 'website_platform_settings', 1, $values, $old ? json_decode($old->configuration, true) : []);
        });
    }

    public function ga4(): ?string
    {
        $data = $this->read()['configuration'];

        return $data['analytics_enhanced_measurement_disabled'] && $data['analytics_privacy_approved'] && collect(app(PublicWebsiteService::class)->published()['entries']['legal'])->contains('slug', 'privacy_policy') && is_string($data['ga4_measurement_id']) && preg_match('/^G-[A-Z0-9]{6,20}$/D', $data['ga4_measurement_id']) ? $data['ga4_measurement_id'] : null;
    }
}
