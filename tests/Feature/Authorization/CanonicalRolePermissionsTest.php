<?php

namespace Tests\Feature\Authorization;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AccessContext;
use App\Services\Authorization\AuthorizationService;
use App\Services\Authorization\CanonicalRoles;
use App\Services\Authorization\PermissionCatalog;
use App\Services\Cashier\CashierService;
use App\Services\Cashier\SaleCorrectionService;
use App\Services\Inventory\InventoryData;
use App\Services\Technicians\EarningsService;
use Database\Seeders\MissingRolesSeeder;
use Database\Seeders\RolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CanonicalRolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $key, string $scope = 'global', ?int $id = null): User
    {
        $role = Role::where('canonical_key', $key)->firstOrFail();
        $user = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550123', 'authorization_version' => 2]);
        DB::table('authorization_role_assignments')->insert([
            'user_id' => $user->id, 'role_id' => $role->id, 'scope_type' => $scope, 'scope_id' => $id,
            'granted_by' => $user->id, 'reason' => 'Fixture de matriz', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('0', 64),
        ]);

        return $user;
    }

    public static function matrix(): array
    {
        return [
            'root' => ['root', ['platform.admin', 'roles.manage', 'sales.correct'], []],
            'administracion' => ['general_admin', ['users.update', 'permissions.assign', 'sales.correct', 'sales.discounts.authorize'], CanonicalRoles::RESERVED],
            'coordinacion' => ['event_coordinator', ['events.create', 'events.contract.view', 'events.advance.record', 'events.cancel.request'], ['events.manage', 'events.cancel.approve', 'events.prices.update', 'inventory.adjust', 'technicians.pay']],
            'almacen' => ['warehouse_manager', ['events.preparation.edit', 'inventory.departure.issue', 'inventory.adjustments.request', 'inventory.entries.record', 'inventory.kits.manage'], ['products.manage', 'prices.view', 'events.profit.view', 'technicians.view', 'inventory.adjustments.approve', 'inventory.import']],
            'tecnico' => ['technician', ['events.view_assigned', 'events.sheet.view', 'mobile.receive', 'mobile.correct_own'], ['events.view', 'inventory.view', 'mobile.override', 'technicians.pay']],
            'supervision' => ['operations_supervisor', ['events.supervise', 'checklists.view', 'compliance.documents.view'], ['mobile.record', 'events.preparation.quantities', 'prices.view', 'users.update']],
            'caja' => ['cashier', ['sales.record_own', 'sales.view_own', 'prices.view'], ['sales.manage', 'sales.price.override', 'sales.catalog.capture', 'sales.correct', 'sales.locations.all', 'sales.discounts.authorize', 'inventory.view']],
            'sucursal' => ['branch_manager', ['inventory.view', 'inventory.capture.receive', 'employees.view', 'sales.view'], ['sales.record_own', 'sales.locations.all', 'technicians.view', 'permissions.assign']],
            'finanzas' => ['finance_manager', ['technicians.view', 'technicians.pay', 'technicians.reconcile', 'events.profit.view', 'sales.view'], ['events.prepare', 'mobile.receive', 'inventory.dispatch', 'permissions.assign', 'technicians.reverse']],
            'cliente' => ['customer', [], ['dashboard.view', 'events.view', 'commercial.view_all', 'sales.record_own']],
            'distribuidor' => ['distributor', [], ['commercial.view_all', 'commercial.finance', 'commercial.report', 'inventory.view']],
            'organizador' => ['event_organizer', [], ['events.view', 'events.manage', 'events.profit.view', 'commercial.view_all']],
        ];
    }

    #[DataProvider('matrix')]
    public function test_role_allows_its_faculties_and_denies_other_functions(string $key, array $allowed, array $denied): void
    {
        $this->seed(MissingRolesSeeder::class);
        $user = $this->person($key);
        $auth = app(AuthorizationService::class);
        foreach ($allowed as $permission) {
            $this->assertTrue($auth->allows($user, $permission), $key.': '.$permission);
        }
        foreach ($denied as $permission) {
            $this->assertFalse($auth->allows($user, $permission), $key.': '.$permission);
        }
        $expectedModules = match ($key) {
            'root', 'general_admin' => array_keys(config('authorization.navigation')),
            'event_coordinator' => ['event-operations', 'events', 'employees', 'packages', 'products', 'equipment'],
            'warehouse_manager' => ['event-operations', 'events', 'inventory', 'capture', 'adjustments', 'purchases', 'products', 'equipment'],
            'technician' => ['event-operations', 'earnings', 'assigned', 'capture'],
            'operations_supervisor' => ['event-operations', 'earnings', 'assigned'],
            'cashier' => ['cashier'],
            'branch_manager' => ['employees', 'inventory', 'capture', 'cashier', 'sales', 'products'],
            'finance_manager' => ['technician-payments', 'commercial', 'cashier', 'purchases', 'sales', 'products', 'audit'],
            default => [],
        };
        $contract = $auth->contract($user);
        $this->assertCount(1, $contract['roles']);
        $this->assertEqualsCanonicalizing($expectedModules, array_column($contract['modules'], 'id'), $key.': módulos del contrato');
        foreach (CanonicalRoles::definitions() as $definition) {
            $this->assertEmpty(array_diff($definition['permissions'], array_keys(PermissionCatalog::all())));
        }
        if (in_array($key, ['customer', 'distributor', 'event_organizer'], true)) {
            $this->actingAs($user, 'web')->get('/authorization')->assertForbidden();
            $this->actingAs($user, 'api')->getJson('/api/technician-payments')->assertForbidden();
        }
    }

    public function test_scoped_branch_permissions_do_not_become_global_and_denials_still_win(): void
    {
        $this->seed(MissingRolesSeeder::class);
        $user = $this->person('branch_manager', 'sale_location', 101);
        $auth = app(AuthorizationService::class);
        $this->assertTrue($auth->allows($user, 'inventory.view', new AccessContext('sale_location', 101)));
        $this->assertFalse($auth->allows($user, 'inventory.view', new AccessContext('sale_location', 102)));
        $this->assertFalse($auth->allows($user, 'inventory.view'));
        DB::table('user_permission_denials')->insert(['user_id' => $user->id, 'permission' => 'inventory.view']);
        $this->assertFalse($auth->allows($user, 'inventory.view', new AccessContext('sale_location', 101)));
    }

    public function test_template_upgrade_adds_known_missing_permissions_but_preserves_customizations_and_assignments(): void
    {
        $this->seed(MissingRolesSeeder::class);
        $finance = Role::where('canonical_key', 'finance_manager')->firstOrFail();
        $previous = ['commercial.view_all', 'commercial.report', 'commercial.finance', 'purchases.view', 'finance.dashboard.view', 'finance.reports.view', 'audit.view'];
        DB::table('role_permissions')->where('role_id', $finance->id)->delete();
        foreach ($previous as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $finance->id, 'permission' => $permission]);
        }
        $custom = Role::where('canonical_key', 'event_coordinator')->firstOrFail();
        DB::table('role_permissions')->where('role_id', $custom->id)->delete();
        DB::table('role_permissions')->insert(['role_id' => $custom->id, 'permission' => 'events.view']);
        $user = $this->person('finance_manager');
        DB::table('user_permission_denials')->insert(['user_id' => $user->id, 'permission' => 'technicians.pay']);
        $assignments = DB::table('authorization_role_assignments')->get()->toJson();
        $users = DB::table('users')->get()->toJson();
        $this->seed(RolePermissionsSeeder::class);
        $snapshot = DB::table('role_permissions')->orderBy('id')->get()->toJson();
        $this->seed(RolePermissionsSeeder::class);
        $this->assertSame($snapshot, DB::table('role_permissions')->orderBy('id')->get()->toJson());
        $this->assertSame($assignments, DB::table('authorization_role_assignments')->get()->toJson());
        $this->assertSame($users, DB::table('users')->get()->toJson());
        $this->assertSame(['events.view'], DB::table('role_permissions')->where('role_id', $custom->id)->pluck('permission')->all());
        $this->assertTrue(app(AuthorizationService::class)->allows($user, 'technicians.view'));
        $this->assertFalse(app(AuthorizationService::class)->allows($user, 'technicians.pay'));
    }

    public function test_general_administrator_uses_explicit_cashier_permissions_and_revocation_takes_effect(): void
    {
        $this->seed(MissingRolesSeeder::class);
        $user = $this->person('general_admin');
        $location = InventoryData::insert('inventory_locations', ['name' => 'Sucursal de prueba', 'code' => 'MATRIX', 'type' => 'stand']);
        app(\App\Services\Cashier\PosAccess::class)->authorize($user, 'sales.discounts.authorize');
        app(SaleCorrectionService::class)->authorize($user);
        $this->assertTrue(app(CashierService::class)->locations($user)->where('id', $location)->exists());
        $this->actingAs($user, 'api')->getJson('/api/technician-payments')->assertOk();
        DB::table('user_permission_denials')->insert(['user_id' => $user->id, 'permission' => 'sales.discounts.authorize']);
        $this->expectException(HttpException::class);
        app(\App\Services\Cashier\PosAccess::class)->authorize($user, 'sales.discounts.authorize');
    }

    public function test_finance_can_view_payments_but_cannot_pay_itself_or_prepare_inventory(): void
    {
        $this->seed(MissingRolesSeeder::class);
        $user = $this->person('finance_manager');
        $employee = InventoryData::insert('employees', ['name' => 'Finanzas ficticio', 'email' => $user->email, 'phone' => $user->phone, 'salary' => '0', 'user_id' => $user->id]);
        $this->actingAs($user, 'api')->getJson('/api/technician-payments')->assertOk();
        $this->actingAs($user, 'web')->get('/authorization')->assertForbidden();
        try {
            app(EarningsService::class)->pay($user, ['employee_id' => $employee]);
            $this->fail('Own payment must be rejected before allocating money.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
            $this->assertDatabaseCount('technician_payments', 0);
        }
    }

    public function test_finance_can_register_a_payment_to_another_employee_and_replay_it_without_duplicates(): void
    {
        $this->seed(MissingRolesSeeder::class);
        $user = $this->person('finance_manager');
        $employee = InventoryData::insert('employees', ['name' => 'Técnico ficticio', 'email' => 'tecnico@example.test', 'phone' => '3125550124', 'salary' => '0']);
        $event = Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'Evento de matriz', 'phone' => '3125550125', 'event_address' => 'Salón ficticio']);
        $event->employees()->attach($employee, ['salary' => '100']);
        $this->actingAs($user, 'api')->postJson('/api/technician-payments/compensation/'.$employee.'/'.$event->id, ['base' => '100', 'version' => 0])->assertOk();
        $payload = ['employee_id' => $employee, 'idempotency_key' => (string) Str::uuid(), 'paid_on' => now()->toDateString(), 'method' => 'transfer', 'allocations' => [['event_id' => $event->id, 'amount' => '50']]];
        $this->postJson('/api/technician-payments/payments', $payload)->assertSuccessful();
        $this->postJson('/api/technician-payments/payments', $payload)->assertSuccessful();
        $this->assertDatabaseCount('technician_payments', 1);
        $this->assertDatabaseHas('technician_payments', ['employee_id' => $employee, 'amount_cents' => 5000, 'created_by' => $user->id]);
    }
}
