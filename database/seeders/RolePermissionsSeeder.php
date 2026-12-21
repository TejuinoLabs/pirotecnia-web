<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Services\Authorization\CanonicalRoles;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Explicit opt-in upgrade of untouched templates; never reconstruct customized grants. */
class RolePermissionsSeeder extends Seeder
{
    // SHA-256 of sorted permission arrays shipped before this matrix revision (2026-12-18).
    private const PREVIOUS_TEMPLATES = [
        'root' => ['042c6e97844630bd2baca7aa0461abdcae41e86137a526d4005934ca3d46ddee', '46a8a50d5d689aa0836ed56d0052205a866f79ab6880b1ae55cdef67d1988754', 'f642f975c12224c3027198544af2c1b15a6e3d83eb3fee773652d81b4224fa3b', '7ac18c4008f2752a101da53d42e0faf103245e5aa79cbe1d88ddf01a6a84e9fd'],
        'general_admin' => ['973fb0858d9bb23f1bb8b9fbb1f3326b03b41dea5eb7a31375cffed743904a0b', 'f8b6315243e3452aacf5485c783ff2c07935731e586ae6eefc1d07c67a468409', '3f8a7e3dcef04b298d055c0e79403fbcc7742b60214d25cff3bc53bc5e215442', 'cd140b39d6454fa98a4b4b4cdd4f27680f04e10be82aefa0de27d39a88affac2'],
        'event_coordinator' => ['2c9c08dc985bba5932204e2d0994ae47f3e0e34d949d36cffb8d1ecab4ed90ce', '25f142887214bab041c427ddce549403a03b102e3a3892b9b834d85ab478cee3', '78496f6bb9ee2ffc778dc0a7c1da8f43e04d12578698b08e7216741320b8c695'],
        'warehouse_manager' => ['5034cd9d61a92ca982759dc95f4b1359d797f32e93de1872e9c4657b559754bb', 'f1dfcca9ccf184a9a16a1f9b115428d5ae587dc5807cb04a1a0e4520c403d26f', '25982e5413bb269e16970b7f9ac5ba045b4faccb9e667fb59c4c0844ddd2e909'],
        'technician' => ['652664b120a27dca220238f03db7fe5b45764c85135d9ca24a29a3e28e423368'],
        'operations_supervisor' => ['ae49b784647c65b9baba3fad586bbe540a05f65e29d22681fd834dd1bd28044b', '4084d1a1ceccaed27bf48df8630f56528cc3f49e0827a735490e233d8aa1a712'],
        'cashier' => ['5a0b002ae3f8df42f8962e862d40f83c9844d6b458b7bf7368abeddfdeb6d1b6', '99ecb61511f03cab24afbe436ea41978d5defd168d14555d4d9f86608c608f1d', '99d92d52f897dc25ad37abfa7e6a6cee2788242c9018fe5002190cbc0805d73d', 'e005d8002874d3cbf548dc48af91aead4e0a41fe035e62266dad495781f51e41'],
        'branch_manager' => ['c1fbfe010146f2e026de78e7998961b9e73d3321544c88cb4ebc85863b183717', '9fb0289fe093fab7682945830cc5d0d459afe18cc6714b74b213c20300f2e111', '95bf3738ae95e08ccee786b7132dcadb03bd578f11903e8bfbe553b9d439aa0f', 'cdb537b2b6929c5d582973595f707a7cc96415c491a130611125df2c22f24f05'],
        'finance_manager' => ['850bfc453ce3f9060ffeee20f295f7d9c6b819de4868857c5e35058dbd34b2ba', '6c5b43b09980e95aa9d394e6366558d0787ed55e31db4fae5f6a220e0e05dd24', '17145e2ffdfd317da862decc97e395b1dd662770554fca64f4893b017b09594e', '7f66d0e5a14d2c154cbae6044509d214d4a36f27f77c21b3008f8dcdc3cb416d'],
        'customer' => ['4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945'],
        'distributor' => ['4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945'],
        'event_organizer' => ['4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945'],
    ];

    public function run(): void
    {
        $this->call(MissingRolesSeeder::class);
        $updated = 0;
        $review = [];
        DB::transaction(function () use (&$updated, &$review) {
            foreach (CanonicalRoles::definitions() as $key => $definition) {
                $role = Role::where('canonical_key', $key)->lockForUpdate()->firstOrFail();
                $current = DB::table('role_permissions')->where('role_id', $role->id)->orderBy('permission')->pluck('permission')->all();
                $missing = array_diff($definition['permissions'], $current);
                if (! $missing || ! $role->active) {
                    continue;
                }
                if (! $role->permissions_configured || ! in_array(hash('sha256', json_encode($current, JSON_THROW_ON_ERROR)), self::PREVIOUS_TEMPLATES[$key], true)) {
                    $review[] = $role->name;

                    continue;
                }
                foreach ($missing as $permission) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission' => $permission]);
                }
                // Keep legacy privileges in legacy mode; scoped resolution applies the canonical ceiling.
                $updated++;
            }
        });
        $this->command?->info("Plantillas actualizadas: {$updated}. No se modificaron usuarios, ámbitos ni denegaciones.");
        foreach ($review as $name) {
            $this->command?->warn("Revisión manual: {$name}; se conservaron sus permisos personalizados o heredados.");
        }
    }
}
