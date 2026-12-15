<?php

namespace App\Services\Promotions;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PromotionConfiguration
{
    public function authorize(User $actor): void
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');
    }

    public function save(User $actor, array $input, ?int $id = null): object
    {
        $this->authorize($actor);
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:180'], 'version' => ['required', 'integer', 'min:0'], 'publication_state' => ['required', 'in:draft,active,paused'],
            'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'], 'priority' => ['required', 'integer', 'between:0,9999'],
            'configuration' => ['required', 'array'], 'configuration.title' => ['required', 'string', 'max:180'], 'configuration.description' => ['nullable', 'string', 'max:1000'],
            'configuration.internal_description' => ['nullable', 'string', 'max:3000'], 'configuration.image' => ['nullable', 'string', 'regex:~^/sitio/medios/[0-9]+$~'],
            'configuration.channels' => ['required', 'array', 'min:1'], 'configuration.channels.*' => ['in:online,pos'],
            'configuration.product_ids' => ['required', 'array', 'min:1'], 'configuration.product_ids.*' => ['integer', 'distinct', 'exists:products,id'],
            'configuration.segment_ids' => ['sometimes', 'array'], 'configuration.segment_ids.*' => ['integer', 'distinct', 'exists:promotion_segments,id'],
            'configuration.account_requirement' => ['required', 'in:any,guest,registered'], 'configuration.conditions' => ['nullable', 'array'],
            'configuration.discount_type' => ['required', 'in:percent,fixed'], 'configuration.discount_value' => ['required', 'integer', 'min:1', 'max:999999999'],
            'configuration.maximum_discount_cents' => ['nullable', 'integer', 'min:1', 'max:999999999'], 'configuration.minimum_subtotal_cents' => ['required', 'integer', 'min:0', 'max:999999999'],
            'configuration.global_limit' => ['nullable', 'integer', 'min:1'], 'configuration.customer_limit' => ['nullable', 'integer', 'min:1'],
            'configuration.minimum_margin_bps' => ['required', 'integer', 'between:0,10000'], 'configuration.stacking' => ['required', 'in:exclusive,stack'],
            'configuration.automatic' => ['required', 'boolean'], 'configuration.with_manual_discount' => ['required', 'boolean'],
            'configuration.code' => ['nullable', 'string', 'regex:/^[A-Z0-9_-]{3,40}$/D'],
            'configuration.placements' => ['required', 'array'], 'configuration.placements.*' => ['in:section,banner,product,account,cart'],
            'configuration.weekdays' => ['sometimes', 'array'], 'configuration.weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'configuration.hours' => ['nullable', 'array', 'size:2'], 'configuration.hours.*' => ['date_format:H:i'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['name' => 'nombre', 'configuration.title' => 'título público', 'configuration.product_ids' => 'artículos elegibles', 'configuration.channels' => 'canales', 'configuration.discount_value' => 'valor del descuento', 'configuration.minimum_margin_bps' => 'margen mínimo', 'configuration.placements' => 'ubicaciones de publicación', 'starts_at' => 'inicio', 'ends_at' => 'vencimiento', 'version' => 'versión'])->validate();
        $c = $data['configuration'];
        $data['version'] = (int) $data['version'];
        $data['priority'] = (int) $data['priority'];
        foreach (['discount_value', 'minimum_subtotal_cents', 'minimum_margin_bps', 'maximum_discount_cents', 'global_limit', 'customer_limit'] as $key) {
            if (isset($c[$key])) {
                $c[$key] = (int) $c[$key];
            }
        }
        foreach (['product_ids', 'segment_ids', 'weekdays'] as $key) {
            if (isset($c[$key])) {
                $c[$key] = array_map('intval', $c[$key]);
            }
        }
        foreach (['automatic', 'with_manual_discount'] as $key) {
            $c[$key] = (bool) $c[$key];
        }
        foreach (['starts_at', 'ends_at'] as $key) {
            if (! empty($data[$key])) {
                $data[$key] = \Illuminate\Support\Carbon::parse($data[$key], 'America/Mexico_City')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            }
        }

        // Persist only this explicitly supported schema, including no administrator-provided executable expressions.
        $allowed = ['title', 'description', 'internal_description', 'image', 'channels', 'product_ids', 'segment_ids', 'account_requirement', 'conditions', 'discount_type', 'discount_value', 'maximum_discount_cents', 'minimum_subtotal_cents', 'global_limit', 'customer_limit', 'minimum_margin_bps', 'stacking', 'automatic', 'with_manual_discount', 'code', 'placements', 'weekdays', 'hours'];
        $c = array_intersect_key($c, array_flip($allowed));
        $c = array_filter($c, fn ($v) => $v !== null);
        if (isset($c['conditions'])) {
            $c['conditions'] = app(CustomerSegmentEvaluator::class)->validate($c['conditions']);
        }
        if ($c['discount_type'] === 'percent' && $c['discount_value'] > 10000) {
            throw ValidationException::withMessages(['configuration.discount_value' => 'El porcentaje permitido es mayor que 0 y hasta 100%.']);
        }
        if (! $c['automatic'] && empty($c['code'])) {
            throw ValidationException::withMessages(['configuration.code' => 'Captura un código para el canje manual.']);
        }
        if (! empty($c['hours']) && $c['hours'][0] >= $c['hours'][1]) {
            throw ValidationException::withMessages(['configuration.hours' => 'La hora final debe ser posterior a la inicial (hora de México).']);
        }
        if (app(PromotionEligibilityService::class)->eligibleProducts($c['product_ids'])->count() !== count($c['product_ids'])) {
            throw ValidationException::withMessages(['configuration.product_ids' => 'Selecciona únicamente artículos activos revisados como no regulados. Los artículos sin clasificación o con revisión documental están excluidos.']);
        }

        return DB::transaction(function () use ($actor, $id, $data, $c) {
            $old = $id ? DB::table('promotions')->where('id', $id)->lockForUpdate()->firstOrFail() : null;
            abort_unless(($old?->version ?? 0) === $data['version'], 409, 'La promoción cambió. Recarga antes de guardar.');
            $version = ($old?->version ?? 0) + 1;
            $values = ['name' => $data['name'], 'publication_state' => $data['publication_state'], 'starts_at' => $data['starts_at'] ?? null, 'ends_at' => $data['ends_at'] ?? null, 'priority' => $data['priority'], 'configuration' => json_encode($c, JSON_THROW_ON_ERROR), 'version' => $version, 'updated_by' => $actor->id, 'updated_at' => now()];
            if ($old) {
                DB::table('promotions')->where('id', $id)->update($values);
            } else {
                $id = DB::table('promotions')->insertGetId($values + ['created_at' => now()]);
            }
            DB::table('promotion_versions')->insert(['promotion_id' => $id, 'version' => $version, 'snapshot' => json_encode($values, JSON_THROW_ON_ERROR), 'actor_id' => $actor->id, 'created_at' => now()]);
            app(AuditService::class)->record($actor->id, 'promotion_saved', 'promotion', $id, ['version' => $version, 'publication_state' => $data['publication_state']]);
            app(PromotionEligibilityService::class)->forget();
            DB::afterCommit(fn () => app(PromotionEligibilityService::class)->forget());

            return DB::table('promotions')->find($id);
        });
    }

    public function state(object $p): string
    {
        if ($p->publication_state === 'draft') {
            return 'Borrador';
        }if ($p->publication_state === 'paused') {
            return 'Pausada';
        }
        if ($p->ends_at && now()->gte($p->ends_at)) {
            return 'Vencida';
        }if ($p->starts_at && now()->lt($p->starts_at)) {
            return 'Programada';
        }

        return 'Activa';
    }
}
