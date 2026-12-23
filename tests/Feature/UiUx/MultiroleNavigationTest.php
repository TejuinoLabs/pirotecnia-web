<?php

namespace Tests\Feature\UiUx;

use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Panel\PanelNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MultiroleNavigationTest extends TestCase
{
    use RefreshDatabase;

    public static function responsibilities(): array
    {
        return [
            'warehouse technician' => [['warehouse_manager', 'technician']],
            'technician cashier' => [['technician', 'cashier']],
            'warehouse cashier' => [['warehouse_manager', 'cashier']],
            'coordinator technician' => [['operations_manager', 'technician']],
            'branch cashier' => [['branch_manager', 'cashier']],
            'administrator technician' => [['general_admin', 'technician']],
            'employee customer' => [['technician', 'website_customer']],
            'customer distributor' => [['website_customer', 'commercial_partner']],
            'customer organizer' => [['website_customer', 'event_organizer']],
            'warehouse technician cashier' => [['warehouse_manager', 'technician', 'cashier']],
        ];
    }

    #[DataProvider('responsibilities')]
    public function test_combined_roles_have_unique_reachable_navigation_and_keep_explicit_denials(array $roles): void
    {
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $ids = [];
        foreach ($roles as $name) {
            $role = Role::where('name', $name)->firstOrFail();
            $ids[] = $role->id;
        }
        $user = User::factory()->create(['role_id' => array_shift($ids), 'phone' => '3125550998']);
        foreach ($ids as $id) {
            DB::table('user_role')->insert(['user_id' => $user->id, 'role_id' => $id]);
        }
        $this->actingAs($user);
        $navigation = app(PanelNavigation::class)->build($user, Request::create('/workspace'));
        $items = collect($navigation['groups'])->flatMap(fn ($group) => $group['items']);
        $this->assertSame($items->count(), $items->pluck('href')->unique()->count());
        foreach ($items as $item) {
            $this->get($item['href'])->assertSuccessful();
        }

        // Combining responsibilities cannot bypass an explicit independent denial.
        DB::table('user_permission_denials')->insert(['user_id' => $user->id, 'permission' => 'users.view']);
        $this->assertFalse(app(AuthorizationService::class)->allows($user->fresh(), 'users.view'));
    }
}
