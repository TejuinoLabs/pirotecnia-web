<?php

namespace Tests\Feature\Products;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Products\ProductLabelRenderer;
use App\Services\Products\ProductLabelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Tests\TestCase;

class ProductLabelPrintingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $base = '/api/products/admin-table/labels';

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000011']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 7, 'name' => 'Tipo real']);
        $this->actingAs($this->admin, 'api');
    }

    private function presentation(string $code = '00002', string $name = 'Cañón Bebé', array $values = []): int
    {
        $product = new Product;
        $product->forceFill(['product_role_id' => 7, 'description' => 'Prueba de etiquetas', 'name' => $name, 'sku' => 'ROOT-'.Str::random(8), 'unit' => 'pz'])->save();

        return DB::table('product_presentations')->insertGetId($values + ['product_id' => $product->id, 'inventory_product_id' => $product->id, 'sku' => 'REF-'.Str::random(8), 'barcode' => $code, 'name' => 'c/25', 'multiplier_to_base' => 25, 'equivalence_verified' => true, 'is_active' => true]);
    }

    private function payload(int $id, array $configuration = [], int $copies = 1): array
    {
        return ['items' => [['key' => 'presentation:'.$id, 'copies' => $copies]], 'configuration' => $configuration];
    }

    private function plan(int $id, array $configuration = [], int $copies = 1): array
    {
        return app(ProductLabelService::class)->plan($this->admin, $this->payload($id, $configuration, $copies));
    }

    public function test_qr_encodes_only_existing_sku_with_zeros_and_minimum_quiet_zone(): void
    {
        $id = $this->presentation('LEGACY', values: ['sku' => '0523480123']);
        $before = (array) DB::table('product_presentations')->find($id);
        $config = collect(app(\App\Services\Products\ProductLabelLayout::class)->presets())->firstWhere('id', 'qr-10')['configuration'];
        $plan = $this->plan($id, $config);
        $this->assertTrue($plan['printable']);
        $row = $plan['rows'][0];
        $this->assertSame('0523480123', $row['code']);
        $this->assertSame(1, $row['geometry']['version']);
        $this->assertSame('M', $row['geometry']['ecc']);
        $this->assertSame(29, $row['geometry']['width']);
        $this->assertSame(4, $row['geometry']['quiet_modules']);
        foreach ($row['geometry']['modules'] as $module) {
            $this->assertGreaterThanOrEqual(4, min($module['x'], $module['y']));
            $this->assertLessThanOrEqual(24, max($module['x'], $module['y']));
        }
        $draw = app(ProductLabelRenderer::class)->commands($plan, 0);
        $this->assertEmpty(array_filter($draw, fn ($command) => $command['kind'] === 'text'));
        $this->assertSame($before, (array) DB::table('product_presentations')->find($id));
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertStringStartsWith('%PDF-', app(ProductLabelRenderer::class)->pdf($plan));
    }

    public function test_both_formats_generate_separate_labels_for_the_same_sku_and_copies(): void
    {
        $id = $this->presentation('OLD-BARCODE', values: ['sku' => '0000000012']);
        $plan = $this->plan($id, ['format' => 'both', 'label_width' => 55, 'label_height' => 30], 3);
        $this->assertTrue($plan['printable']);
        $this->assertSame(6, $plan['layout']['total_labels']);
        $this->assertSame(['code128', 'qr'], array_column($plan['rows'], 'format'));
        $this->assertSame(['0000000012', '0000000012'], array_column($plan['rows'], 'code'));
        $this->assertSame('OLD-BARCODE', $this->plan($id)['rows'][0]['code']);
    }

    public function test_qr_size_combinations_dpi_and_text_are_validated_without_squeezing(): void
    {
        $id = $this->presentation('OLD', values: ['sku' => '0523480123']);
        $config = ['format' => 'qr', 'mode' => 'barcode', 'human_readable' => false, 'show_product' => false, 'show_presentation' => false, 'label_width' => 10, 'label_height' => 10, 'qr_size' => 10, 'dpi' => 203];
        $plan = $this->plan($id, $config);
        $this->assertTrue($plan['printable']);
        $this->assertLessThan(4, $plan['rows'][0]['dots_per_module']);
        $this->assertStringContainsString('puntos por módulo', $plan['issues'][0]['message']);
        $this->assertFalse($this->plan($id, array_replace($config, ['qr_size' => 11]))['printable']);
        $this->assertFalse($this->plan($id, array_replace($config, ['human_readable' => true]))['printable']);
        $this->postJson($this->base.'/pdf', $this->payload($id, array_replace($config, ['qr_size' => 11])))->assertUnprocessable();
        $this->postJson($this->base.'/preview', $this->payload($id, array_replace($config, ['dpi' => 72])))->assertUnprocessable()->assertJsonValidationErrors('dpi');
        $this->assertTrue($this->plan($id, array_replace($config, ['dpi' => 600]))['printable']);
    }

    public function test_qr_uses_sku_even_when_legacy_barcode_is_missing_or_different_and_rejects_collisions(): void
    {
        $id = $this->presentation('', 'SKU sin barras', ['sku' => '0000000000']);
        $this->getJson($this->base.'/search?q=SKU%20sin%20barras&format=qr')->assertOk()->assertJsonPath('products.0.presentations.0.selectable', true)->assertJsonPath('products.0.presentations.0.code', '0000000000');
        $this->presentation('0000000000', 'Otro propietario');
        $this->assertFalse($this->plan($id, ['format' => 'qr', 'label_height' => 30])['printable']);
        $this->assertStringContainsString('repetido', implode(' ', array_column($this->plan($id, ['format' => 'qr'])['issues'], 'message')));
    }

    public function test_qr_presets_persist_and_pdf_coordinates_match_preview_for_all_sizes(): void
    {
        $id = $this->presentation('OLD', values: ['sku' => '0523480123']);
        foreach ([10, 15, 20, 25, 30] as $size) {
            $preset = collect(app(\App\Services\Products\ProductLabelLayout::class)->presets())->firstWhere('id', 'qr-'.$size);
            $plan = $this->plan($id, $preset['configuration']);
            $this->assertTrue($plan['printable']);
            $this->assertSame((float) $size, $plan['configuration']['qr_size']);
            $first = collect(app(ProductLabelRenderer::class)->commands($plan, 0))->firstWhere('kind', 'qr')['rectangles'][0];
            $this->assertEqualsWithDelta($size / 29, $first['width'], .0000001);
            $this->assertSame($first['width'], $first['height']);
            $this->assertStringContainsString('width="215.9mm"', app(ProductLabelRenderer::class)->svg($plan, 0));
            $this->assertStringStartsWith('%PDF-', app(ProductLabelRenderer::class)->pdf($plan));
            $this->postJson($this->base.'/templates', ['name' => 'QR '.$size, 'configuration' => $preset['configuration']])->assertSuccessful()->assertJsonPath('template.configuration.format', 'qr')->assertJsonPath('template.configuration.qr_size', $size);
        }
    }

    public function test_leading_zeros_zero_value_and_all_stored_references_are_preserved(): void
    {
        foreach (['00002', '0'] as $code) {
            $id = $this->presentation($code);
            $before = DB::table('product_presentations')->where('id', $id)->first();
            $response = $this->postJson($this->base.'/preview', $this->payload($id))->assertOk()->assertJsonPath('printable', true)->assertJsonPath('rows.0.code', $code);
            $this->assertSame((array) $before, (array) DB::table('product_presentations')->where('id', $id)->first());
            $this->assertStringContainsString($code, $response->json('svg'));
        }
        $this->assertDatabaseCount('product_csv_variants', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_external_default_keeps_identification_outside_cutting_boundaries(): void
    {
        $plan = $this->plan($this->presentation());
        $this->assertSame('external', $plan['configuration']['mode']);
        $draw = collect(app(ProductLabelRenderer::class)->commands($plan, 0));
        $border = $draw->firstWhere('kind', 'border');
        $name = $draw->where('kind', 'text')->first();
        $this->assertLessThan($border['y'], $name['y']);
        $this->assertSame('Cañón Bebé · c/25', $name['text']);
        $this->assertGreaterThan($border['y'], $draw->firstWhere('kind', 'bar')['y']);
        $this->assertSame(40.0, (float) $border['width']);
        $this->assertSame(15.0, (float) $border['height']);
    }

    public function test_internal_and_barcode_only_modes_use_the_same_stored_code(): void
    {
        $id = $this->presentation();
        $internal = $this->plan($id, ['mode' => 'internal', 'label_height' => 25]);
        $draw = collect(app(ProductLabelRenderer::class)->commands($internal, 0));
        $this->assertGreaterThan($draw->firstWhere('kind', 'border')['y'], $draw->firstWhere('kind', 'text')['y']);
        $only = $this->plan($id, ['mode' => 'barcode']);
        $text = collect(app(ProductLabelRenderer::class)->commands($only, 0))->where('kind', 'text')->pluck('text')->all();
        $this->assertSame(['00002'], $text);
        $silent = $this->plan($id, ['mode' => 'barcode', 'human_readable' => false, 'cut_lines' => false]);
        $this->assertSame(['bar'], collect(app(ProductLabelRenderer::class)->commands($silent, 0))->pluck('kind')->unique()->values()->all());
        $this->assertSame('00002', DB::table('product_presentations')->where('id', $id)->value('barcode'));
    }

    public function test_copies_grid_and_page_boundaries_use_full_external_cell_dimensions(): void
    {
        $plan = $this->plan($this->presentation(), [], 100);
        $grid = $plan['layout'];
        $this->assertSame(4, $grid['columns']);
        $this->assertSame(100, $grid['total_labels']);
        $this->assertEquals((int) floor(($grid['available_height'] + 2) / ($grid['cell_height'] + 2)), $grid['rows']);
        $this->assertEquals((int) ceil(100 / $grid['labels_per_page']), $grid['pages']);
        foreach ($plan['cells'] as $cell) {
            $this->assertGreaterThanOrEqual(6, $cell['x']);
            $this->assertLessThanOrEqual($grid['paper_width'] - 6 + .00001, $cell['x'] + 40);
            $this->assertLessThanOrEqual($grid['paper_height'] - 6 + .00001, $cell['y'] + $grid['cell_height']);
        }
        $this->assertGreaterThan(0, $grid['unused_area_mm2']);
    }

    public function test_wide_or_short_labels_are_blocked_instead_of_squeezing_bars(): void
    {
        $id = $this->presentation('LONG-REFERENCE-12345');
        $plan = $this->plan($id, ['label_width' => 40, 'label_height' => 10]);
        $this->assertFalse($plan['printable']);
        $this->assertStringContainsString('Aumenta el ancho', implode(' ', array_column($plan['issues'], 'message')));
        $this->postJson($this->base.'/pdf', $this->payload($id, ['label_width' => 40, 'label_height' => 10]) + ['expected_fingerprint' => $plan['fingerprint']])->assertUnprocessable();
        $this->postJson($this->base.'/preview', $this->payload($id, ['module_mm' => .1]))->assertUnprocessable()->assertJsonValidationErrors('module_mm');
    }

    public function test_invalid_missing_or_duplicate_codes_never_generate_printable_output(): void
    {
        foreach (['lowercase', '<script>', ''] as $code) {
            $id = $this->presentation($code, 'Producto', ['sku' => $code === '' ? '' : 'UNIQUE-'.Str::random(4)]);
            $this->assertFalse($this->plan($id)['printable']);
        }
        $first = $this->presentation('01001');
        $this->presentation('01001');
        $plan = $this->plan($first);
        $this->assertFalse($plan['printable']);
        $this->assertStringContainsString('Código repetido', implode(' ', array_column($plan['issues'], 'message')));
    }

    public function test_fallback_uses_existing_reference_without_creating_a_presentation(): void
    {
        $product = new Product;
        $product->forceFill(['product_role_id' => 7, 'description' => 'Prueba', 'name' => 'Sin presentación', 'unit' => 'pz', 'sku' => '00009'])->save();
        $plan = app(ProductLabelService::class)->plan($this->admin, ['items' => [['key' => 'product:'.$product->id]], 'configuration' => ['copies' => 3]]);
        $this->assertSame('00009', $plan['rows'][0]['code']);
        $this->assertSame('reference', $plan['rows'][0]['code_source']);
        $this->assertSame(3, $plan['layout']['total_labels']);
        $this->assertDatabaseCount('product_presentations', 0);
    }

    public function test_explicit_selection_cannot_rebind_a_presentation_to_a_product(): void
    {
        $id = $this->presentation();
        $row = DB::table('product_presentations')->where('id', $id)->first();
        $this->postJson($this->base.'/preview', ['items' => [['key' => 'product:'.$row->product_id]], 'configuration' => []])->assertUnprocessable();
        $this->postJson($this->base.'/preview', ['items' => [['key' => 'presentation:999999']], 'configuration' => []])->assertUnprocessable();
        $this->postJson($this->base.'/preview', ['items' => [['key' => 'presentation:'.$id], ['key' => 'presentation:'.$id]], 'configuration' => []])->assertUnprocessable();
    }

    public function test_quiet_zones_and_module_sizes_are_retained_for_printing(): void
    {
        $plan = $this->plan($this->presentation());
        $row = $plan['rows'][0];
        $config = $plan['configuration'];
        $bars = $row['geometry']['bars'];
        $this->assertSame(10, $bars[0]['x']);
        $last = end($bars);
        $this->assertEquals(10, $row['geometry']['width'] - $last['x'] - $last['width']);
        $draw = collect(app(ProductLabelRenderer::class)->commands($plan, 0))->where('kind', 'bar');
        foreach ($draw as $bar) {
            $this->assertContains(round($bar['width'], 3), [.254, .762]);
        }
        $this->assertGreaterThanOrEqual(.25, $config['module_mm']);
    }

    public function test_utf8_names_render_and_damaged_text_is_reported_without_repair(): void
    {
        $id = $this->presentation();
        $plan = $this->plan($id);
        $this->assertStringContainsString('Cañón Bebé', app(ProductLabelRenderer::class)->svg($plan, 0));
        $root = DB::table('product_presentations')->where('id', $id)->value('product_id');
        Product::whereKey($root)->update(['name' => "Ca\u{FFFD}on Bebe"]);
        $this->postJson($this->base.'/preview', $this->payload($id))->assertOk()->assertJsonPath('printable', false)->assertJsonPath('issues.0.message', fn ($message) => str_contains($message, 'Nombre con texto dañado'));
        $this->assertSame("Ca\u{FFFD}on Bebe", Product::findOrFail($root)->name);
        $this->artisan('catalog:audit-text')->expectsOutputToContain('products #'.$root)->assertSuccessful();
    }

    public function test_templates_are_owned_versioned_persistent_and_revocable(): void
    {
        $payload = ['name' => 'Mis etiquetas', 'configuration' => ['label_width' => 55]];
        $saved = $this->postJson($this->base.'/templates', $payload)->assertOk()->json('template');
        $this->getJson($this->base.'/templates')->assertJsonPath('templates.0.id', $saved['id']);
        $this->putJson($this->base.'/templates/'.$saved['id'], $payload + ['revision' => 1])->assertOk()->assertJsonPath('template.revision', 2);
        $this->putJson($this->base.'/templates/'.$saved['id'], $payload + ['revision' => 1])->assertConflict();
        $other = User::factory()->create(['role_id' => $this->admin->role_id, 'phone' => '3120000022']);
        $this->actingAs($other, 'api');
        $this->getJson($this->base.'/templates')->assertJsonCount(0, 'templates');
        $this->putJson($this->base.'/templates/'.$saved['id'], $payload + ['revision' => 2])->assertNotFound();
        $this->deleteJson($this->base.'/templates/'.$saved['id'], ['revision' => 2])->assertNotFound();
        $this->actingAs($this->admin, 'api');
        $copy = $this->postJson($this->base.'/templates', ['name' => 'Copia', 'configuration' => $saved['configuration']])->assertOk()->json('template');
        $this->assertNotSame($saved['id'], $copy['id']);
        $this->deleteJson($this->base.'/templates/'.$saved['id'], ['revision' => 2])->assertNoContent();
        $this->assertDatabaseCount('product_label_templates', 1);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'products.manage']);
        $this->getJson($this->base.'/templates')->assertForbidden();
    }

    public function test_pdf_has_exact_dimensions_pages_and_only_selected_values(): void
    {
        $id = $this->presentation();
        $plan = $this->plan($id, ['paper' => 'a4', 'orientation' => 'landscape'], 120);
        $pdf = app(ProductLabelRenderer::class)->pdf($plan);
        $reader = new Fpdi;
        $this->assertSame($plan['layout']['pages'], $reader->setSourceFile(StreamReader::createByString($pdf)));
        $size = $reader->getTemplateSize($reader->importPage(1));
        $this->assertEqualsWithDelta(297, $size['width'], .01);
        $this->assertEqualsWithDelta(210, $size['height'], .01);
        $this->postJson($this->base.'/pdf', $this->payload($id, ['paper' => 'a4', 'orientation' => 'landscape'], 120) + ['expected_fingerprint' => $plan['fingerprint']])->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload('etiquetas.pdf');
        $this->postJson($this->base.'/print', $this->payload($id, ['paper' => 'a4', 'orientation' => 'landscape'], 120) + ['expected_fingerprint' => $plan['fingerprint']])->assertOk()->assertSee('label-sheet-page')->assertSee('297mm 210mm', false)->assertDontSee('shell-sidebar');
    }

    public function test_custom_paper_and_thermal_roll_keep_exact_size(): void
    {
        $id = $this->presentation();
        foreach ([[58, 25, 'roll'], [100, 70, 'custom']] as [$width,$height,$paper]) {
            $config = ['paper' => $paper, 'paper_width' => $width, 'paper_height' => $height, 'margin_top' => 0, 'margin_bottom' => 0, 'margin_left' => 4, 'margin_right' => 4, 'label_width' => 50, 'label_height' => 25, 'mode' => 'barcode'];
            $plan = $this->plan($id, $config, 3);
            $reader = new Fpdi;
            $this->assertSame($plan['layout']['pages'], $reader->setSourceFile(StreamReader::createByString(app(ProductLabelRenderer::class)->pdf($plan))));
            $size = $reader->getTemplateSize($reader->importPage(1));
            $this->assertEqualsWithDelta($width, $size['width'], .01);
            $this->assertEqualsWithDelta($height, $size['height'], .01);
        }
    }

    public function test_output_rechecks_preview_fingerprint_and_does_not_print_stale_codes(): void
    {
        $id = $this->presentation();
        $plan = $this->plan($id);
        DB::table('product_presentations')->where('id', $id)->update(['barcode' => '00003']);
        foreach (['pdf', 'print'] as $output) {
            $this->postJson($this->base.'/'.$output, $this->payload($id) + ['expected_fingerprint' => $plan['fingerprint']])->assertConflict();
        }
        $this->postJson($this->base.'/pdf', $this->payload($id))->assertUnprocessable();
    }

    public function test_search_uses_existing_family_alias_and_reference_search_without_recording_misses(): void
    {
        $id = $this->presentation();
        $root = DB::table('product_presentations')->where('id', $id)->value('product_id');
        DB::table('inventory_product_aliases')->insert(['product_id' => $root, 'alias' => 'Nombre conocido', 'normalized' => 'nombre conocido', 'kind' => 'alias', 'active' => true, 'created_by' => $this->admin->id]);
        $this->getJson($this->base.'/search?q=00002')->assertOk()->assertJsonPath('products.0.presentations.0.key', 'presentation:'.$id);
        $this->getJson($this->base.'/search?q=Nombre%20conocido')->assertOk()->assertJsonPath('products.0.id', $root);
        $this->getJson($this->base.'/search?q=Inexistente')->assertOk()->assertJsonCount(0, 'products');
        $this->assertDatabaseCount('product_search_misses', 0);
    }

    public function test_web_workspace_is_available_to_product_managers_and_revocation_blocks_every_output(): void
    {
        $role = Role::firstOrCreate(['name' => 'label_operator']);
        $operator = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000099']);
        DB::table('inventory_permissions')->insert(['user_id' => $operator->id, 'permission' => 'products.manage']);
        $this->actingAs($operator)->get('/settings/products/labels')->assertOk()->assertSee('data-bootstrap', false)->assertSee('csrf', false);
        $id = $this->presentation();
        $this->actingAs($operator, 'api');
        $this->postJson($this->base.'/preview', $this->payload($id))->assertOk();
        DB::table('user_permission_denials')->insert(['user_id' => $operator->id, 'permission' => 'products.manage']);
        foreach (['preview', 'pdf', 'print'] as $action) {
            $this->postJson($this->base.'/'.$action, $this->payload($id) + ['expected_fingerprint' => str_repeat('a', 64)])->assertForbidden();
        }
        $this->actingAs($operator)->get('/settings/products/labels')->assertForbidden();
    }

    public function test_imported_code_is_preserved_and_conflicting_sources_block_printing(): void
    {
        $id = $this->presentation('');
        $stock = DB::table('product_presentations')->where('id', $id)->value('inventory_product_id');
        DB::table('product_csv_variants')->insert(['product_id' => $stock, 'presentation_id' => $id, 'reference' => 'IMPORTED', 'handle' => 'imported', 'base_name' => 'Cañón Bebé', 'options' => '[]', 'barcode' => '00077', 'position' => 1]);
        $plan = $this->plan($id);
        $this->assertSame('00077', $plan['rows'][0]['code']);
        $this->assertSame('imported_barcode', $plan['rows'][0]['code_source']);
        $this->assertTrue($plan['printable']);
        DB::table('product_presentations')->where('id', $id)->update(['barcode' => '00078']);
        $this->assertFalse($this->plan($id)['printable']);
        $this->assertDatabaseHas('product_csv_variants', ['product_id' => $stock, 'barcode' => '00077']);
    }

    public function test_physical_configuration_and_copy_limits_reject_unbounded_requests(): void
    {
        $id = $this->presentation();
        foreach ([['paper' => 'legal'], ['margin_left' => 100, 'margin_right' => 100], ['label_height' => 0], ['module_mm' => .1], ['paper_width' => 1001]] as $config) {
            $this->postJson($this->base.'/preview', $this->payload($id, $config))->assertUnprocessable();
        }
        foreach ([0, 501, -1] as $copies) {
            $this->postJson($this->base.'/preview', $this->payload($id, [], $copies))->assertUnprocessable();
        }
    }

    public function test_spanish_numeric_validation_is_installed_and_field_specific(): void
    {
        app()->setLocale('es');
        $this->assertSame('El campo :attribute debe estar entre :min y :max.', __('validation.between.numeric'));
        $id = $this->presentation();
        foreach (\App\Services\Products\ProductLabelLayout::RANGES as $field => [$min,$max]) {
            foreach ([$min - 1, $max + 1] as $invalid) {
                $response = $this->postJson($this->base.'/preview', $this->payload($id, [$field => $invalid]))->assertUnprocessable();
                $message = $response->json('errors.'.$field.'.0');
                $this->assertStringContainsString(\App\Services\Products\ProductLabelLayout::LABELS[$field], $message);
                $this->assertStringContainsString((string) $min, $message);
                $this->assertStringContainsString((string) $max, $message);
                $this->assertStringNotContainsString('validation.', $response->getContent());
            }
        }
    }

    public function test_paper_and_orientation_errors_use_spanish_options(): void
    {
        $id = $this->presentation();
        $response = $this->postJson($this->base.'/preview', $this->payload($id, ['paper' => 'legal', 'orientation' => 'diagonal']))->assertUnprocessable();
        $this->assertStringContainsString('Carta', $response->json('errors.paper.0'));
        $this->assertStringContainsString('Vertical', $response->json('errors.orientation.0'));
        $this->assertStringNotContainsString('validation.', $response->getContent());
    }

    public function test_valid_individual_values_can_have_invalid_combinations_with_linked_fields(): void
    {
        $id = $this->presentation();
        $response = $this->postJson($this->base.'/preview', $this->payload($id, ['label_width' => 250]))->assertUnprocessable()->assertJsonValidationErrors(['configuration.label_width', 'configuration.margin_left', 'configuration.margin_right']);
        $this->assertStringContainsString('Combinación incompatible', $response->json('errors')['configuration.label_width'][0]);
        $this->assertStringNotContainsString('entre 10 y 450', $response->json('errors')['configuration.label_width'][0]);
    }

    public function test_content_fit_issues_identify_configuration_fields_and_block_both_outputs(): void
    {
        $id = $this->presentation();
        $payload = $this->payload($id, ['label_height' => 8]);
        $preview = $this->postJson($this->base.'/preview', $payload)->assertOk()->assertJsonPath('printable', false);
        $this->assertTrue(collect($preview->json('issues'))->contains(fn ($i) => $i['category'] === 'configuration' && in_array('label_height', $i['fields'])));
        foreach (['pdf', 'print'] as $output) {
            $this->postJson($this->base.'/'.$output, $payload + ['expected_fingerprint' => $preview->json('fingerprint')])->assertUnprocessable();
        }
    }

    public function test_missing_and_duplicate_identifiers_are_unselectable_without_assigning_codes(): void
    {
        $id = $this->presentation('', 'Sin identificador', ['sku' => '']);
        $search = $this->getJson($this->base.'/search?q=Sin%20identificador')->assertOk();
        $this->assertFalse($search->json('products.0.presentations.0.selectable'));
        $this->assertStringContainsString('Falta un código', $search->json('products.0.presentations.0.unavailable_reason'));
        $this->assertDatabaseHas('product_presentations', ['id' => $id, 'barcode' => '', 'sku' => '']);
        $this->presentation('00055', 'Duplicado uno');
        $this->presentation('00055', 'Duplicado dos');
        $search = $this->getJson($this->base.'/search?q=00055')->assertOk();
        foreach ($search->json('products') as $product) {
            $this->assertFalse($product['presentations'][0]['selectable']);
        }
    }

    public function test_invalid_template_updates_preserve_saved_identifier_revision_and_configuration(): void
    {
        $template = $this->postJson($this->base.'/templates', ['name' => 'Mi plantilla estable', 'configuration' => ['label_width' => 55]])->assertOk()->json('template');
        $this->putJson($this->base.'/templates/'.$template['id'], ['name' => 'Mi plantilla estable', 'revision' => 1, 'configuration' => ['label_width' => 2]])->assertUnprocessable();
        $saved = $this->getJson($this->base.'/templates')->assertOk()->json('templates.0');
        $this->assertSame($template['id'], $saved['id']);
        $this->assertSame(1, $saved['revision']);
        $this->assertEquals(55, $saved['configuration']['label_width']);
    }

    public function test_workspace_keeps_safety_message_and_basic_advanced_accessible_controls(): void
    {
        $this->actingAs($this->admin)->get('/settings/products/labels')->assertOk()->assertSee('Configuración avanzada')->assertSee('Restaurar valores de la plantilla')->assertSee('data-preview-dialog', false)->assertSee('aria-describedby="lp-hint-label_width lp-error-label_width"', false)->assertSee('no sustituyen la identificación obligatoria ni el etiquetado de seguridad');
    }
}
