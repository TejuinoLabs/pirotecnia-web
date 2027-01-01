<?php

namespace Tests\Feature\Packages;

use App\Models\Event;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Packages\PackageCatalogImport;
use App\Services\Packages\PackageCatalogPdf;
use App\Services\Packages\PackageEditions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PackageCatalogImportTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $role = Role::create(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550441']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor, 'api');
    }

    private function extraction(): array
    {
        return app(PackageCatalogPdf::class)->parse("PAQUETE AURORA\nServicio comercial sintetico sin SKU.\nCosto $4,100.00\nDuracion aproximada 30 segundos\nhttps://photos.app.goo.gl/a61GmRFNoHnGbSNe8\nMAQUINA LANZA PAPEL METALICO\nServicio de demostracion comercial.\nCosto SIN COMPLEMENTO $2,700.00\nCosto CON COMPLEMENTO $3,100.00\n*Precio sin impuestos.") + ['pages' => 1];
    }

    private function stage(?array $data = null): string
    {
        $id = (string) Str::uuid();
        $folder = 'package-catalog-imports/'.$id;
        Storage::disk('local')->put($folder.'/source.pdf', '%PDF-synthetic');
        $image = UploadedFile::fake()->image('cover.png', 120, 120);
        Storage::disk('local')->put($folder.'/cover.png', file_get_contents($image->getRealPath()));
        DB::table('package_catalog_imports')->insert(['id' => $id, 'created_by' => $this->actor->id, 'sha256' => str_repeat('a', 64), 'filename' => 'Catalogo sintetico.pdf', 'document_path' => $folder.'/source.pdf', 'cover_path' => $folder.'/cover.png', 'extraction' => json_encode($data ?? $this->extraction(), JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function decisions(string $id): array
    {
        $state = app(PackageCatalogImport::class)->show($this->actor, $id);

        return ['revision' => $state['revision'], 'decisions' => array_map(fn ($item) => ['index' => $item['index'], 'action' => 'create', 'name' => $item['name']], $state['items'])];
    }

    public function test_parser_extracts_prices_variants_links_and_terms_without_skus(): void
    {
        $data = $this->extraction();
        $this->assertCount(2, $data['items']);
        $this->assertSame('4100.00', $data['items'][0]['content']['commercial']['price']);
        $this->assertSame('30 segundos', $data['items'][0]['content']['commercial']['duration']);
        $this->assertSame('configurable', $data['items'][1]['content']['kind']);
        $this->assertSame('400.00', $data['items'][1]['content']['options'][1]['price_delta']);
        $this->assertSame('generic', $data['items'][0]['content']['requirements'][0]['type']);
        $this->assertArrayNotHasKey('product_id', $data['items'][0]['content']['requirements'][0]);
        $this->assertStringContainsString('sin impuestos', $data['items'][0]['content']['commercial']['terms']);
    }

    public function test_import_is_atomic_idempotent_and_asks_for_landing_afterwards(): void
    {
        $id = $this->stage();
        $payload = $this->decisions($id);
        $url = '/api/packages/catalog-imports/'.$id;
        $first = $this->postJson($url.'/confirm', $payload)->assertOk()->assertJsonPath('data.status', 'imported')->assertJsonPath('data.landing_decision', null)->json('data');
        $this->postJson($url.'/confirm', $payload)->assertOk()->assertJsonPath('data.result.items.0.package_id', $first['result']['items'][0]['package_id']);
        $this->assertDatabaseCount('packages', 2);
        $this->assertDatabaseCount('package_versions', 2);
        $this->assertDatabaseCount('requirement_allocations', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame(0, WebsiteCommercialProfile::where('status', 'published')->count());
        $no = ['revision' => $first['revision'], 'publish' => false];
        $this->postJson($url.'/landing', $no)->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.landing_decision', false);
        $this->postJson($url.'/landing', $no)->assertOk();
        $this->assertDatabaseCount('package_versions', 2);
    }

    public function test_name_collision_requires_update_or_another_name_and_preserves_contracts(): void
    {
        $old = Package::forceCreate(['name' => 'Paquete Áurora', 'description' => 'Anterior', 'price' => '200.00', 'status' => 'active']);
        $event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(2), 'phone' => '3125550442', 'client_name' => 'Evento sintético', 'event_address' => 'QA', 'status' => 'confirmed']);
        $event->packages()->attach($old->id, ['quantity' => 1, 'price' => '150.00']);
        $id = $this->stage();
        $payload = $this->decisions($id);
        $url = '/api/packages/catalog-imports/'.$id;
        $this->postJson($url.'/confirm', $payload)->assertConflict();
        $this->assertDatabaseCount('packages', 1);
        $state = $this->getJson($url)->assertOk()->json('data');
        $target = $state['items'][0]['duplicates'][0];
        $payload['decisions'][0] = ['index' => 0, 'action' => 'update', 'name' => 'Aurora', 'package_id' => $old->id, 'fingerprint' => $target['fingerprint'], 'preserve_legacy_observation' => true];
        $this->postJson($url.'/confirm', $payload)->assertOk();
        $this->assertDatabaseCount('packages', 2);
        $this->assertEquals(4100, Package::findOrFail($old->id)->price);
        $contract = $event->fresh()->packages->first();
        $this->assertSame('Paquete Áurora', $contract->name);
        $this->assertSame('150.00', $contract->price);
        $this->assertNull($contract->pivot->package_version_id);
    }

    public function test_update_with_preexisting_duplicate_names_changes_only_the_selected_package(): void
    {
        $selected = Package::forceCreate(['name' => 'Paquete Áurora', 'price' => '200.00', 'status' => 'active']);
        $other = Package::forceCreate(['name' => 'Paquete Áurora', 'price' => '300.00', 'status' => 'active']);
        $event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(2), 'phone' => '3125550442', 'client_name' => 'Contrato sintético', 'event_address' => 'QA', 'status' => 'confirmed']);
        foreach ([$selected, $other] as $package) {
            $event->packages()->attach($package->id, ['quantity' => 1, 'price' => $package->price]);
        }
        $id = $this->stage();
        $state = app(PackageCatalogImport::class)->show($this->actor, $id);
        $this->assertCount(2, $state['items'][0]['duplicates']);
        $match = collect($state['items'][0]['duplicates'])->firstWhere('id', $selected->id);
        $payload = $this->decisions($id);
        $payload['decisions'][0] = ['index' => 0, 'action' => 'update', 'name' => 'Aurora', 'package_id' => $selected->id, 'fingerprint' => $match['fingerprint'], 'preserve_legacy_observation' => true];
        $url = '/api/packages/catalog-imports/'.$id.'/confirm';
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.status', 'imported');
        $this->postJson($url, $payload)->assertOk();
        $this->assertDatabaseCount('packages', 3);
        $this->assertEquals(4100, $selected->fresh()->price);
        $this->assertEquals(300, $other->fresh()->price);
        $this->assertNull($other->fresh()->current_version_id);
        $contracts = $event->fresh()->packages->keyBy('id');
        $this->assertSame('200.00', $contracts[$selected->id]->price);
        $this->assertEquals(300, $contracts[$other->id]->price);
        $this->assertSame('Paquete Áurora', $contracts[$selected->id]->name);
        $this->assertSame('Paquete Áurora', $contracts[$other->id]->name);
    }

    public function test_updating_cannot_rename_into_a_different_existing_package(): void
    {
        $selected = Package::forceCreate(['name' => 'Aurora', 'price' => '200.00', 'status' => 'active']);
        $other = Package::forceCreate(['name' => 'Experiencia distinta', 'price' => '300.00', 'status' => 'active']);
        $id = $this->stage();
        $state = app(PackageCatalogImport::class)->show($this->actor, $id);
        $payload = $this->decisions($id);
        $payload['decisions'][0] = ['index' => 0, 'action' => 'update', 'name' => $other->name, 'package_id' => $selected->id, 'fingerprint' => $state['items'][0]['duplicates'][0]['fingerprint']];
        $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $payload)->assertConflict();
        $this->assertEquals(200, $selected->fresh()->price);
        $this->assertEquals(300, $other->fresh()->price);
        $this->assertDatabaseCount('package_versions', 0);
        $this->assertDatabaseHas('package_catalog_imports', ['id' => $id, 'status' => 'review']);
    }

    public function test_rename_creates_a_separate_package_and_does_not_update_existing(): void
    {
        $old = Package::forceCreate(['name' => 'Aurora', 'price' => '200.00', 'status' => 'active']);
        $id = $this->stage();
        $payload = $this->decisions($id);
        $payload['decisions'][0]['action'] = 'rename';
        $payload['decisions'][0]['name'] = 'Aurora especial';
        $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $payload)->assertOk();
        $this->assertEquals(200, $old->fresh()->price);
        $this->assertDatabaseHas('packages', ['name' => 'Aurora especial', 'price' => 4100]);
    }

    public function test_publication_requires_a_separate_decision_and_rights_then_publishes_media(): void
    {
        $id = $this->stage();
        $url = '/api/packages/catalog-imports/'.$id;
        $state = $this->postJson($url.'/confirm', $this->decisions($id))->assertOk()->json('data');
        $this->postJson($url.'/landing', ['revision' => $state['revision'], 'publish' => true])->assertUnprocessable();
        $yes = ['revision' => $state['revision'], 'publish' => true, 'rights_confirmed' => true];
        $this->postJson($url.'/landing', $yes)->assertOk()->assertJsonPath('data.landing_decision', true);
        $this->postJson($url.'/landing', $yes)->assertOk();
        $this->assertSame(2, WebsiteCommercialProfile::where('status', 'published')->count());
        $this->assertDatabaseCount('packages', 2);
        $this->assertDatabaseCount('package_versions', 4);
        $this->get('/paquetes')->assertOk()->assertSee('Aurora')->assertDontSee('Servicio contratado:');
        $video = DB::table('website_commercial_media')->whereNotNull('video_url')->first();
        $this->assertTrue((bool) $video->is_public);
        $this->assertSame('external', $video->provider);
    }

    public function test_existing_public_profile_stays_unchanged_until_publication_is_approved(): void
    {
        $single = $this->extraction();
        $single['items'] = [$single['items'][0]];
        $content = $single['items'][0]['content'];
        $content['commercial']['name'] = 'Aurora';
        $content['commercial']['price'] = '1000.00';
        $draft = app(PackageEditions::class)->save($this->actor, null, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $content]);
        $published = app(PackageEditions::class)->publish($this->actor, $draft['package']['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1]);
        $profile = WebsiteCommercialProfile::forceCreate(['package_id' => $published['package']['id'], 'name' => 'Aurora', 'slug' => 'aurora', 'summary' => 'Texto publicado anterior', 'description' => 'Anterior', 'price_cents' => 100000, 'show_price' => true, 'price_mode' => 'fixed', 'status' => 'published', 'revision' => 1, 'updated_by' => $this->actor->id]);
        $id = $this->stage($single);
        $state = app(PackageCatalogImport::class)->show($this->actor, $id);
        $match = $state['items'][0]['duplicates'][0];
        $payload = ['revision' => 1, 'decisions' => [['index' => 0, 'action' => 'update', 'name' => 'Aurora', 'package_id' => $match['id'], 'fingerprint' => $match['fingerprint']]]];
        $imported = $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $payload)->assertOk()->json('data');
        $this->assertEquals(4100, Package::findOrFail($match['id'])->price);
        $this->assertSame(100000, $profile->fresh()->price_cents);
        $this->assertSame('published', $profile->fresh()->status);
        $public = app(\App\Services\Website\Organizer\PackageShowcase::class)->project($profile->fresh());
        $this->assertSame($published['package']['current_version_id'], $public['package_version_id']);
        $estimate = app(\App\Services\Website\Organizer\CommercialEstimate::class)->calculate(['package_id' => $match['id']]);
        $this->assertSame(100000, $estimate['lines'][0]['amount_cents']);
        $this->assertSame($published['package']['current_version_id'], $estimate['lines'][0]['version_id']);
        $this->postJson('/api/packages/catalog-imports/'.$id.'/landing', ['revision' => $imported['revision'], 'publish' => false])->assertOk();
        $this->assertSame(100000, $profile->fresh()->price_cents);
    }

    public function test_stale_duplicate_decision_and_existing_draft_cannot_be_overwritten(): void
    {
        $p = Package::forceCreate(['name' => 'Aurora', 'price' => '250.00', 'status' => 'active']);
        $id = $this->stage();
        $state = app(PackageCatalogImport::class)->show($this->actor, $id);
        $match = $state['items'][0]['duplicates'][0];
        $payload = $this->decisions($id);
        $payload['decisions'][0] = ['index' => 0, 'action' => 'update', 'name' => 'Aurora', 'package_id' => $p->id, 'fingerprint' => $match['fingerprint']];
        $p->update(['price' => '300.00']);
        $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $payload)->assertConflict();
        $this->assertDatabaseCount('package_versions', 0);
        app(PackageEditions::class)->save($this->actor, $p->id, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $this->extraction()['items'][0]['content']]);
        $state = app(PackageCatalogImport::class)->show($this->actor, $id);
        $match = $state['items'][0]['duplicates'][0];
        $this->assertFalse($match['can_update']);
        $payload['decisions'][0]['fingerprint'] = $match['fingerprint'];
        $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $payload)->assertConflict();
        $this->assertDatabaseCount('package_versions', 1);
    }

    public function test_a_later_invalid_row_rolls_back_every_package_and_private_media(): void
    {
        $data = $this->extraction();
        $data['items'][1]['content']['commercial']['price'] = '0.00';
        $id = $this->stage($data);
        $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $this->decisions($id))->assertUnprocessable();
        $this->assertDatabaseCount('packages', 0);
        $this->assertDatabaseCount('package_versions', 0);
        $this->assertDatabaseCount('admin_media', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('admin-media'));
        $this->assertDatabaseHas('package_catalog_imports', ['id' => $id, 'status' => 'review']);
    }

    public function test_missing_permission_cannot_upload_or_publish_and_source_data_cannot_be_injected(): void
    {
        $role = Role::firstOrCreate(['name' => 'customer']);
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550444']);
        $this->actingAs($user, 'api');
        $this->getJson('/api/packages/catalog-imports/'.Str::uuid())->assertForbidden();
        $this->actingAs($this->actor, 'api');
        $id = $this->stage();
        $payload = $this->decisions($id);
        $payload['decisions'][0]['price'] = '0.01';
        $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('packages', 0);
    }

    public function test_editing_a_profile_does_not_delete_imported_named_videos(): void
    {
        $id = $this->stage();
        $state = $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $this->decisions($id))->assertOk()->json('data');
        $p = $state['result']['items'][0]['package_id'];
        $profile = WebsiteCommercialProfile::where('package_id', $p)->firstOrFail();
        $video = DB::table('website_commercial_media')->where('profile_id', $profile->id)->whereNotNull('video_url')->first();
        app(\App\Services\Website\Organizer\CommercialContent::class)->saveProfile($this->actor, 'package', $p, ['revision' => $profile->revision, 'name' => 'Aurora', 'summary' => 'Resumen ajustado', 'description' => 'Descripción ajustada', 'price' => '4100.00', 'price_mode' => 'fixed', 'show_price' => true, 'featured' => false, 'sort_order' => 0, 'status' => 'draft', 'video_url' => null]);
        $this->assertDatabaseHas('website_commercial_media', ['id' => $video->id, 'video_url' => $video->video_url]);
    }

    public function test_supplied_catalog_can_be_imported_end_to_end_when_explicitly_available(): void
    {
        $path = getenv('PSR_CATALOG_SAMPLE_PDF');
        if (! $path || ! is_file($path)) {
            $this->markTestSkipped('Requires the explicitly supplied local PDF; no external download.');
        }
        $id = (string) Str::uuid();
        $state = app(PackageCatalogImport::class)->upload($this->actor, new UploadedFile($path, basename($path), null, null, true), $id);
        $this->assertCount(14, $state['items']);
        $this->assertTrue($state['has_cover']);
        $this->assertSame(8, array_sum(array_map(fn ($i) => count($i['content']['options']), $state['items'])));
        $state = app(PackageCatalogImport::class)->confirm($this->actor, $id, $this->decisions($id));
        $this->assertDatabaseCount('packages', 14);
        $this->assertDatabaseCount('admin_media', 1);
        $this->assertSame(0, WebsiteCommercialProfile::where('status', 'published')->count());
        app(PackageCatalogImport::class)->landing($this->actor, $id, ['revision' => $state['revision'], 'publish' => true, 'rights_confirmed' => true]);
        $this->assertSame(14, WebsiteCommercialProfile::where('status', 'published')->count());
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('requirement_allocations', 0);
    }

    public function test_another_user_cannot_read_confirm_or_access_the_source_cover(): void
    {
        $id = $this->stage();
        $other = User::factory()->create(['role_id' => $this->actor->role_id, 'phone' => '3125550443']);
        $this->actingAs($other, 'api');
        $this->getJson('/api/packages/catalog-imports/'.$id)->assertNotFound();
        $this->getJson('/api/packages/catalog-imports/'.$id.'/cover')->assertNotFound();
        $this->postJson('/api/packages/catalog-imports/'.$id.'/confirm', $this->decisionsForDenied())->assertNotFound();
    }

    private function decisionsForDenied(): array
    {
        return ['revision' => 1, 'decisions' => [['index' => 0, 'action' => 'create', 'name' => 'Otro']]];
    }

    public function test_reader_process_reads_a_real_synthetic_pdf_without_external_services(): void
    {
        $pdf = new \FPDF;
        $pdf->AddPage();
        $pdf->SetFont('Arial', '', 12);
        $pdf->MultiCell(0, 8, "PAQUETE PRUEBA\nServicio comercial de prueba.\nCosto $1500.00\nDuracion aproximada 1 minuto");
        $file = UploadedFile::fake()->createWithContent('catalog.pdf', $pdf->Output('S'));
        $id = (string) Str::uuid();
        $this->post('/api/packages/catalog-imports', ['document' => $file, 'request_id' => $id], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.items.0.name', 'Prueba');
        $this->assertDatabaseCount('packages', 0);
        $this->post('/api/packages/catalog-imports', ['document' => $file, 'request_id' => $id], ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseCount('package_catalog_imports', 1);
    }
}
