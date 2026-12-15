<?php

namespace App\Services\Promotions;

use Illuminate\Support\Facades\DB;

class PromotionRedemptionService
{
    /** Caller holds promotion locks and the existing sale transaction; sale/promotion is unique. */
    public function confirm(int $saleId, array $result, ?object $identity, string $channel): void
    {
        foreach ($result['promotions'] as $p) {
            DB::table('promotion_redemptions')->insertOrIgnore(['promotion_id' => $p['id'], 'version' => $p['version'], 'identity_id' => $identity->id ?? null, 'client_id' => $identity->client_id ?? null, 'sale_id' => $saleId, 'channel' => $channel, 'status' => 'confirmed', 'margin_known' => $p['margin_known'] ?? ($p['cost_cents'] !== null), 'estimated_margin_cents' => $p['cost_cents'] === null ? 0 : $p['eligible_subtotal_cents'] - $p['discount_cents'] - $p['cost_cents'], 'account_status' => $p['audience']['account_status'] ?? null, 'first_purchase' => isset($p['audience']['previous_eligible_purchases']) ? $p['audience']['previous_eligible_purchases'] === 0 : null, 'discount_cents' => $p['discount_cents'], 'snapshot' => json_encode($p, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->purchase($saleId, $channel, $identity);
    }

    public function purchase(int $saleId, ?string $channel = null, ?object $identity = null): void
    {
        if (! app(CustomerIdentityResolver::class)->available()) {
            return;
        }
        $sale = DB::table('sales')->find($saleId);
        if (! $sale) {
            return;
        }
        if ($sale->status !== 'completed') {
            DB::table('promotion_purchases')->where('sale_id', $saleId)->update(['status' => 'cancelled']);
            DB::table('promotion_redemptions')->where('sale_id', $saleId)->update(['status' => 'cancelled', 'updated_at' => now()]);

            return;
        }
        $lines = DB::table('operational_sale_items')->where('sale_id', $saleId)->get();
        $eligible = app(PromotionEligibilityService::class)->eligibleProducts($lines->pluck('product_id')->all());
        $total = $lines->whereIn('product_id', $eligible->keys())->sum(fn ($l) => \App\Services\Commercial\Fixed::parse((string) $l->subtotal));
        $previous = DB::table('promotion_purchases')->where('sale_id', $saleId)->first();
        if (! $total) {
            DB::table('promotion_purchases')->where('sale_id', $saleId)->delete();

            return;
        }
        DB::table('promotion_purchases')->updateOrInsert(['sale_id' => $saleId], ['identity_id' => $identity->id ?? $previous?->identity_id, 'client_id' => $sale->customer_id ?? $identity?->client_id, 'channel' => $channel ?? $previous?->channel ?? 'pos', 'status' => 'completed', 'eligible_cents' => $total, 'completed_at' => $sale->date ?? $sale->created_at]);
    }

    public function rebuild(): array
    {
        DB::table('promotion_runtime')->updateOrInsert(['key' => 'history_ready'], ['value' => '0', 'updated_at' => now()]);
        DB::table('promotion_runtime')->insertOrIgnore(['key' => 'history_generation', 'value' => '0']);
        $generation = DB::table('promotion_runtime')->where('key', 'history_generation')->value('value');
        $clients = 0;
        $sales = 0;
        DB::table('clients')->orderBy('id')->chunkById(250, function ($rows) use (&$clients) {
            foreach ($rows as $row) {
                app(CustomerIdentityResolver::class)->syncContact($row);
                $clients++;
            }
        });
        DB::table('sales')->orderBy('id')->chunkById(250, function ($rows) use (&$sales) {
            foreach ($rows as $row) {
                $online = DB::table('pos_drafts as d')->join('public_catalog_requests as r', 'r.draft_id', '=', 'd.id')->where('d.sale_id', $row->id)->exists();
                $this->purchase($row->id, $online ? 'online' : 'pos');
                $sales++;
            }
        });
        DB::transaction(function () use ($generation) {
            $current = DB::table('promotion_runtime')->where('key', 'history_generation')->lockForUpdate()->value('value');
            if ($current !== $generation) {
                throw new \RuntimeException('El catálogo cambió durante la actualización. El historial permanece pendiente; reintenta la actualización.');
            }
            DB::table('promotion_runtime')->updateOrInsert(['key' => 'history_ready'], ['value' => '1', 'updated_at' => now()]);
        });

        return compact('clients', 'sales');
    }
}
