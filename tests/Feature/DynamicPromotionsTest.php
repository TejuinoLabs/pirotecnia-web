<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\Promotions\CustomerIdentityResolver;
use App\Services\Promotions\CustomerSegmentEvaluator;
use App\Services\Promotions\PromotionConfiguration;
use App\Services\Promotions\PromotionEligibilityService;
use App\Services\Promotions\PromotionRedemptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DynamicPromotionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3125550001']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $this->product = new Product;
        $this->product->forceFill(['description' => 'Accesorio de prueba', 'name' => 'Decoración de prueba', 'sku' => '0000000001', 'product_role_id' => 1, 'unit' => 'pz', 'active' => true, 'is_sellable' => true, 'requires_document_review' => false, 'purchase_cost' => '1.00', 'sale_price' => '10.00'])->save();
        DB::table('promotion_items')->insert(['product_id' => $this->product->id, 'classification' => 'nonregulated_merchandise', 'reason' => 'Revisión de accesorio no regulado', 'reviewed_by' => $this->admin->id, 'reviewed_at' => now()]);
        DB::table('promotion_runtime')->insert(['key' => 'history_ready', 'value' => '1']);
        Cache::forget('promotions.active.v1');
    }

    private function configuration(array $changes = []): array
    {
        return ['name' => 'Bienvenida', 'version' => 0, 'publication_state' => 'active', 'priority' => 1, 'configuration' => array_replace(['title' => 'Tu primer beneficio', 'description' => 'Decoración elegible', 'channels' => ['online', 'pos'], 'product_ids' => [$this->product->id], 'account_requirement' => 'any', 'discount_type' => 'percent', 'discount_value' => 1000, 'minimum_subtotal_cents' => 0, 'minimum_margin_bps' => 0, 'stacking' => 'exclusive', 'automatic' => true, 'with_manual_discount' => false, 'placements' => ['section', 'cart']], $changes)];
    }

    private function promotion(array $changes = []): object
    {
        return app(PromotionConfiguration::class)->save($this->admin, $this->configuration($changes));
    }

    private function lines(int $gross = 1000, int $cost = 100): array
    {
        return [['product_id' => $this->product->id, 'gross_cents' => $gross, 'cost_cents' => $cost]];
    }

    public function test_admin_can_create_an_automatic_promotion_exclusively_for_point_of_sale(): void
    {
        $input = $this->configuration(['channels' => ['pos']]);
        $this->actingAs($this->admin)->post('/panel/promociones/guardar', $input)
            ->assertSessionHasNoErrors()->assertRedirect();

        $promotion = DB::table('promotions')->sole();
        $this->assertSame(['pos'], json_decode($promotion->configuration, true)['channels']);
        $engine = app(PromotionEligibilityService::class);
        $this->assertSame(100, $engine->evaluate($this->lines(), null, 'pos')['discount_cents']);
        $online = $engine->evaluate($this->lines(), null, 'online');
        $this->assertSame(0, $online['discount_cents']);
        $this->assertSame([], $online['promotions']);
        $this->assertSame('No aplica a este canal.', $online['explanations'][0]['reason']);
    }

    public function test_point_of_sale_only_code_is_rejected_by_the_public_catalog_even_when_channel_is_spoofed(): void
    {
        $this->promotion(['channels' => ['pos'], 'automatic' => false, 'code' => 'SOLOCAJA']);
        $catalog = app(\App\Services\PublicCatalog\PublicCatalogService::class);
        $catalog->approveProduct($this->admin, $this->product->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Accesorio sintético revisado']);
        $presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($this->product);
        $type = DB::table('client_types')->insertGetId(['name' => 'Público', 'description' => 'Prueba']);
        $list = DB::table('price_lists')->insertGetId(['name' => 'Precios de prueba', 'description' => 'Prueba', 'currency' => 'MXN', 'is_active' => true, 'default_markup_percent' => 0]);
        DB::table('client_types')->where('id', $type)->update(['price_list_id' => $list]);
        DB::table('price_list_items')->insert(['price_list_id' => $list, 'product_presentetion_id' => $presentation, 'client_type_id' => $type, 'currency' => 'MXN', 'price' => 1000]);

        $engine = app(PromotionEligibilityService::class);
        $this->assertSame(0, $engine->evaluate($this->lines(), null, 'pos')['discount_cents']);
        $this->assertSame(100, $engine->evaluate($this->lines(), null, 'pos', 'SOLOCAJA')['discount_cents']);
        $this->postJson('/promociones/estimar', [
            'items' => [['presentation_id' => $presentation, 'quantity' => 1]],
            'code' => 'SOLOCAJA',
            'channel' => 'pos',
        ])->assertOk()->assertJsonPath('discount_cents', 0)
            ->assertJsonPath('benefits', [])->assertJsonPath('code_feedback.status', 'rejected');
        $this->assertDatabaseCount('promotion_redemptions', 0);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_nested_typed_rules_explain_results_and_reject_expressions(): void
    {
        $s = app(CustomerSegmentEvaluator::class);
        $rule = ['operator' => 'AND', 'rules' => [['field' => 'completed_eligible_purchases', 'operator' => 'eq', 'value' => 0], ['operator' => 'OR', 'rules' => [['field' => 'account_status', 'operator' => 'eq', 'value' => 'guest'], ['field' => 'groups', 'operator' => 'contains', 'value' => 'leales']]]]];
        $valid = $s->validate($rule);
        $result = $s->evaluate($valid, fn ($f, $d) => ['completed_eligible_purchases' => 0, 'account_status' => 'guest', 'groups' => []][$f]);
        $this->assertTrue($result['passed']);
        $this->assertCount(2, $result['children']);
        $this->expectException(ValidationException::class);
        $s->validate(['field' => 'DROP TABLE clients', 'operator' => 'eq', 'value' => 0]);
    }

    public function test_unknown_identity_does_not_prove_first_purchase_and_verified_guest_is_eligible(): void
    {
        $this->promotion(['conditions' => ['field' => 'completed_eligible_purchases', 'operator' => 'eq', 'value' => 0], 'customer_limit' => 1]);
        $engine = app(PromotionEligibilityService::class);
        $this->assertSame(0, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
        $identity = app(CustomerIdentityResolver::class)->verifiedEmail('guest@example.test');
        $this->assertNotNull($identity);
        $this->assertSame(100, $engine->evaluate($this->lines(), $identity, 'online')['discount_cents']);
        $this->assertSame($identity->id, app(CustomerIdentityResolver::class)->verifiedEmail(' GUEST@example.test ')->id);
    }

    public function test_first_online_is_distinct_from_first_across_all_channels_and_periods(): void
    {
        $identity = app(CustomerIdentityResolver::class)->verifiedEmail('returning@example.test');
        $facts = app(CustomerIdentityResolver::class)->facts($identity);
        $this->assertSame(0, $facts('completed_eligible_purchases'));
        // A real completed sale is the only source of purchase facts.
        $sale = DB::table('sales')->insertGetId(['client_name' => 'Prueba', 'client_email' => '', 'client_phone' => '', 'client_id' => null, 'client_type_id' => null, 'date' => now()->subDays(40)->toDateString(), 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('operational_sale_items')->insert(['sale_id' => $sale, 'product_id' => $this->product->id, 'product_name' => 'Decoración', 'unit' => 'pz', 'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10, 'created_at' => now(), 'updated_at' => now()]);
        app(PromotionRedemptionService::class)->purchase($sale, 'pos', $identity);
        $facts = app(CustomerIdentityResolver::class)->facts($identity);
        $this->assertSame(1, $facts('completed_eligible_purchases'));
        $this->assertSame(0, $facts('completed_eligible_online_purchases'));
        $this->assertSame(0, $facts('completed_eligible_purchases', 30));
        DB::table('sales')->where('id', $sale)->update(['status' => 'cancelled']);
        app(PromotionRedemptionService::class)->purchase($sale);
        $this->assertSame(0, (app(CustomerIdentityResolver::class)->facts($identity))('completed_eligible_purchases'));
    }

    public function test_products_unknown_regulated_or_requiring_documents_are_excluded(): void
    {
        $this->promotion();
        $engine = app(PromotionEligibilityService::class);
        $this->assertSame(100, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
        foreach (['unknown', 'regulated'] as $classification) {
            DB::table('promotion_items')->where('product_id', $this->product->id)->update(['classification' => $classification]);
            $this->assertSame(0, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
        }
        DB::table('promotion_items')->where('product_id', $this->product->id)->update(['classification' => 'nonregulated_merchandise']);
        $this->product->forceFill(['requires_document_review' => true])->save();
        $this->assertSame(0, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
    }

    public function test_scheduling_expiration_stacking_codes_and_margin_are_authoritative(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $p = $this->promotion(['stacking' => 'stack']);
        $this->promotion(['stacking' => 'stack']);
        $engine = app(PromotionEligibilityService::class);
        $this->assertSame(190, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
        DB::table('promotions')->where('id', $p->id)->update(['ends_at' => now()->subSecond()]);
        $engine->forget();
        $this->assertSame(100, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
        DB::table('promotions')->update(['starts_at' => now()->addDay()]);
        $engine->forget();
        $this->assertSame(0, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
        $this->promotion(['automatic' => false, 'code' => 'DECORA', 'minimum_margin_bps' => 1000]);
        $this->assertSame(0, $engine->evaluate($this->lines(), null, 'online', 'INVALIDO')['discount_cents']);
        $this->assertSame(100, $engine->evaluate($this->lines(), null, 'online', 'DECORA')['discount_cents']);
        $this->assertSame(0, $engine->evaluate($this->lines(cost: 950), null, 'online', 'DECORA')['discount_cents']);
    }

    public function test_editing_an_automatic_promotion_to_code_only_requires_the_saved_code(): void
    {
        $promotion = $this->promotion();
        $engine = app(PromotionEligibilityService::class);
        $this->assertSame(100, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
        $input = $this->configuration(['automatic' => '0', 'code' => 'BIENVENIDA10']);
        $input['id'] = $promotion->id;
        $input['version'] = $promotion->version;
        $this->actingAs($this->admin)->post('/panel/promociones/guardar', $input)->assertSessionHasNoErrors()->assertRedirect('/panel/promociones?edit='.$promotion->id);
        $saved = json_decode(DB::table('promotions')->find($promotion->id)->configuration, true);
        $this->assertFalse($saved['automatic']);
        $this->assertSame('BIENVENIDA10', $saved['code']);
        $this->assertSame(0, $engine->evaluate($this->lines(), null, 'online')['discount_cents']);
        $this->assertSame(0, $engine->evaluate($this->lines(), null, 'online', '')['discount_cents']);
        $this->assertSame(0, $engine->evaluate($this->lines(), null, 'online', 'OTRO')['discount_cents']);
        $this->assertSame(100, $engine->evaluate($this->lines(), null, 'online', 'BIENVENIDA10')['discount_cents']);
        $this->get('/panel/promociones?edit='.$promotion->id)->assertOk()->assertSee('Solo mediante código')->assertSee('data-saved-application="0"', false);
    }

    public function test_missing_code_does_not_silently_replace_the_saved_automatic_mode(): void
    {
        $promotion = $this->promotion();
        $input = $this->configuration(['automatic' => '0', 'code' => '']);
        $input['id'] = $promotion->id;
        $input['version'] = $promotion->version;
        $this->actingAs($this->admin)->from('/panel/promociones?edit='.$promotion->id)->post('/panel/promociones/guardar', $input)->assertSessionHasErrors('configuration.code')->assertRedirect('/panel/promociones?edit='.$promotion->id);
        $this->assertTrue(json_decode(DB::table('promotions')->find($promotion->id)->configuration, true)['automatic']);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'version' => $promotion->version]);
        $this->get('/panel/promociones?edit='.$promotion->id)->assertOk()->assertSee('Código obligatorio')->assertSee('data-saved-application="1"', false);
    }

    public function test_discount_allocation_preserves_cents_and_stacking_between_lines(): void
    {
        $this->promotion(['stacking' => 'stack']);
        $this->promotion(['stacking' => 'stack']);
        $lines = array_map(fn ($amount) => ['product_id' => $this->product->id, 'gross_cents' => $amount, 'cost_cents' => 1], [101, 102, 103]);
        $result = app(PromotionEligibilityService::class)->evaluate($lines, null, 'online');
        $this->assertSame(57, $result['discount_cents']);
        $this->assertSame([10, 10, 10], $result['promotions'][0]['lines']);
        $this->assertSame([9, 9, 9], $result['promotions'][1]['lines']);
        $this->assertSame([19, 19, 19], $result['lines']);
        $this->assertSame(array_sum($result['lines']), $result['discount_cents']);
    }

    public function test_eloquent_segments_are_loaded_and_explained_without_changing_the_response_contract(): void
    {
        $segmentId = DB::table('promotion_segments')->insertGetId([
            'name' => 'Invitados',
            'conditions' => json_encode(['operator' => 'AND', 'rules' => [['field' => 'account_status', 'operator' => 'eq', 'value' => 'guest']]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->promotion(['segment_ids' => [$segmentId]]);
        $identity = app(CustomerIdentityResolver::class)->verifiedEmail('segment-refactor@example.test');
        $engine = app(PromotionEligibilityService::class);
        $this->assertInstanceOf(\App\Models\Promotion::class, $engine->active()->first());
        $this->assertIsString($engine->active()->first()->configuration);
        $eligibleResult = $engine->evaluate($this->lines(), $identity, 'online');
        $this->assertSame(100, $eligibleResult['discount_cents']);
        $this->assertTrue($eligibleResult['explanations'][0]['conditions']['passed']);
        $this->assertSame('Segmentos y condiciones', $eligibleResult['explanations'][0]['conditions']['label']);
        DB::table('promotion_segments')->where('id', $segmentId)->update(['conditions' => json_encode(['operator' => 'AND', 'rules' => [['field' => 'account_status', 'operator' => 'eq', 'value' => 'registered']]])]);
        $ineligibleResult = $engine->evaluate($this->lines(), $identity, 'online');
        $this->assertSame(0, $ineligibleResult['discount_cents']);
        $this->assertSame('No pertenece al segmento.', $ineligibleResult['explanations'][0]['reason']);
        $this->assertFalse($ineligibleResult['explanations'][0]['conditions']['passed']);
    }

    public function test_code_feedback_does_not_confuse_an_automatic_discount_with_a_valid_code(): void
    {
        $this->promotion(['stacking' => 'stack']);
        $this->promotion(['stacking' => 'stack', 'automatic' => false, 'code' => 'DECORA']);
        $engine = app(PromotionEligibilityService::class);
        $invalidQuote = $engine->evaluate($this->lines(), null, 'pos', 'OTRO');
        $this->assertSame(100, $invalidQuote['discount_cents']);
        $this->assertSame('rejected', $engine->codeFeedback($invalidQuote, 'OTRO')['status']);
        $validQuote = $engine->evaluate($this->lines(), null, 'pos', 'decora');
        $this->assertSame(190, $validQuote['discount_cents']);
        $this->assertSame('applied', $engine->codeFeedback($validQuote, 'decora')['status']);
        $this->assertNull($engine->codeFeedback($validQuote, ''));
    }

    public function test_public_catalog_code_feedback_distinguishes_confirmed_codes_from_automatic_benefits(): void
    {
        $this->promotion(['automatic' => false, 'code' => 'DECORA10', 'stacking' => 'stack']);
        $catalog = app(\App\Services\PublicCatalog\PublicCatalogService::class);
        $catalog->approveProduct($this->admin, $this->product->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Accesorio sintético revisado']);
        $presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($this->product);
        $type = DB::table('client_types')->insertGetId(['name' => 'Público', 'description' => 'Prueba']);
        $list = DB::table('price_lists')->insertGetId(['name' => 'Precios de prueba', 'description' => 'Prueba', 'currency' => 'MXN', 'is_active' => true, 'default_markup_percent' => 0]);
        DB::table('client_types')->where('id', $type)->update(['price_list_id' => $list]);
        DB::table('price_list_items')->insert(['price_list_id' => $list, 'product_presentetion_id' => $presentation, 'client_type_id' => $type, 'currency' => 'MXN', 'price' => 1000]);
        $items = [['presentation_id' => $presentation, 'quantity' => 1]];
        $this->postJson('/promociones/estimar', ['items' => $items])->assertOk()->assertJsonPath('discount_cents', 0)->assertJsonPath('code_feedback', null);
        $this->postJson('/promociones/estimar', ['items' => $items, 'code' => 'OTRO'])->assertOk()->assertJsonPath('discount_cents', 0)->assertJsonPath('code_feedback.status', 'rejected');
        $this->postJson('/promociones/estimar', ['items' => $items, 'code' => ' decora10 '])->assertOk()->assertJsonPath('discount_cents', 100)->assertJsonPath('code_feedback.status', 'applied');
        $this->promotion(['stacking' => 'stack']);
        $this->postJson('/promociones/estimar', ['items' => $items, 'code' => 'OTRO'])->assertOk()->assertJsonPath('discount_cents', 100)->assertJsonPath('code_feedback.status', 'rejected')->assertJsonPath('code_feedback.message', 'El código no es válido o no cumple las condiciones de este carrito.');
        $this->postJson('/promociones/estimar', ['items' => $items, 'code' => ''])->assertOk()->assertJsonPath('discount_cents', 100)->assertJsonPath('code_feedback', null);
        foreach (['sales', 'inventory_movements', 'public_catalog_requests'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_duplicate_contacts_are_not_merged_or_exposed_to_guest(): void
    {
        $type = DB::table('client_types')->insertGetId(['description' => 'Tipo público', 'name' => 'Público', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['Ana', 'Otra Ana'] as $index => $name) {
            $id = DB::table('clients')->insertGetId(['name' => $name, 'email' => $index ? 'SAME@example.test' : 'same@example.test', 'phone' => '312555000'.$index, 'client_type_id' => $type, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            app(CustomerIdentityResolver::class)->syncContact(DB::table('clients')->find($id));
        }
        $this->assertNull(app(CustomerIdentityResolver::class)->verifiedEmail('same@example.test'));
        Queue::fake();
        $this->post('/promociones/codigo', ['email' => 'same@example.test'])->assertRedirect();
        $this->assertDatabaseCount('promotion_identities', 1);
        $this->get('/promociones')->assertOk()->assertDontSee('Otra Ana')->assertDontSee('same@example.test');
    }

    public function test_administration_permissions_versioning_duplication_publication_and_privacy(): void
    {
        $p = $this->promotion();
        $this->get('/panel/promociones')->assertRedirect('/login');
        $this->actingAs($this->admin)->get('/panel/promociones?edit='.$p->id)->assertOk()->assertSee('Editar promoción')->assertDontSee('data-promotion-simulator', false);
        $this->get('/panel/promociones?edit='.$p->id.'&duplicate=1')->assertOk()->assertSee('Bienvenida (copia)');
        $this->get('/promociones')->assertOk()->assertSee('Tu primer beneficio')->assertDontSee('minimum_margin_bps')->assertDontSee('purchase_cost');
        $data = $this->configuration();
        $data['version'] = 1;
        $data['publication_state'] = 'paused';
        app(PromotionConfiguration::class)->save($this->admin, $data, $p->id);
        $this->assertDatabaseCount('promotion_versions', 2);
        $this->get('/promociones')->assertOk()->assertDontSee('Tu primer beneficio');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(PromotionConfiguration::class)->save($this->admin, $data, $p->id);
    }

    public function test_guest_verification_is_purpose_bound_one_use_and_no_account_required(): void
    {
        Queue::fake();
        $this->post('/promociones/codigo', ['email' => 'guest@example.test'])->assertRedirect();
        $row = DB::table('website_verifications')->first();
        $payload = json_decode(Crypt::decryptString($row->delivery), true);
        $this->post('/promociones/verificar', ['code' => '000000'])->assertUnprocessable();
        $this->post('/promociones/verificar', ['code' => $payload['code']])->assertRedirect('/promociones');
        $this->get('/promociones')->assertOk()->assertSee('Tu correo está verificado');
        $this->assertDatabaseCount('users', 1);
        $this->assertNull(app(\App\Services\Website\WebsiteVerification::class)->consume($row->id, $payload['code'], 'promotion_identity'));
    }

    public function test_redemptions_are_idempotent_limited_and_cancellation_does_not_reissue_usage(): void
    {
        $this->promotion(['customer_limit' => 1, 'global_limit' => 2]);
        $identity = app(CustomerIdentityResolver::class)->verifiedEmail('use@example.test');
        $engine = app(PromotionEligibilityService::class);
        $sale = DB::table('sales')->insertGetId(['client_name' => 'Prueba', 'client_email' => '', 'client_phone' => '', 'client_id' => null, 'client_type_id' => null, 'status' => 'completed']);
        DB::transaction(function () use ($engine, $identity, $sale) {
            $result = $engine->evaluate($this->lines(), $identity, 'online', lock: true);
            app(PromotionRedemptionService::class)->confirm($sale, $result, $identity, 'online');
            app(PromotionRedemptionService::class)->confirm($sale, $result, $identity, 'online');
        });
        $this->assertDatabaseCount('promotion_redemptions', 1);
        $this->assertSame(0, $engine->evaluate($this->lines(), $identity, 'online')['discount_cents']);
        DB::table('sales')->where('id', $sale)->update(['status' => 'cancelled']);
        app(PromotionRedemptionService::class)->purchase($sale);
        $this->assertDatabaseHas('promotion_redemptions', ['sale_id' => $sale, 'status' => 'cancelled']);
        $this->assertSame(0, $engine->evaluate($this->lines(), $identity, 'online')['discount_cents']);
    }

    public function test_performance_queries_are_bounded_as_active_promotions_increase(): void
    {
        $engine = app(PromotionEligibilityService::class);
        $measure = function () use ($engine) {
            $times = [];
            $queries = [];
            for ($i = 0; $i < 30; $i++) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $start = hrtime(true);
                $engine->evaluate($this->lines(), null, 'online');
                $times[] = (hrtime(true) - $start) / 1e6;
                $queries[] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }sort($times);

            return ['samples' => 30, 'p50_ms' => $times[15], 'p95_ms' => $times[28], 'max_queries' => max($queries)];
        };
        $baseline = $measure();
        for ($i = 0; $i < 20; $i++) {
            $this->promotion(['stacking' => 'stack', 'discount_value' => 1]);
        }
        $configured = $measure();
        $this->assertLessThanOrEqual(5, $configured['max_queries']);
        file_put_contents('/private/tmp/psr-promotions-benchmark.json', json_encode(['fixture' => 'SQLite sintético, motor sin campañas frente a 20 campañas, sin I/O externo', 'baseline' => $baseline, 'configured' => $configured], JSON_PRETTY_PRINT));
    }

    public function test_registration_reuses_verified_guest_identity_and_purchase_history(): void
    {
        $identity = app(CustomerIdentityResolver::class)->verifiedEmail('same-guest@example.test');
        $user = User::factory()->create(['email' => 'same-guest@example.test', 'phone' => '3125550010', 'role_id' => 1]);
        $linked = app(CustomerIdentityResolver::class)->verifiedEmail($user->email);
        $this->assertSame($identity->id, $linked->id);
        $this->assertNotNull($linked->registered_at);
        $this->assertSame('registered', (app(CustomerIdentityResolver::class)->facts($linked))('account_status'));
        $this->assertDatabaseCount('promotion_identities', 1);
    }

    public function test_admin_form_accepts_natural_currency_units_and_keeps_publication_independent(): void
    {
        $data = $this->configuration();
        $data['conditions'] = '';
        $data['display_units'] = 1;
        $data['discount_display'] = '12.50';
        $data['minimum_display'] = '100.00';
        $data['maximum_display'] = '50.00';
        $data['margin_display'] = '15.00';
        $data['configuration']['hours'] = ['', ''];
        $this->actingAs($this->admin)->post('/panel/promociones/guardar', $data)->assertRedirect();
        $row = DB::table('promotions')->first();
        $c = json_decode($row->configuration, true);
        $this->assertSame(1250, $c['discount_value']);
        $this->assertSame(10000, $c['minimum_subtotal_cents']);
        $this->assertSame(1500, $c['minimum_margin_bps']);
    }

    public function test_two_previously_eligible_quotes_cannot_both_consume_a_single_use(): void
    {
        $this->promotion(['customer_limit' => 1]);
        $identity = app(CustomerIdentityResolver::class)->verifiedEmail('once@example.test');
        $engine = app(PromotionEligibilityService::class);
        $firstQuote = $engine->evaluate($this->lines(), $identity, 'online');
        $secondQuote = $engine->evaluate($this->lines(), $identity, 'online');
        $this->assertSame(100, $firstQuote['discount_cents']);
        $this->assertSame(100, $secondQuote['discount_cents']);
        $sale = DB::table('sales')->insertGetId(['client_name' => 'Prueba', 'client_email' => '', 'client_phone' => '', 'client_id' => null, 'client_type_id' => null, 'status' => 'completed']);
        DB::transaction(function () use ($engine, $identity, $sale) {
            $locked = $engine->evaluate($this->lines(), $identity, 'online', lock: true);
            app(PromotionRedemptionService::class)->confirm($sale, $locked, $identity, 'online');
        });
        DB::transaction(function () use ($engine, $identity) {
            $locked = $engine->evaluate($this->lines(), $identity, 'online', lock: true);
            $this->assertSame(0, $locked['discount_cents']);
            $this->assertSame('Ya utilizaste este beneficio.', $locked['explanations'][0]['reason']);
        });
        $this->assertDatabaseCount('promotion_redemptions', 1);
    }

    public function test_expiration_is_immediate_even_when_public_configuration_is_cached(): void
    {
        $this->freezeTime();
        $data = $this->configuration();
        $data['ends_at'] = now()->addSeconds(5)->setTimezone('America/Mexico_City')->toDateTimeString();
        app(PromotionConfiguration::class)->save($this->admin, $data);
        $engine = app(PromotionEligibilityService::class);
        $this->assertCount(1, $engine->publicOffers('section'));
        $this->travel(6)->seconds();
        $this->assertCount(0, $engine->publicOffers('section'));
    }

    public function test_verified_guest_history_and_usage_follow_the_existing_commercial_customer(): void
    {
        $this->promotion(['customer_limit' => 1]);
        $identity = app(CustomerIdentityResolver::class)->verifiedEmail('history@example.test');
        $engine = app(PromotionEligibilityService::class);
        $result = $engine->evaluate($this->lines(), $identity, 'online');
        $sale = DB::table('sales')->insertGetId(['client_name' => 'Invitado', 'client_email' => '', 'client_phone' => '', 'client_id' => null, 'client_type_id' => null, 'status' => 'completed', 'date' => now()->toDateString()]);
        DB::table('operational_sale_items')->insert(['sale_id' => $sale, 'product_id' => $this->product->id, 'product_name' => 'Decoración', 'unit' => 'pz', 'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10]);
        app(PromotionRedemptionService::class)->confirm($sale, $result, $identity, 'online');
        User::factory()->create(['email' => 'history@example.test', 'phone' => '3125550099', 'role_id' => 1]);
        $type = DB::table('client_types')->insertGetId(['name' => 'Público', 'description' => 'Tipo de prueba']);
        $id = DB::table('clients')->insertGetId(['name' => 'Cliente comercial', 'email' => 'history@example.test', 'phone' => '3125550099', 'client_type_id' => $type, 'active' => true, 'created_at' => now()]);
        app(CustomerIdentityResolver::class)->syncContact(DB::table('clients')->find($id));
        $resolved = app(CustomerIdentityResolver::class)->verifiedEmail('history@example.test');
        $this->assertSame($id, (int) $resolved->client_id);
        $posIdentity = app(CustomerIdentityResolver::class)->forClient($id);
        $facts = app(CustomerIdentityResolver::class)->facts($posIdentity);
        $this->assertSame(1, $facts('completed_eligible_purchases'));
        $this->assertSame(1, $facts('completed_eligible_online_purchases'));
        $this->assertSame('registered', $facts('account_status'));
        $this->assertSame(0, $engine->evaluate($this->lines(), $posIdentity, 'pos')['discount_cents']);
        $this->assertDatabaseHas('promotion_redemptions', ['sale_id' => $sale, 'client_id' => $id]);
    }

    public function test_segment_validation_capture_does_not_overwrite_promotion_form(): void
    {
        $promotion = $this->promotion();
        $conditions = json_encode(['operator' => 'AND', 'rules' => [['field' => 'completed_eligible_online_purchases', 'operator' => 'eq', 'value' => 0]]]);
        $html = $this->actingAs($this->admin)->withSession(['_old_input' => ['form_context' => 'segment', 'name' => 'Segmento capturado', 'conditions' => $conditions]])->get('/panel/promociones?edit='.$promotion->id)->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'value="Segmento capturado"'));
        $this->assertStringNotContainsString('data-promotion-editor', $html);
        $this->assertMatchesRegularExpression('/data-required="1"\s+data-initial="/', $html);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'name' => 'Bienvenida', 'version' => 1]);
    }

    public function test_promotion_workspace_renders_only_the_requested_task(): void
    {
        $promotion = $this->promotion();
        $this->actingAs($this->admin)->get('/panel/promociones')->assertOk()->assertSee('Promociones recientes')->assertDontSee('data-promotion-editor', false)->assertDontSee('data-promotion-simulator', false);
        $this->get('/panel/promociones?view=promociones')->assertOk()->assertSee('data-promotion-search', false)->assertDontSee('data-promotion-editor', false);
        $this->get('/panel/promociones?view=nueva')->assertOk()->assertSee('data-editor-panel="4"', false)->assertSee('configuration[product_ids][]', false)->assertDontSee('data-promotion-simulator', false);
        $this->get('/panel/promociones?view=simulador')->assertOk()->assertSee('data-promotion-simulator', false)->assertDontSee('data-promotion-editor', false);
        $this->get('/panel/promociones?view=auditoria&edit='.$promotion->id)->assertOk()->assertSee('Auditoría de configuración')->assertDontSee('data-promotion-editor', false);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'version' => 1]);
    }

    public function test_sale_price_is_discount_basis_when_cost_is_unknown_and_margin_is_disabled(): void
    {
        $this->promotion(['minimum_subtotal_cents' => 50000]);
        $lines = [['product_id' => $this->product->id, 'gross_cents' => 950000, 'cost_cents' => null]];
        $result = app(PromotionEligibilityService::class)->evaluate($lines, null, 'online');
        $this->assertSame(95000, $result['discount_cents']);
        $this->assertNull($result['promotions'][0]['cost_cents']);
        $this->assertFalse($result['promotions'][0]['margin_known']);
        $sale = DB::table('sales')->insertGetId(['client_name' => 'Prueba', 'client_email' => '', 'client_phone' => '', 'client_id' => null, 'client_type_id' => null, 'status' => 'completed']);
        app(PromotionRedemptionService::class)->confirm($sale, $result, null, 'online');
        $this->assertDatabaseHas('promotion_redemptions', ['sale_id' => $sale, 'discount_cents' => 95000, 'margin_known' => false]);
    }

    public function test_positive_margin_requires_cost_and_minimum_subtotal_has_a_specific_explanation(): void
    {
        $this->promotion(['minimum_subtotal_cents' => 50000, 'minimum_margin_bps' => 100]);
        $engine = app(PromotionEligibilityService::class);
        $r = $engine->evaluate([['product_id' => $this->product->id, 'gross_cents' => 950000, 'cost_cents' => null]], null, 'online');
        $this->assertSame(0, $r['discount_cents']);
        $this->assertStringContainsString('costo de adquisición', $r['explanations'][0]['reason']);
        $r = $engine->evaluate([['product_id' => $this->product->id, 'gross_cents' => 38000, 'cost_cents' => null]], null, 'online');
        $this->assertStringContainsString('$380.00', $r['explanations'][0]['reason']);
        $this->assertStringContainsString('$500.00', $r['explanations'][0]['reason']);
    }
}
