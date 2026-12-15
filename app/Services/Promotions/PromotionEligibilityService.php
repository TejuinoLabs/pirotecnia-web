<?php

namespace App\Services\Promotions;

use App\Models\Product;
use App\Services\Cashier\PosDiscountService;
use App\Services\Commercial\Fixed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PromotionEligibilityService
{
    public function active(bool $lock = false)
    {
        if (! app(CustomerIdentityResolver::class)->available()) {
            return collect();
        }
        $query = fn () => DB::table('promotions')->where('publication_state', 'active')->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->orderByDesc('priority')->orderBy('id');

        $rows = $lock ? $query()->lockForUpdate()->get() : Cache::remember('promotions.active.v1', 30, fn () => $query()->get());

        return $rows->filter(fn ($p) => (! $p->starts_at || now()->gte($p->starts_at)) && (! $p->ends_at || now()->lt($p->ends_at)))->values();
    }

    public function forget(): void
    {
        Cache::forget('promotions.active.v1');
    }

    public function eligibleProducts(array $ids)
    {
        return Product::query()->whereIn('products.id', $ids)->where('products.active', true)->where('products.is_sellable', true)->select('products.*')->get()->keyBy('id');
    }

    public function channel(?string $draftUuid): array
    {
        if (! $draftUuid || ! app(CustomerIdentityResolver::class)->available()) {
            return ['pos', null];
        }
        $r = DB::table('public_catalog_requests as r')->join('pos_drafts as d', 'd.id', '=', 'r.draft_id')->where('d.uuid', $draftUuid)->first(['r.promotion_identity_id']);

        return $r ? ['online', $r->promotion_identity_id ? DB::table('promotion_identities')->find($r->promotion_identity_id) : null] : ['pos', null];
    }

    /** Lines contain authoritative prices in cents; the caller never accepts submitted prices. */
    public function evaluate(array $lines, ?object $identity, string $channel, ?string $code = null, bool $lock = false, bool $manualDiscount = false, ?object $only = null): array
    {
        $empty = ['discount_cents' => 0, 'lines' => array_fill_keys(array_keys($lines), 0), 'promotions' => [], 'explanations' => []];
        if (! app(CustomerIdentityResolver::class)->available() || ! $lines) {
            return $empty;
        }
        $rows = $only ? collect([$only]) : $this->active($lock);
        if ($rows->isEmpty()) {
            return $empty;
        }
        $configs = $rows->mapWithKeys(fn ($row) => [$row->id => json_decode($row->configuration, true)]);
        $segments = DB::table('promotion_segments')->whereIn('id', $configs->flatMap(fn ($c) => $c['segment_ids'] ?? [])->unique())->get()->keyBy('id');
        $usageIds = $configs->filter(fn ($c) => isset($c['global_limit']) || isset($c['customer_limit']))->keys();
        $usageQuery = DB::table('promotion_redemptions')->whereIn('promotion_id', $usageIds);
        $globalUsage = $usageIds->isEmpty() ? collect() : (clone $usageQuery)->groupBy('promotion_id')->selectRaw('promotion_id,COUNT(*) as uses')->pluck('uses', 'promotion_id');
        $personalUsage = $identity && ! $usageIds->isEmpty() ? (clone $usageQuery)->where(function ($q) use ($identity) {
            $q->where('identity_id', $identity->id ?? 0);
            if ($identity->client_id) {
                $q->orWhere('client_id', $identity->client_id);
            }
        })->groupBy('promotion_id')->selectRaw('promotion_id,COUNT(*) as uses')->pluck('uses', 'promotion_id') : collect();
        $products = $this->eligibleProducts(array_column($lines, 'product_id'));
        $remaining = array_column($lines, 'gross_cents');
        $discount = $empty['lines'];
        $applied = [];
        $explanations = [];
        $facts = app(CustomerIdentityResolver::class)->facts($identity);
        foreach ($rows as $row) {
            $c = json_decode($row->configuration, true, flags: JSON_THROW_ON_ERROR);
            $reason = null;
            if (! $only && ($row->publication_state !== 'active' || ($row->starts_at && now()->lt($row->starts_at)) || ($row->ends_at && now()->gte($row->ends_at)))) {
                continue;
            }
            $when = now('America/Mexico_City');
            if (! in_array($channel, $c['channels'])) {
                $reason = 'No aplica a este canal.';
            } elseif ($manualDiscount && ! ($c['with_manual_discount'] ?? false)) {
                $reason = 'No se combina con descuentos manuales.';
            } elseif (! empty($c['weekdays']) && ! in_array((int) $when->dayOfWeekIso, $c['weekdays'], true)) {
                $reason = 'Fuera de los días configurados.';
            } elseif (! empty($c['hours']) && ($when->format('H:i') < $c['hours'][0] || $when->format('H:i') >= $c['hours'][1])) {
                $reason = 'Fuera del horario configurado.';
            } elseif (! ($c['automatic'] ?? true) && (! $code || ! hash_equals($c['code'] ?? '', mb_strtoupper(trim($code))))) {
                $reason = 'Requiere el código promocional correcto.';
            } elseif (($c['account_requirement'] ?? 'any') !== 'any' && $facts('account_status') !== $c['account_requirement']) {
                $reason = $identity ? 'No corresponde al tipo de cuenta.' : 'Verifica tu correo para confirmar este beneficio.';
            }
            $trace = isset($c['conditions']) ? app(CustomerSegmentEvaluator::class)->evaluate($c['conditions'], $facts) : ['passed' => true, 'label' => 'Oferta pública'];
            if (! $trace['passed']) {
                $reason ??= $identity ? 'No se cumplen las condiciones.' : 'Verifica tu correo para confirmar este beneficio.';
            }
            foreach ($c['segment_ids'] ?? [] as $segmentId) {
                $segment = $segments[$segmentId] ?? null;
                $segmentTrace = $segment ? app(CustomerSegmentEvaluator::class)->evaluate(json_decode($segment->conditions, true), $facts) : ['passed' => false, 'label' => 'Segmento no disponible'];
                $trace = ['passed' => $trace['passed'] && $segmentTrace['passed'], 'label' => 'Segmentos y condiciones', 'children' => [$trace, $segmentTrace]];
                if (! $segmentTrace['passed']) {
                    $reason ??= 'No pertenece al segmento.';
                }
            }
            if (isset($c['global_limit']) && ($globalUsage[$row->id] ?? 0) >= $c['global_limit']) {
                $reason = 'Se alcanzó el límite de usos.';
            }
            if (isset($c['customer_limit'])) {
                if (! $identity) {
                    $reason ??= 'Verifica tu correo para confirmar este beneficio.';
                } elseif (($personalUsage[$row->id] ?? 0) >= $c['customer_limit']) {
                    $reason = 'Ya utilizaste este beneficio.';
                }
            }
            $eligible = [];
            $costs = [];
            foreach ($lines as $i => $line) {
                $p = $products[$line['product_id']] ?? null;
                if (! $p || ! in_array((int) $p->id, $c['product_ids'], true) || $remaining[$i] <= 0) {
                    continue;
                }
                $cost = $line['cost_cents'] ?? null;
                $eligible[$i] = $remaining[$i];
                $costs[$i] = $cost;
            }
            $subtotal = array_sum($eligible);
            $minimumSubtotal = $c['minimum_subtotal_cents'] ?? 0;
            if (! $subtotal) {
                $reason ??= 'No hay artículos elegibles con precio de venta conocido.';
            } elseif ($subtotal < $minimumSubtotal) {
                $reason ??= 'El subtotal elegible es $'.Fixed::money($subtotal).'; se requieren al menos $'.Fixed::money($minimumSubtotal).'.';
            }
            $minimumMargin = $c['minimum_margin_bps'] ?? 0;
            $costKnown = ! in_array(null, $costs, true);
            if ($subtotal && $minimumMargin > 0 && ! $costKnown) {
                $reason ??= 'Falta registrar el costo de adquisición para validar el margen mínimo configurado.';
            }

            $amount = 0;
            $shares = [];
            if (! $reason) {
                $amount = $c['discount_type'] === 'percent' ? PosDiscountService::proportion($subtotal, $c['discount_value'], 10000) : min($subtotal, $c['discount_value']);
                $amount = min($amount, $c['maximum_discount_cents'] ?? $amount);
                $allocated = 0;
                foreach ($eligible as $i => $gross) {
                    $shares[$i] = PosDiscountService::proportion($amount, $gross, $subtotal);
                    $allocated += $shares[$i];
                }
                $rest = $amount - $allocated;
                foreach ($eligible as $i => $gross) {
                    if ($rest > 0 && $shares[$i] < $gross) {
                        $shares[$i]++;
                        $rest--;
                    }
                }
                foreach ($minimumMargin > 0 ? $shares : [] as $i => $share) {
                    $net = $eligible[$i] - $share;
                    $minimum = $c['minimum_margin_bps'] ?? 0;
                    if ($net < $costs[$i] || ($net && PosDiscountService::proportion($net, 10000 - $minimum, 10000) < $costs[$i])) {
                        $reason = 'El beneficio no cumple el margen mínimo.';
                        break;
                    }
                }
            }
            if ($applied && ($c['stacking'] ?? 'exclusive') === 'exclusive') {
                $reason ??= 'Otra promoción de mayor prioridad impide combinar este beneficio.';
            }
            $explanations[] = ['id' => $row->id, 'name' => $row->name, 'passed' => ! $reason, 'reason' => $reason ?? 'Beneficio disponible.', 'conditions' => $trace, 'eligible_subtotal_cents' => $subtotal, 'discount_cents' => $reason ? 0 : $amount];
            if ($reason || $amount === 0) {
                continue;
            }
            if ($applied && ($c['stacking'] ?? 'exclusive') === 'exclusive') {
                continue;
            }
            foreach ($shares as $i => $share) {
                $discount[$i] += $share;
                $remaining[$i] -= $share;
            }
            $applied[] = ['id' => (int) $row->id, 'version' => (int) $row->version, 'title' => $c['title'], 'discount_cents' => $amount, 'lines' => $shares, 'cost_cents' => $costKnown ? array_sum($costs) : null, 'margin_known' => $costKnown, 'eligible_subtotal_cents' => $subtotal, 'configuration' => $c, 'audience' => ['account_status' => $facts('account_status'), 'previous_eligible_purchases' => $facts('completed_eligible_purchases')]];
            if (($c['stacking'] ?? 'exclusive') === 'exclusive') {
                break;
            }
        }

        return ['discount_cents' => array_sum($discount), 'lines' => $discount, 'promotions' => $applied, 'explanations' => $explanations];
    }

    public function lines(array $items): array
    {
        $products = Product::whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        $presentations = DB::table('product_presentations')->whereIn('id', array_filter(array_column($items, 'presentation_id')))->get()->keyBy('id');

        return array_values(array_map(function ($line) use ($products, $presentations) {
            $p = $products[$line['product_id']] ?? null;
            $presentation = $presentations[$line['presentation_id'] ?? 0] ?? null;
            $cost = $presentation ? $presentation->cost : $p?->purchase_cost;

            return ['product_id' => (int) $line['product_id'], 'gross_cents' => max(0, Fixed::line(Fixed::parse((string) $line['quantity'], 3), Fixed::parse((string) ($line['unit_price'] ?? '0'))) - (int) ($line['manual_discount_cents'] ?? 0)), 'cost_cents' => $cost === null || Fixed::parse((string) $cost) <= 0 ? null : Fixed::line(Fixed::parse((string) $line['quantity'], 3), Fixed::parse((string) $cost))];
        }, $items));
    }

    /** Aggregate diagnostics only: no contact, customer identifier, supplied code or purchase history. */
    public function recordEvaluation(array $result, string $channel, string $stage): void
    {
        $rows = array_map(fn ($r) => ['promotion_id' => $r['id'], 'channel' => $channel, 'stage' => $stage, 'passed' => $r['passed'], 'reason' => $r['reason'], 'created_at' => now()], $result['explanations'] ?? []);
        if ($rows) {
            DB::table('promotion_evaluations')->insert($rows);
        }
    }

    public function requestCode(?string $uuid): ?string
    {
        if (! $uuid || ! app(CustomerIdentityResolver::class)->available()) {
            return null;
        }

        return DB::table('public_catalog_requests as r')->join('pos_drafts as d', 'd.id', '=', 'r.draft_id')->where('d.uuid', $uuid)->value('r.promotion_code');
    }

    public function refreshRequest(int $id, ?object $identity = null, ?string $code = null): void
    {
        if (! app(CustomerIdentityResolver::class)->available()) {
            return;
        }
        $row = DB::table('public_catalog_requests')->find($id);
        if (! $row) {
            return;
        }
        $identity ??= $row->promotion_identity_id ? DB::table('promotion_identities')->find($row->promotion_identity_id) : null;
        $result = $this->evaluate($this->lines(json_decode($row->items, true)), $identity, 'online', $code ?? $row->promotion_code);
        DB::table('public_catalog_requests')->where('id', $id)->update(['promotion_identity_id' => $identity?->id, 'promotion_code' => $code ?? $row->promotion_code, 'promotion_estimate' => json_encode($this->publicResult($result), JSON_THROW_ON_ERROR)]);
    }

    public function publicOffers(string $placement): array
    {
        $result = [];
        foreach ($this->active() as $p) {
            $c = json_decode($p->configuration, true);
            if (! in_array($placement, $c['placements'] ?? [], true) || $this->eligibleProducts($c['product_ids'])->count() !== count($c['product_ids'])) {
                continue;
            }
            $result[] = ['id' => $p->id, 'title' => $c['title'], 'description' => $c['description'] ?? '', 'image' => $c['image'] ?? null, 'personalized' => isset($c['conditions']) || ! empty($c['segment_ids']) || isset($c['customer_limit']) || ($c['account_requirement'] ?? 'any') !== 'any'];
        }

        return $result;
    }

    public function publicResult(array $result): array
    {
        return ['discount_cents' => $result['discount_cents'], 'benefits' => array_map(fn ($p) => ['title' => $p['title'], 'discount_cents' => $p['discount_cents']], $result['promotions'])];
    }
}
