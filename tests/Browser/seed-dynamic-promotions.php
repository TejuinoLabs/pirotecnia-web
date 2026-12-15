<?php

// This includes the existing seed's strict new-file SQLite guard. Never use production data.
require __DIR__.'/seed-pos-improvements.php';
$user = App\Models\User::findOrFail(1);
$p = App\Models\Product::orderBy('id')->firstOrFail();
$p->forceFill(['name' => 'Accesorio decorativo de prueba', 'requires_document_review' => false, 'purchase_cost' => '1.00'])->save();
Illuminate\Support\Facades\DB::table('product_presentations')->where('inventory_product_id', $p->id)->update(['cost' => '1.00']);
Illuminate\Support\Facades\DB::table('promotion_items')->insert(['product_id' => $p->id, 'classification' => 'nonregulated_merchandise', 'reason' => 'Accesorio sintético revisado para pruebas', 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
app(App\Services\Promotions\PromotionRedemptionService::class)->rebuild();
app(App\Services\Promotions\PromotionConfiguration::class)->save($user, ['name' => 'Bienvenida en decoración', 'version' => 0, 'publication_state' => 'active', 'priority' => 10, 'configuration' => ['title' => 'Decora tu celebración y ahorra 10%', 'description' => 'Beneficio disponible en accesorios decorativos seleccionados. El descuento se verifica antes de confirmar tu pedido.', 'channels' => ['online', 'pos'], 'product_ids' => [$p->id], 'account_requirement' => 'any', 'conditions' => ['operator' => 'AND', 'rules' => [['field' => 'completed_eligible_online_purchases', 'operator' => 'eq', 'value' => 0]]], 'customer_limit' => 1, 'discount_type' => 'percent', 'discount_value' => 1000, 'minimum_subtotal_cents' => 0, 'minimum_margin_bps' => 1500, 'stacking' => 'exclusive', 'automatic' => true, 'with_manual_discount' => false, 'placements' => ['section', 'cart', 'product', 'account']]]);
echo "Promociones sintéticas listas.\n";
