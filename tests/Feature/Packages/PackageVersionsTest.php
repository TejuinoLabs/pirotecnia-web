<?php

namespace Tests\Feature\Packages;

use App\Models\Event;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\EventRequirementService;
use App\Services\Packages\PackageEditions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PackageVersionsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $r = Role::create(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $r->id, 'phone' => '3125550191']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor, 'api');
    }

    private function content(string $kind = 'standard'): array
    {
        return ['kind' => $kind, 'commercial' => ['name' => 'Paquete sintético', 'summary' => 'Resumen comercial', 'description' => 'Descripción comercial', 'price' => '2500.00', 'price_mode' => $kind === 'custom' ? 'quote' : 'fixed', 'public_visible' => false, 'sort_order' => 0], 'requirements' => $kind === 'custom' ? [] : [['key' => (string) Str::uuid(), 'type' => 'generic', 'label' => 'Necesidad administrativa', 'quantity' => '2', 'unit' => 'servicios', 'references' => []]], 'options' => [], 'internal_notes' => 'Información privada'];
    }

    private function publish(array $content): array
    {
        $s = app(PackageEditions::class)->save($this->actor, null, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $content]);

        return app(PackageEditions::class)->publish($this->actor, $s['package']['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1]);
    }

    private function event(): Event
    {
        return Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(4), 'client_name' => 'Evento sintético', 'phone' => '3125550192', 'event_address' => 'Prueba', 'status' => 'confirmed']);
    }

    public function test_publication_and_new_version_keep_contract_and_requirements_immutable(): void
    {
        $s = $this->publish($this->content());
        $e = $this->event();
        $e->packages()->attach($s['package']['id'], ['quantity' => 1, 'price' => '2300.00']);
        $before = app(EventRequirementService::class)->snapshot($e, $this->actor->id);
        $this->assertCount(1, $before);
        $catalog = Package::with('requirements')->withCount('requirements')->findOrFail($s['package']['id']);
        $this->assertCount(1, $catalog->requirements);
        $this->assertSame(1, $catalog->requirements_count);
        $this->assertTrue((bool) $before[0]['requires_validation']);
        $content = $s['content'];
        $content['commercial']['name'] = 'Nombre nuevo';
        $content['commercial']['price'] = '3500.00';
        $content['requirements'][0]['quantity'] = '4.000';
        $draft = app(PackageEditions::class)->save($this->actor, $s['package']['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $content]);
        app(PackageEditions::class)->publish($this->actor, $s['package']['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1]);
        $this->assertSame('Paquete sintético', $e->fresh()->packages->first()->name);
        $this->assertSame('2300.00', $e->fresh()->packages->first()->pivot->price);
        $this->assertSame('2300.00', $e->fresh()->packages->first()->price);
        $this->assertSame($before, app(EventRequirementService::class)->snapshot($e, $this->actor->id));
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('requirement_allocations', 0);
        $next = $this->event();
        $next->packages()->attach($s['package']['id']);
        $rows = app(EventRequirementService::class)->snapshot($next, $this->actor->id);
        $this->assertEquals(4, $rows[0]['quantity_required']);
    }

    public function test_custom_package_can_publish_without_inventory_and_requires_explicit_agreed_price(): void
    {
        $content = $this->content('custom');
        $content['commercial']['price'] = null;
        $s = $this->publish($content);
        $e = $this->event();
        $e->packages()->attach($s['package']['id'], ['quantity' => 1, 'price' => '8000.00']);
        $this->assertSame([], app(EventRequirementService::class)->snapshot($e, $this->actor->id));
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_configurable_contract_selects_option_requirements_and_retries_once(): void
    {
        $content = $this->content('configurable');
        $variant = (string) Str::uuid();
        $other = (string) Str::uuid();
        $addon = (string) Str::uuid();
        $content['options'] = [['key' => $variant, 'kind' => 'variant', 'group' => 'Servicio', 'name' => 'Variante A', 'price_delta' => '250.00', 'required' => true, 'active' => true], ['key' => $other, 'kind' => 'variant', 'group' => 'Servicio', 'name' => 'Variante B', 'price_delta' => '400.00', 'required' => true, 'active' => true], ['key' => $addon, 'kind' => 'addon', 'group' => 'Extras', 'name' => 'Complemento', 'price_delta' => '100.00', 'required' => false, 'active' => true]];
        $r = $content['requirements'][0];
        $r['key'] = (string) Str::uuid();
        $r['label'] = 'Solo complemento';
        $r['option_key'] = $addon;
        $content['requirements'][] = $r;
        $s = $this->publish($content);
        $e = $this->event();
        $service = app(\App\Services\Packages\EventPackageContracting::class);
        $payload = ['request_id' => (string) Str::uuid(), 'revision' => $service->show($this->actor, $e->id)['revision'], 'package_id' => $s['package']['id'], 'version_id' => $s['package']['current_version_id'], 'quantity' => 2, 'selected_options' => [$variant, $addon], 'reason' => 'Contratación sintética'];
        $first = $service->attach($this->actor, $e->id, $payload);
        $this->assertSame($first, $service->attach($this->actor, $e->id, $payload));
        $this->assertDatabaseCount('event_package', 1);
        $this->assertDatabaseCount('event_requirements', 2);
        $this->assertSame('2850.00', $e->fresh()->packages->first()->pivot->price);
        $this->assertDatabaseCount('requirement_allocations', 0);
        $next = $this->event();
        $next->packages()->attach($s['package']['id'], ['quantity' => 1, 'selected_options' => [$other]]);
        $this->assertDatabaseCount('event_requirements', 3);
        $operational = app(\App\Services\Packages\PackageContracts::class)->forEvent($e->id);
        $this->assertArrayNotHasKey('price_delta_cents', $operational[0]['selected_options'][0]);
        $this->assertEquals(4, DB::table('event_requirements')->where('event_id', $e->id)->first()->commercial_quantity);
    }

    public function test_missing_required_option_is_rejected_without_partial_contract(): void
    {
        $c = $this->content('configurable');
        $c['options'] = [['key' => (string) Str::uuid(), 'kind' => 'variant', 'group' => 'Servicio', 'name' => 'A', 'price_delta' => '0.00', 'required' => true, 'active' => true]];
        $s = $this->publish($c);
        $e = $this->event();
        try {
            $e->packages()->attach($s['package']['id']);
            $this->fail('Missing option accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        $this->assertDatabaseCount('event_package', 0);
        $this->assertDatabaseCount('event_requirements', 0);
    }

    public function test_legacy_publication_requires_explicit_observation_and_preserves_pact(): void
    {
        $p = Package::forceCreate(['name' => 'Nombre observado', 'description' => 'Anterior', 'price' => '200.00', 'status' => 'active']);
        $e = $this->event();
        $e->packages()->attach($p->id, ['quantity' => 1, 'price' => '150.00']);
        $s = app(PackageEditions::class)->save($this->actor, $p->id, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $this->content()]);
        try {
            app(PackageEditions::class)->publish($this->actor, $p->id, ['request_id' => (string) Str::uuid(), 'expected_revision' => 1]);
            $this->fail('Acknowledgement required');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        app(PackageEditions::class)->publish($this->actor, $p->id, ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'preserve_legacy_observation' => true]);
        $contract = $e->fresh()->packages->first();
        $this->assertSame('Nombre observado', $contract->name);
        $this->assertSame('150.00', $contract->pivot->price);
        $this->assertSame('pre_version_observation', $contract->pivot->contract_snapshot['provenance']);
        $this->assertNull($contract->pivot->package_version_id);
    }

    public function test_duplicate_is_private_draft_and_stale_revision_does_not_overwrite(): void
    {
        $s = $this->publish($this->content());
        $copy = app(PackageEditions::class)->duplicate($this->actor, $s['package']['id'], ['request_id' => (string) Str::uuid()]);
        $this->assertSame('draft', $copy['package']['status']);
        $this->assertFalse($copy['content']['commercial']['public_visible']);
        $this->assertDatabaseCount('package_versions', 2);
        $this->postJson('/api/packages/'.$copy['package']['id'].'/configuration', ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $copy['content']])->assertConflict();
        $this->assertSame(1, app(PackageEditions::class)->show($this->actor, $copy['package']['id'])['draft']['revision']);
    }

    public function test_public_projection_and_private_preview_exclude_internal_configuration(): void
    {
        $s = $this->publish($this->content());
        $profile = \App\Models\WebsiteCommercialProfile::forceCreate(['package_id' => $s['package']['id'], 'name' => 'Servicio público', 'updated_by' => $this->actor->id, 'slug' => 'servicio-publico', 'summary' => 'Resumen', 'description' => 'Descripción', 'price_mode' => 'fixed', 'price_cents' => 250000, 'show_price' => true, 'status' => 'published']);
        $dto = app(\App\Services\Website\Organizer\PackageShowcase::class)->project($profile);
        $this->assertSame($s['package']['current_version_id'], $dto['package_version_id']);
        $this->assertArrayNotHasKey('requirements', $dto);
        $this->assertArrayNotHasKey('internal_notes', $dto);
        $this->assertStringNotContainsString('Información privada', json_encode($dto));
        $pdf = $this->get('/paquetes/catalogo.pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->actingAs($this->actor, 'web')->get('/inventory/operations/packages/'.$s['package']['id'].'/configuration/preview')->assertOk()->assertSee('Descripción comercial')->assertDontSee('Necesidad administrativa')->assertDontSee('Información privada');
    }

    public function test_read_only_user_cannot_read_or_change_internal_versions(): void
    {
        $s = $this->publish($this->content());
        $role = Role::firstOrCreate(['name' => 'customer']);
        $viewer = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550393']);
        $this->actingAs($viewer, 'api')->getJson('/api/packages/'.$s['package']['id'].'/configuration')->assertForbidden();
        $this->postJson('/api/packages/'.$s['package']['id'].'/configuration', ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $s['content']])->assertForbidden();
        $this->assertDatabaseCount('package_versions', 1);
    }

    public function test_contract_cannot_be_removed_or_repriced_by_legacy_sync(): void
    {
        $s = $this->publish($this->content());
        $e = $this->event();
        $e->packages()->attach($s['package']['id']);
        try {
            $e->packages()->sync([]);
            $this->fail('Contract was detached');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertDatabaseCount('event_package', 1);
        try {
            $e->packages()->updateExistingPivot($s['package']['id'], ['quantity' => 2]);
            $this->fail('Contract quantity was rewritten');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertEquals(1, $e->fresh()->packages->first()->pivot->quantity);
    }

    public function test_existing_event_form_renders_version_options_without_assigning_stock(): void
    {
        $this->withoutVite();
        $this->actingAs($this->actor, 'web');
        $c = $this->content('configurable');
        $key = (string) Str::uuid();
        $c['options'] = [['key' => $key, 'kind' => 'variant', 'group' => 'Servicio', 'name' => 'Variante contractual QA', 'price_delta' => '250.00', 'required' => true, 'active' => true]];
        $s = $this->publish($c);
        \Livewire\Livewire::test(\App\Livewire\Panel\Events\EventForm::class)->set('package_id', [$s['package']['id']])->assertSee('Variante contractual QA')->assertSee('Configuración contratada');
        $this->assertDatabaseCount('requirement_allocations', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_existing_event_form_saves_configured_contract_and_preserves_manual_preparation(): void
    {
        $this->withoutVite();
        $this->actingAs($this->actor, 'web');
        $type = \App\Models\EventType::forceCreate(['name' => 'Celebración sintética', 'description' => 'QA']);
        $c = $this->content('configurable');
        $key = (string) Str::uuid();
        $c['options'] = [['key' => $key, 'kind' => 'variant', 'group' => 'Servicio', 'name' => 'Opción de contrato', 'price_delta' => '250.00', 'required' => true, 'active' => true]];
        $s = $this->publish($c);
        $component = \Livewire\Livewire::test(\App\Livewire\Panel\Events\EventForm::class)->set('date', now()->toDateString())->set('phone', '3125550341')->set('client_name', 'Cliente sintético')->set('client_address', 'QA')->set('event_address', 'Recinto sintético')->set('event_date', now()->addDays(3)->toDateString())->set('event_time', '18:00')->set('event_type_id', $type->id)->set('packageMode', 'registered')->set('package_id', [$s['package']['id']])->set('packageVariants.'.$s['package']['id'].'.'.md5('Servicio'), $key)->set('deposit', '0')->set('viatic', '0')->set('discountString', '')->call('save')->assertHasNoErrors();
        $event = Event::latest('id')->firstOrFail();
        $component->assertRedirect(route('events.show', $event->id));
        $this->assertSame('2750.00', $event->packages->first()->pivot->price);
        $this->assertDatabaseCount('event_requirements', 1);
        $this->assertDatabaseCount('requirement_allocations', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertFalse((bool) $event->inventory_automation);
    }

    public function test_legacy_api_cannot_overwrite_a_published_package(): void
    {
        $s = $this->publish($this->content());
        $id = $s['package']['id'];
        $this->putJson('/api/packages/'.$id, ['name' => 'Edición fuera de versión', 'price' => '1.00'])->assertConflict();
        $this->assertSame('Paquete sintético', Package::findOrFail($id)->name);
        $this->assertDatabaseCount('package_versions', 1);
    }
}
