<?php

namespace Tests\Feature\Packages;

use App\Models\Event;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\EventRequirementService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Packages\PackageEditions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class GenericPreparationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Event $event;

    private Product $product;

    private int $requirement;

    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550291']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor, 'api');
        $this->warehouse = Data::insert('inventory_locations', ['name' => 'Almacén sintético', 'code' => 'GENERIC', 'type' => 'warehouse']);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Material']);
        $p = new Product;
        $p->forceFill(['name' => 'Producto físico', 'sku' => 'GENERIC-1', 'description' => 'Prueba', 'unit' => 'pz', 'product_role_id' => 1, 'active' => true, 'is_event_usable' => true, 'tracks_inventory' => true, 'requires_document_review' => false])->save();
        $this->product = $p;
        app(InventoryMovementService::class)->record($p->id, 10, null, $this->warehouse, 'adjustment_in', $this->actor->id, 'Saldo sintético');
        $content = ['kind' => 'standard', 'commercial' => ['name' => 'Servicio sintético', 'summary' => 'Descripción corta', 'description' => 'Descripción completa', 'price' => '1000.00', 'price_mode' => 'fixed', 'public_visible' => false, 'sort_order' => 0], 'requirements' => [['key' => (string) Str::uuid(), 'type' => 'generic', 'label' => 'Necesidad comercial', 'quantity' => '2', 'unit' => 'servicios', 'references' => [['product_id' => $p->id]]]], 'options' => []];
        $s = app(PackageEditions::class)->save($this->actor, null, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $content]);
        $s = app(PackageEditions::class)->publish($this->actor, $s['package']['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1]);
        $this->event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(2), 'phone' => '3125550292', 'client_name' => 'Evento sintético', 'event_address' => 'Prueba', 'status' => 'confirmed', 'inventory_location_id' => $this->warehouse]);
        $this->event->packages()->attach($s['package']['id']);
        $rows = app(EventRequirementService::class)->snapshot($this->event, $this->actor->id);
        $this->requirement = $rows[0]['id'];
    }

    private function state(): array
    {
        return $this->getJson('/api/events/'.$this->event->id.'/preparation?actual_only=1')->assertOk()->json();
    }

    private function command(string $action, array $data = [])
    {
        return $this->postJson('/api/events/'.$this->event->id.'/preparation/operations/'.$action, ['request_id' => (string) Str::uuid(), 'expected_version' => $this->state()['version']] + $data);
    }

    private function assign(string $q = '2.000')
    {
        return $this->command('allocate_real', ['requirement_id' => $this->requirement, 'product_id' => $this->product->id, 'warehouse_location_id' => $this->warehouse, 'quantity' => $q]);
    }

    public function test_reference_is_not_reserved_and_normal_assignment_requires_no_substitution_reason(): void
    {
        $this->assertDatabaseCount('requirement_allocations', 0);
        $supply = app(\App\Services\Inventory\InventorySupplyService::class)->event($this->event->id);
        $this->assertSame(0.0, $supply['missing']);
        $this->assertTrue($supply['requirements'][0]['requires_validation']);
        $report = app(\App\Services\Inventory\EventRealPreparationReport::class)->commercial([$this->event->id]);
        $this->assertFalse($report[0]['validated']);
        $this->assertDatabaseCount('inventory_movements', 1);
        $s = $this->assign()->assertOk()->json('data');
        $this->assertSame('direct', $s['requirements'][0]['assignments'][0]['kind']);
        $this->assertSame('pending_validation', $s['requirements'][0]['state']);
        $this->command('prepare_real', ['allocation_id' => $s['requirements'][0]['assignments'][0]['id'], 'quantity' => '2.000'])->assertOk();
        $this->command('ready_real')->assertUnprocessable();
        $s = $this->command('validate_real', ['requirement_id' => $this->requirement])->assertOk()->json('data');
        $this->assertSame(1, $s['summary']['ready']);
        $this->assertTrue($s['requirements'][0]['validation']['valid']);
        $this->assign('1.000')->assertOk()->assertJsonPath('data.requirements.0.validation.valid', false)->assertJsonPath('data.summary.ready', 0);
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_preparation_split_preserves_validation_but_a_quantity_change_invalidates_it(): void
    {
        $s = $this->assign()->assertOk()->json('data');
        $id = $s['requirements'][0]['assignments'][0]['id'];
        $this->command('validate_real', ['requirement_id' => $this->requirement])->assertOk();
        $s = $this->command('prepare_real', ['allocation_id' => $id, 'quantity' => '1.000'])->assertOk()->assertJsonPath('data.requirements.0.validation.valid', true)->assertJsonPath('data.summary.ready', 0)->json('data');
        $pending = collect($s['requirements'][0]['assignments'])->firstWhere('status', 'reserved');
        $this->command('prepare_real', ['allocation_id' => $pending['id'], 'quantity' => '1.000'])->assertOk()->assertJsonPath('data.summary.ready', 1);
        $this->command('release_real', ['allocation_id' => $pending['id'], 'reason' => 'Corrección autorizada'])->assertOk()->assertJsonPath('data.requirements.0.validation.valid', false);
    }

    public function test_validation_without_products_is_an_explicit_supervised_exception(): void
    {
        $this->command('validate_real', ['requirement_id' => $this->requirement])->assertUnprocessable();
        $this->command('validate_real', ['requirement_id' => $this->requirement, 'no_physical_products' => true, 'reason' => 'Servicio administrativo sin mercancía física'])->assertOk()->assertJsonPath('data.can_reconcile', true);
        $this->command('reconcile_real', ['reason' => 'Servicio validado'])->assertOk()->assertJsonPath('data.state', 'reconciled');
        $this->assertDatabaseCount('event_dispatches', 0);
        $this->assertDatabaseCount('inventory_movements', 1);
    }
}
