<?php

// Explicitly opt in. This creates and removes only a new synthetic local database.
if (getenv('PSR_AUTH_MYSQL_REHEARSAL') !== '1') {
    throw new RuntimeException('Set PSR_AUTH_MYSQL_REHEARSAL=1 for a disposable local MySQL rehearsal.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AssignmentAdministration;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

$original = DB::getDefaultConnection();
$connection = DB::connection()->getConfig();
if (! app()->environment('local') || $connection['driver'] !== 'mysql' || ! in_array($connection['host'], ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Only local MySQL is allowed.');
}
$pdo = DB::connection()->getPdo();
$version = $pdo->query('SELECT VERSION()')->fetchColumn();
$name = 'psr_auth_f1_'.bin2hex(random_bytes(8));
$pdo->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$assert = function (bool $condition, string $message) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
try {
    config(['database.connections.phase1_rehearsal' => array_replace($connection, ['name' => 'phase1_rehearsal', 'url' => null, 'database' => $name, 'prefix' => '']), 'cache.default' => 'array', 'session.driver' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
    DB::setDefaultConnection('phase1_rehearsal');
    $assert(DB::connection()->getDatabaseName() === $name, 'Wrong test database.');
    $assert(DB::connection()->getName() === 'phase1_rehearsal', 'Wrong connection name; Eloquent must not resolve another database.');
    $assert(Role::query()->getConnection()->getName() === 'phase1_rehearsal' && User::query()->getConnection()->getDatabaseName() === $name, 'Models are not isolated.');
    Schema::create('roles', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('description')->nullable();
        $t->boolean('active')->default(true);
        $t->boolean('permissions_configured')->default(false);
        $t->timestamps();
    });
    Schema::create('users', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('email')->unique();
        $t->string('phone');
        $t->string('password');
        $t->foreignId('role_id')->nullable()->constrained('roles');
        $t->string('status')->default('active');
        $t->timestamp('email_verified_at')->nullable();
        $t->rememberToken();
        $t->timestamps();
    });
    Schema::create('user_role', function (Blueprint $t) {
        $t->foreignId('user_id')->constrained('users');
        $t->foreignId('role_id')->constrained('roles');
        $t->timestamps();
    });
    Schema::create('permissions', function (Blueprint $t) {
        $t->string('name')->primary();
        $t->string('module');
        $t->boolean('sensitive')->default(false);
    });
    Schema::create('role_permissions', function (Blueprint $t) {
        $t->id();
        $t->foreignId('role_id')->constrained('roles');
        $t->string('permission');
        $t->foreign('permission')->references('name')->on('permissions');
        $t->unique(['role_id', 'permission']);
    });
    foreach (['inventory_permissions', 'user_permission_denials'] as $table) {
        Schema::create($table, function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users');
            $t->string('permission');
            $t->unique(['user_id', 'permission']);
        });
    }
    Schema::create('inventory_locations', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('type');
        $t->boolean('active')->default(true);
    });
    Schema::create('inventory_audits', function (Blueprint $t) {
        $t->id();
        $t->foreignId('actor_id')->constrained('users');
        $t->string('action');
        $t->string('entity_type');
        $t->unsignedBigInteger('entity_id');
        $t->json('new_values')->nullable();
        $t->json('old_values')->nullable();
        $t->string('ip')->nullable();
        $t->text('user_agent')->nullable();
        $t->uuid('request_id')->nullable();
        $t->timestamp('created_at')->nullable();
    });
    $admin = Role::create(['name' => 'admin']);
    $old = User::factory()->create(['role_id' => $admin->id, 'phone' => '3125550301']);
    $userColumns = Schema::getColumnListing('users');
    $before = DB::table('users')->orderBy('id')->get($userColumns)->toJson();
    $auth = app(AuthorizationService::class);
    $permissionsBefore = $auth->effective($old);
    $migration = require dirname(__DIR__, 2).'/database/migrations/2027_01_11_000001_extend_scoped_authorization.php';
    $migration->up();
    $assert($before === DB::table('users')->orderBy('id')->get($userColumns)->toJson(), 'Existing identity changed.');
    $assert($permissionsBefore === $auth->effective($old), 'Legacy access changed.');
    app(Database\Seeders\AuthorizationSeeder::class)->run();
    $roles = DB::table('roles')->orderBy('id')->get()->toJson();
    app(Database\Seeders\AuthorizationSeeder::class)->run();
    $assert($roles === DB::table('roles')->orderBy('id')->get()->toJson(), 'Role seeding is not idempotent.');
    $assert(DB::table('roles')->whereNotNull('canonical_key')->count() === 12, 'Logical catalog is incomplete.');
    $assert($before === DB::table('users')->orderBy('id')->get($userColumns)->toJson(), 'Seeding changed accounts.');
    $assert($permissionsBefore === $auth->effective($old), 'Seeding expanded legacy privileges.');
    $root = User::factory()->create(['role_id' => Role::where('canonical_key', 'root')->value('id'), 'phone' => '3125550302']);
    $person = User::factory()->create(['role_id' => Role::where('canonical_key', 'customer')->value('id'), 'phone' => '3125550303']);
    $service = app(AssignmentAdministration::class);
    $grant = function ($key, $extra = []) use ($service, $person, $root) {
        return $service->grant($root, $person, array_replace(['kind' => 'role', 'role_id' => Role::where('canonical_key', $key)->value('id'), 'scope_type' => 'global', 'reason' => 'Ensayo MySQL sintético', 'request_id' => (string) Str::uuid()], $extra));
    };
    $technician = $grant('technician');
    $grant('cashier');
    $service->activate($root, $person, 'Activación sintética explícita');
    $assert($auth->allows($person, 'mobile.receive') && $auth->allows($person, 'sales.record_own'), 'Combined functions failed.');
    $service->revoke($root, $person, 'role', $technician['id'], 'Revocación sintética parcial');
    $assert(! $auth->allows($person, 'mobile.receive') && $auth->allows($person, 'sales.record_own'), 'Revocation lost the other role or restored a revoked one.');
    $assignmentSnapshot = DB::table('authorization_role_assignments')->orderBy('id')->get()->toJson();
    app(Database\Seeders\AuthorizationSeeder::class)->run();
    $assert($assignmentSnapshot === DB::table('authorization_role_assignments')->orderBy('id')->get()->toJson(), 'Seeding modified assignments.');
    $report = ['engine' => $version, 'database_scope' => 'disposable synthetic database only', 'migration' => 'passed', 'existing_identity_unchanged' => true, 'legacy_permissions_unchanged' => true, 'twelve_logical_roles' => true, 'seeding_repeated_without_changes' => true, 'multiple_roles' => true, 'partial_revocation' => true, 'business_database_modified' => false];
} finally {
    DB::disconnect('phase1_rehearsal');
    DB::setDefaultConnection($original);
    $pdo->exec('DROP DATABASE `'.$name.'`');
}
$report['temporary_database_removed'] = true;
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
