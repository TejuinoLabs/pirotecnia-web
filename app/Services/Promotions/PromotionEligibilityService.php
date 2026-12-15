<?php

namespace App\Services\Promotions;

use App\Models\Product;
use App\Models\Promotion;
use App\Models\PromotionRedemption;
use App\Models\PromotionSegment;
use App\Services\Cashier\PosDiscountService;
use App\Services\Commercial\Fixed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PromotionEligibilityService
{
    public function active(bool $lock = false): Collection
    {
        if (! app(CustomerIdentityResolver::class)->available()) {
            return collect();
        }
        $activePromotionsQuery = fn () => Promotion::query()
            ->where('publication_state', 'active')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByDesc('priority')
            ->orderBy('id');
        $promotions = $lock
            ? $activePromotionsQuery()->lockForUpdate()->get()
            : Cache::remember('promotions.active.v1', 30, fn () => $activePromotionsQuery()->get());

        return $promotions->filter(fn ($promotion) => (! $promotion->starts_at || now()->gte($promotion->starts_at))
            && (! $promotion->ends_at || now()->lt($promotion->ends_at)))->values();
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

    /**
     * Evaluate authoritative cart amounts in cents, preserving the existing public arguments.
     * Passing $only evaluates that saved promotion for the authorized simulator.
     */
    public function evaluate(array $lines, ?object $identity, string $channel, ?string $code = null, bool $lock = false, bool $manualDiscount = false, ?object $only = null): array
    {
        $discountByLine = array_fill_keys(array_keys($lines), 0);
        $emptyResult = ['discount_cents' => 0, 'lines' => $discountByLine, 'promotions' => [], 'explanations' => []];
        $identityResolver = app(CustomerIdentityResolver::class);
        if (! $identityResolver->available() || ! $lines) {
            return $emptyResult;
        }

        $promotions = $only ? collect([$only]) : $this->active($lock);
        if ($promotions->isEmpty()) {
            return $emptyResult;
        }

        $configurationByPromotion = $promotions->mapWithKeys(fn ($promotion) => [
            $promotion->id => json_decode($promotion->configuration, true, flags: JSON_THROW_ON_ERROR),
        ]);
        $segmentIds = $configurationByPromotion->flatMap(fn ($configuration) => $configuration['segment_ids'] ?? [])->unique();
        $segmentsById = PromotionSegment::query()->whereIn('id', $segmentIds)->get()->keyBy('id');
        $limitedPromotionIds = $configurationByPromotion
            ->filter(fn ($configuration) => isset($configuration['global_limit']) || isset($configuration['customer_limit']))
            ->keys();
        $usageCounts = $this->loadUsageCounts($limitedPromotionIds, $identity);
        $eligibleProductsById = $this->eligibleProducts(array_column($lines, 'product_id'));
        $remainingAmountByLine = array_column($lines, 'gross_cents');
        $appliedPromotions = [];
        $explanations = [];
        $customerFacts = $identityResolver->facts($identity);

        foreach ($promotions as $promotion) {
            $configuration = $configurationByPromotion[$promotion->id];
            if (! $only && ($promotion->publication_state !== 'active'
                || ($promotion->starts_at && now()->lt($promotion->starts_at))
                || ($promotion->ends_at && now()->gte($promotion->ends_at)))) {
                continue;
            }

            $rejectionReason = $this->initialRejectionReason($configuration, $identity, $customerFacts, $channel, $code, $manualDiscount);
            $audienceEvaluation = $this->evaluateAudience($configuration, $segmentsById, $customerFacts, $identity !== null);
            $rejectionReason ??= $audienceEvaluation['rejection_reason'];

            // Preserve limit precedence and count cancelled uses, as the existing policy requires.
            if (isset($configuration['global_limit']) && ($usageCounts['global'][$promotion->id] ?? 0) >= $configuration['global_limit']) {
                $rejectionReason = 'Se alcanzó el límite de usos.';
            }
            if (isset($configuration['customer_limit'])) {
                if (! $identity) {
                    $rejectionReason ??= 'Verifica tu correo para confirmar este beneficio.';
                } elseif (($usageCounts['customer'][$promotion->id] ?? 0) >= $configuration['customer_limit']) {
                    $rejectionReason = 'Ya utilizaste este beneficio.';
                }
            }

            $eligibleAmountByLine = [];
            $acquisitionCostByLine = [];
            foreach ($lines as $lineIndex => $cartLine) {
                $product = $eligibleProductsById[$cartLine['product_id']] ?? null;
                if (! $product || $remainingAmountByLine[$lineIndex] <= 0) {
                    continue;
                }
                $eligibleAmountByLine[$lineIndex] = $remainingAmountByLine[$lineIndex];
                $acquisitionCostByLine[$lineIndex] = $cartLine['cost_cents'] ?? null;
            }

            $eligibleSubtotalCents = array_sum($eligibleAmountByLine);
            $minimumSubtotalCents = $configuration['minimum_subtotal_cents'] ?? 0;
            if (! $eligibleSubtotalCents) {
                $rejectionReason ??= 'No hay artículos elegibles con precio de venta conocido.';
            } elseif ($eligibleSubtotalCents < $minimumSubtotalCents) {
                $rejectionReason ??= 'El subtotal elegible es $'.Fixed::money($eligibleSubtotalCents).'; se requieren al menos $'.Fixed::money($minimumSubtotalCents).'.';
            }

            $minimumMarginBasisPoints = $configuration['minimum_margin_bps'] ?? 0;
            $allCostsKnown = ! in_array(null, $acquisitionCostByLine, true);
            if ($eligibleSubtotalCents && $minimumMarginBasisPoints > 0 && ! $allCostsKnown) {
                $rejectionReason ??= 'Falta registrar el costo de adquisición para validar el margen mínimo configurado.';
            }

            $promotionDiscountCents = 0;
            $promotionDiscountByLine = [];
            if (! $rejectionReason) {
                $promotionDiscountCents = $configuration['discount_type'] === 'percent'
                    ? PosDiscountService::proportion($eligibleSubtotalCents, $configuration['discount_value'], 10000)
                    : min($eligibleSubtotalCents, $configuration['discount_value']);
                $promotionDiscountCents = min($promotionDiscountCents, $configuration['maximum_discount_cents'] ?? $promotionDiscountCents);
                $promotionDiscountByLine = $this->allocateDiscount($eligibleAmountByLine, $eligibleSubtotalCents, $promotionDiscountCents);
                if ($minimumMarginBasisPoints > 0 && ! $this->meetsMinimumMargin($eligibleAmountByLine, $promotionDiscountByLine, $acquisitionCostByLine, $minimumMarginBasisPoints)) {
                    $rejectionReason = 'El beneficio no cumple el margen mínimo.';
                }
            }

            $isExclusive = ($configuration['stacking'] ?? 'exclusive') === 'exclusive';
            if ($appliedPromotions && $isExclusive) {
                $rejectionReason ??= 'Otra promoción de mayor prioridad impide combinar este beneficio.';
            }
            $explanations[] = [
                'id' => $promotion->id,
                'name' => $promotion->name,
                'passed' => ! $rejectionReason,
                'reason' => $rejectionReason ?? 'Beneficio disponible.',
                'conditions' => $audienceEvaluation['trace'],
                'eligible_subtotal_cents' => $eligibleSubtotalCents,
                'discount_cents' => $rejectionReason ? 0 : $promotionDiscountCents,
            ];
            if ($rejectionReason || $promotionDiscountCents === 0) {
                continue;
            }

            foreach ($promotionDiscountByLine as $lineIndex => $lineDiscountCents) {
                $discountByLine[$lineIndex] += $lineDiscountCents;
                $remainingAmountByLine[$lineIndex] -= $lineDiscountCents;
            }
            $appliedPromotions[] = [
                'id' => (int) $promotion->id,
                'version' => (int) $promotion->version,
                'title' => $configuration['title'],
                'discount_cents' => $promotionDiscountCents,
                'lines' => $promotionDiscountByLine,
                'cost_cents' => $allCostsKnown ? array_sum($acquisitionCostByLine) : null,
                'margin_known' => $allCostsKnown,
                'eligible_subtotal_cents' => $eligibleSubtotalCents,
                'configuration' => $configuration,
                'audience' => [
                    'account_status' => $customerFacts('account_status'),
                    'previous_eligible_purchases' => $customerFacts('completed_eligible_purchases'),
                ],
            ];
            if ($isExclusive) {
                break;
            }
        }

        return ['discount_cents' => array_sum($discountByLine), 'lines' => $discountByLine, 'promotions' => $appliedPromotions, 'explanations' => $explanations];
    }

    /** Load all usage totals in batches, avoiding queries inside the promotion loop. */
    private function loadUsageCounts(Collection $promotionIds, ?object $identity): array
    {
        if ($promotionIds->isEmpty()) {
            return ['global' => collect(), 'customer' => collect()];
        }
        $redemptions = PromotionRedemption::query()->whereIn('promotion_id', $promotionIds);
        $globalUsage = (clone $redemptions)->groupBy('promotion_id')->selectRaw('promotion_id, COUNT(*) as uses')->pluck('uses', 'promotion_id');
        $customerUsage = $identity
            ? (clone $redemptions)->where(function ($query) use ($identity) {
                $query->where('identity_id', $identity->id ?? 0);
                if ($identity->client_id) {
                    $query->orWhere('client_id', $identity->client_id);
                }
            })->groupBy('promotion_id')->selectRaw('promotion_id, COUNT(*) as uses')->pluck('uses', 'promotion_id')
            : collect();

        return ['global' => $globalUsage, 'customer' => $customerUsage];
    }

    private function initialRejectionReason(array $configuration, ?object $identity, callable $customerFacts, string $channel, ?string $code, bool $manualDiscount): ?string
    {
        $mexicoTime = now('America/Mexico_City');
        if (! in_array($channel, $configuration['channels'])) {
            return 'No aplica a este canal.';
        }
        if ($manualDiscount && ! ($configuration['with_manual_discount'] ?? false)) {
            return 'No se combina con descuentos manuales.';
        }
        if (! empty($configuration['weekdays']) && ! in_array((int) $mexicoTime->dayOfWeekIso, $configuration['weekdays'], true)) {
            return 'Fuera de los días configurados.';
        }
        if (! empty($configuration['hours']) && ($mexicoTime->format('H:i') < $configuration['hours'][0] || $mexicoTime->format('H:i') >= $configuration['hours'][1])) {
            return 'Fuera del horario configurado.';
        }
        if (! ($configuration['automatic'] ?? true) && (! $code || ! hash_equals($configuration['code'] ?? '', mb_strtoupper(trim($code))))) {
            return 'Requiere el código promocional correcto.';
        }
        if (($configuration['account_requirement'] ?? 'any') !== 'any' && $customerFacts('account_status') !== $configuration['account_requirement']) {
            return $identity ? 'No corresponde al tipo de cuenta.' : 'Verifica tu correo para confirmar este beneficio.';
        }

        return null;
    }

    private function evaluateAudience(array $configuration, Collection $segmentsById, callable $customerFacts, bool $hasIdentity): array
    {
        $segmentEvaluator = app(CustomerSegmentEvaluator::class);
        $trace = isset($configuration['conditions'])
            ? $segmentEvaluator->evaluate($configuration['conditions'], $customerFacts)
            : ['passed' => true, 'label' => 'Oferta pública'];
        $rejectionReason = $trace['passed'] ? null : ($hasIdentity ? 'No se cumplen las condiciones.' : 'Verifica tu correo para confirmar este beneficio.');
        foreach ($configuration['segment_ids'] ?? [] as $segmentId) {
            $segment = $segmentsById[$segmentId] ?? null;
            $segmentTrace = $segment
                ? $segmentEvaluator->evaluate(json_decode($segment->conditions, true), $customerFacts)
                : ['passed' => false, 'label' => 'Segmento no disponible'];
            $trace = ['passed' => $trace['passed'] && $segmentTrace['passed'], 'label' => 'Segmentos y condiciones', 'children' => [$trace, $segmentTrace]];
            if (! $segmentTrace['passed']) {
                $rejectionReason ??= 'No pertenece al segmento.';
            }
        }

        return ['trace' => $trace, 'rejection_reason' => $rejectionReason];
    }

    private function allocateDiscount(array $eligibleAmountByLine, int $subtotalCents, int $discountCents): array
    {
        $discountByLine = [];
        $allocatedCents = 0;
        foreach ($eligibleAmountByLine as $lineIndex => $lineAmountCents) {
            $discountByLine[$lineIndex] = PosDiscountService::proportion($discountCents, $lineAmountCents, $subtotalCents);
            $allocatedCents += $discountByLine[$lineIndex];
        }
        $unallocatedCents = $discountCents - $allocatedCents;
        foreach ($eligibleAmountByLine as $lineIndex => $lineAmountCents) {
            if ($unallocatedCents > 0 && $discountByLine[$lineIndex] < $lineAmountCents) {
                $discountByLine[$lineIndex]++;
                $unallocatedCents--;
            }
        }

        return $discountByLine;
    }

    private function meetsMinimumMargin(array $eligibleAmountByLine, array $discountByLine, array $costByLine, int $minimumMarginBasisPoints): bool
    {
        foreach ($discountByLine as $lineIndex => $discountCents) {
            $netAmountCents = $eligibleAmountByLine[$lineIndex] - $discountCents;
            if ($netAmountCents < $costByLine[$lineIndex]
                || ($netAmountCents && PosDiscountService::proportion($netAmountCents, 10000 - $minimumMarginBasisPoints, 10000) < $costByLine[$lineIndex])) {
                return false;
            }
        }

        return true;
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

    /** Feedback for the submitted code, independent of other automatic benefits. */
    public function codeFeedback(array $evaluation, ?string $code): ?array
    {
        $normalizedCode = mb_strtoupper(trim($code ?? ''));
        if ($normalizedCode === '') {
            return null;
        }
        $appliedIds = array_column($evaluation['promotions'], 'id');
        $explanationsById = collect($evaluation['explanations'] ?? [])->keyBy('id');
        $rejectionReason = null;
        foreach ($this->active() as $promotion) {
            $configuration = json_decode($promotion->configuration, true, flags: JSON_THROW_ON_ERROR);
            if (($configuration['automatic'] ?? true) || ! hash_equals($configuration['code'] ?? '', $normalizedCode)) {
                continue;
            }
            if (in_array((int) $promotion->id, $appliedIds, true)) {
                return ['status' => 'applied', 'message' => 'Código válido. Promoción aplicada.'];
            }
            $rejectionReason ??= $explanationsById[$promotion->id]['reason'] ?? null;
        }

        return ['status' => 'rejected', 'message' => $rejectionReason
            ? 'El código no se pudo aplicar: '.$rejectionReason
            : 'El código no es válido o no está disponible para esta venta.'];
    }

    public function publicResult(array $result): array
    {
        return ['discount_cents' => $result['discount_cents'], 'benefits' => array_map(fn ($p) => ['title' => $p['title'], 'discount_cents' => $p['discount_cents']], $result['promotions'])];
    }
}
