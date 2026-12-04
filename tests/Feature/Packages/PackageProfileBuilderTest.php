<?php

namespace Tests\Feature\Packages;

use App\Livewire\Panel\Settings\Packages\PackageBuilder;
use App\Models\Event;
use App\Models\Package;
use App\Models\User;
use App\Services\Inventory\EventRequirementService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\PackageRequirementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class PackageProfileBuilderTest extends TestCase
{
    use RefreshDatabase;

    private int $cake;

    private int $bomb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        DB::table('roles')->insert(['id' => 1, 'name' => 'admin', 'description' => 'Admin']);
        $this->actingAs(User::factory()->create(['role_id' => 1, 'phone' => '3121234567']));
        $category = InventoryData::insert('categories', ['name' => 'Cake', 'code' => 'cake']);
        $bombCategory = InventoryData::insert('categories', ['name' => 'Bomba', 'code' => 'bomb']);
        $this->cake = InventoryData::insert('product_profiles', ['name' => 'Cake 100 / 0.4 / 0°', 'category_id' => $category]);
        $this->bomb = InventoryData::insert('product_profiles', ['name' => 'Bomba 6 pulgadas', 'category_id' => $bombCategory]);
        app(PackageRequirementService::class)->saveConstraints('product_profile', $this->cake, array_map(
            fn ($code, $value) => ['attribute_code' => $code, 'operator' => '=', 'value' => $value, 'is_hard_constraint' => true],
            ['shots', 'caliber', 'angle'], [100, 0.4, 0],
        ));
        app(PackageRequirementService::class)->saveConstraints('product_profile', $this->bomb, [
            ['attribute_code' => 'caliber', 'operator' => '=', 'value' => 6, 'is_hard_constraint' => true],
        ]);
    }

    private function builder()
    {
        return Livewire::test(PackageBuilder::class)
            ->set('name', 'Show con perfiles')->set('description', 'Un cake y cuatro bombas')
            ->set('price', '5000')->set('duration', '15');
    }

    public function test_profiles_can_be_added_before_saving_and_create_rules_without_fixed_products(): void
    {
        $component = $this->builder()
            ->assertSee('Perfiles de producto')->assertDontSee('Agregar producto')
            ->set('selected_profile_id', (string) $this->cake)->call('addProfile')
            ->set('selected_profile_id', (string) $this->bomb)->set('selected_profile_quantity', 4)->call('addProfile')
            ->assertHasNoErrors()->assertSee('Ángulo (grados)');
        $this->assertDatabaseCount('packages', 0);
        $this->assertDatabaseCount('package_requirements', 0);
        $component->call('saveDraft')->assertHasNoErrors();
        $package = Package::firstOrFail();
        $this->assertDatabaseHas('package_requirements', ['package_id' => $package->id, 'requirement_type' => 'profile', 'profile_id' => $this->cake, 'product_id' => null, 'quantity' => 1]);
        $this->assertDatabaseHas('package_requirements', ['package_id' => $package->id, 'profile_id' => $this->bomb, 'quantity' => 4]);
        $this->assertDatabaseCount('productables', 0);
        $component->call('saveDraft')->assertHasNoErrors();
        $this->assertDatabaseCount('package_requirements', 2);
        $this->get(route('packages.show', $package->id))->assertOk()->assertSee('Cake 100 / 0.4 / 0°')->assertSee('Bomba 6 pulgadas')->assertDontSee('Incompleto');
        $this->get(route('settings.packages.index'))->assertOk()->assertSee('Disponible');
    }

    public function test_profile_package_can_be_prepared_with_alien_and_two_red_and_two_green_six_inch_bombs(): void
    {
        $this->builder()->set('selected_profile_id', (string) $this->cake)->call('addProfile')
            ->set('selected_profile_id', (string) $this->bomb)->set('selected_profile_quantity', 4)->call('addProfile')
            ->call('savePackage')->assertHasNoErrors();
        $package = Package::firstOrFail();
        $event = Event::create(['package_id' => $package->id, 'date' => now()->toDateString(), 'phone' => '3121234567', 'client_name' => 'Cliente', 'event_address' => 'Salón', 'event_date' => now()->addDays(10)]);
        $event->packages()->attach($package->id, ['quantity' => 1, 'price' => 5000]);
        $requirements = collect(app(EventRequirementService::class)->snapshot($event, auth()->id()))->keyBy('profile_id');
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Producto']);
        InventoryData::insert('attribute_definitions', ['code' => 'angle', 'name' => 'Ángulo', 'data_type' => 'number']);
        $warehouse = InventoryData::insert('inventory_locations', ['name' => 'Almacén', 'code' => 'MAIN', 'type' => 'warehouse']);
        foreach ([['Alien', $this->cake, 1, '0.4', null], ['Bomba roja', $this->bomb, 2, '6', 'Rojo'], ['Bomba verde', $this->bomb, 2, '6', 'Verde']] as [$name, $profile, $quantity, $caliber, $color]) {
            $category = DB::table('product_profiles')->where('id', $profile)->value('category_id');
            $colors = $color ? [InventoryData::insert('colors', ['name' => $color, 'code' => strtolower($color)])] : [];
            $data = app(\App\Services\Inventory\ProductCatalogService::class)->save([
                'name' => $name, 'product_role_id' => 1, 'unit' => 'pz', 'category_id' => $category,
                'caliber' => $caliber, 'attributes' => $profile === $this->cake ? ['shots' => 100, 'angle' => 0] : [], 'colors' => $colors,
            ], auth()->id());
            app(\App\Services\Inventory\InventoryMovementService::class)->record($data['id'], $quantity, null, $warehouse, 'adjustment_in', auth()->id(), 'Apertura');
            app(\App\Services\Inventory\RequirementAllocationService::class)->allocate($event->id, $requirements[$profile]['id'], [
                'warehouse_location_id' => $warehouse, 'allocations' => [['product_id' => $data['id'], 'quantity' => $quantity]],
            ], auth()->user());
            $this->assertDatabaseHas('requirement_allocations', ['event_requirement_id' => $requirements[$profile]['id'], 'product_id' => $data['id'], 'quantity' => $quantity]);
        }
        $this->assertDatabaseCount('requirement_allocations', 3);
        $this->assertDatabaseHas('event_requirements', ['event_id' => $event->id, 'profile_id' => $this->bomb, 'quantity_allocated' => 4, 'status' => 'allocated']);
        $this->assertEquals(100, app(\App\Services\Inventory\EventPreparationService::class)->show($event->id)['percent_completed']);
    }

    public function test_editing_quantities_and_removing_profiles_preserves_event_snapshots(): void
    {
        $this->builder()->set('selected_profile_id', (string) $this->cake)->call('addProfile')->call('saveDraft');
        $package = Package::firstOrFail();
        $event = Event::create(['package_id' => $package->id, 'date' => now()->toDateString(), 'phone' => '3121234567', 'client_name' => 'Cliente', 'event_address' => 'Salón', 'event_date' => now()->addDays(10)]);
        $event->packages()->attach($package->id, ['quantity' => 2, 'price' => 5000]);
        $requirements = app(EventRequirementService::class)->snapshot($event, auth()->id());
        $this->assertCount(1, $requirements);
        $this->assertEquals(2, $requirements[0]['quantity_required']);
        $this->assertCount(3, $requirements[0]['constraints']);
        $this->assertSame(0, collect($requirements[0]['constraints'])->firstWhere('attribute_code', 'angle')['value']);
        $rule = DB::table('package_requirements')->first();
        Livewire::test(PackageBuilder::class, ['package' => $package])
            ->assertSee('Cake 100 / 0.4 / 0°')
            ->call('updateRequirementQuantity', (string) $rule->id, 5)->assertHasNoErrors()
            ->call('removeRequirement', (string) $rule->id)->assertHasNoErrors();
        $this->assertDatabaseHas('package_requirements', ['id' => $rule->id, 'quantity' => 5, 'active' => false]);
        $this->assertDatabaseHas('event_requirements', ['event_id' => $event->id, 'quantity_required' => 2]);
        $this->assertSame($requirements, app(EventRequirementService::class)->snapshot($event->fresh(), auth()->id()));
    }

    public function test_inactive_profiles_and_invalid_quantities_are_rejected(): void
    {
        DB::table('product_profiles')->where('id', $this->cake)->update(['active' => false]);
        $this->builder()->set('selected_profile_id', (string) $this->cake)->call('addProfile')->assertHasErrors('selected_profile_id');
        foreach ([0, -1, 'invalid'] as $quantity) {
            $this->builder()->set('selected_profile_id', (string) $this->bomb)->set('selected_profile_quantity', $quantity)
                ->call('addProfile')->assertHasErrors('selected_profile_quantity');
        }
        $this->assertDatabaseCount('package_requirements', 0);
    }

    public function test_pending_profiles_can_be_updated_and_removed_and_inactive_profiles_cannot_be_saved(): void
    {
        $component = $this->builder()->set('selected_profile_id', (string) $this->cake)->call('addProfile')
            ->call('updateRequirementQuantity', 'pending-'.$this->cake, 3)
            ->assertSet('pendingProfiles.'.$this->cake, 3.0)
            ->call('removeRequirement', 'pending-'.$this->cake)
            ->assertSet('pendingProfiles', [])
            ->set('selected_profile_id', (string) $this->bomb)->call('addProfile');
        DB::table('product_profiles')->where('id', $this->bomb)->update(['active' => false]);
        $component->call('saveDraft')->assertHasErrors('profile_id');
        $this->assertDatabaseCount('packages', 0);
        $this->assertDatabaseCount('package_requirements', 0);
        DB::table('product_profiles')->where('id', $this->bomb)->update(['active' => true]);
        $component->call('saveDraft')->assertHasNoErrors();
        $this->assertDatabaseCount('packages', 1);
        $this->assertDatabaseCount('package_requirements', 1);
    }

    public function test_a_package_can_be_finalized_with_profiles_and_without_fixed_products_or_equipment(): void
    {
        $experience = InventoryData::insert('experience_levels', ['name' => 'Técnico', 'description' => 'Técnico']);
        $this->builder()->set('experience_id', (string) $experience)
            ->set('valid_from', '2026-10-01')->set('valid_until', '2026-12-31')
            ->set('selected_profile_id', (string) $this->cake)->call('addProfile')
            ->call('finalizePackage')->assertHasNoErrors()->assertRedirect(route('packages.show', Package::firstOrFail()->id));
        $this->assertDatabaseHas('packages', ['status' => 'active']);
        $this->assertDatabaseCount('productables', 0);
        $this->assertDatabaseCount('equipment_package', 0);
    }
}
