<?php

// Explicitly opt in. This creates and removes only a new synthetic local database.
if (getenv('PSR_ACCESS_PHASE2_MYSQL_REHEARSAL') !== '1') {
    throw new RuntimeException('Set PSR_ACCESS_PHASE2_MYSQL_REHEARSAL=1 for a disposable local MySQL rehearsal.');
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
$name = 'psr_auth_f2_'.bin2hex(random_bytes(8));
$pdo->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$assert = function (bool $condition, string $message) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
try {
    config(['database.connections.phase2_rehearsal' => array_replace($connection, ['name' => 'phase2_rehearsal', 'url' => null, 'database' => $name, 'prefix' => '']), 'cache.default' => 'array', 'session.driver' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
    DB::setDefaultConnection('phase2_rehearsal');
    $assert(DB::connection()->getDatabaseName() === $name, 'Wrong test database.');
    $assert(Role::query()->getConnection()->selectOne('SELECT DATABASE() AS database_name')->database_name === $name, 'Eloquent PDO database mismatch.');
    $assert(DB::connection()->getName() === 'phase2_rehearsal', 'Wrong connection name; Eloquent must not resolve another database.');
    $assert(Role::query()->getConnection()->getName() === 'phase2_rehearsal' && User::query()->getConnection()->getDatabaseName() === $name, 'Models are not isolated.');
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
    // Additional existing relations needed by the administrative projection; synthetic only.
    Schema::create('authorization_scopes', function (Blueprint $t) {
        $t->id();
        $t->foreignId('user_id')->constrained('users');
        $t->string('kind');
        $t->unsignedBigInteger('resource_id');
        $t->unique(['user_id', 'kind', 'resource_id']);
    });
    Schema::create('employees', function (Blueprint $t) {
        $t->id();
        $t->foreignId('user_id')->nullable()->constrained('users');
        $t->string('name')->nullable();
    });
    Schema::create('clients', function (Blueprint $t) {
        $t->id();
        $t->string('name');
    });
    Schema::create('website_customer_links', function (Blueprint $t) {
        $t->id();
        $t->foreignId('user_id')->unique()->constrained('users');
        $t->foreignId('client_id')->constrained('clients');
        $t->foreignId('granted_by')->constrained('users');
        $t->timestamps();
    });
    Schema::create('commercial_accounts', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('type');
    });
    Schema::create('commercial_members', function (Blueprint $t) {
        $t->id();
        $t->foreignId('user_id')->constrained('users');
        $t->foreignId('account_id')->constrained('commercial_accounts');
        $t->boolean('active')->default(true);
    });
    $phase2 = require dirname(__DIR__, 2).'/database/migrations/2027_01_12_000001_create_access_invitations.php';
    $phase2->up();
    $assert((int) $person->fresh()->session_version === 0, 'Migration changed the session epoch.');
    $editor = app(App\Services\Authorization\UserAccessEditor::class);
    $input = ['name' => $person->name, 'email' => $person->email, 'phone' => $person->phone, 'status' => 'active', 'employee_id' => null, 'reason' => 'Ensayo sintético fase dos', 'grants' => [['kind' => 'role', 'role_id' => Role::where('canonical_key', 'technician')->value('id'), 'scope_type' => 'global', 'request_id' => (string) Str::uuid()]]];
    $count = DB::table('authorization_role_assignments')->count();
    $preview = $editor->preview($root, $person, $input);
    $assert(DB::table('authorization_role_assignments')->count() === $count, 'Preview persisted assignments.');
    $assert(DB::table('inventory_audits')->where('action', 'authorization_access_applied')->count() === 0, 'Preview persisted confirmation.');
    $input['review_token'] = $preview['review_token'];
    $editor->save($root, $person, $input);
    $assert($editor->save($root, $person, $input)['replayed'] === true, 'Confirmation replay failed.');
    $assert(DB::table('authorization_role_assignments')->count() === $count + 1, 'Confirmation duplicated assignments.');
    $assert($auth->allows($person, 'mobile.receive') && $auth->allows($person, 'sales.record_own'), 'Phase 2 functions lost.');
    Illuminate\Support\Facades\Notification::fake();
    $invitations = app(App\Services\Authorization\AccessInvitations::class);
    $invitation = $invitations->issue($root, $person, ['reason' => 'Invitación MySQL ficticia', 'activate_on_accept' => false]);
    $notification = Illuminate\Support\Facades\Notification::sent($person, App\Notifications\AccessInvitation::class)->first();
    $assert($notification !== null, 'Invitation was not delivered after commit.');
    parse_str(parse_url($notification->toMail($person)->actionUrl, PHP_URL_QUERY), $parameters);
    $invitations->accept($invitation['id'], ['token' => $parameters['token'], 'password' => 'SyntheticOnlyPassword123', 'password_confirmation' => 'SyntheticOnlyPassword123']);
    $assert((int) $person->fresh()->session_version === 1, 'Acceptance did not revoke old sessions.');
    $assert(DB::table('access_invitations')->where('id', $invitation['id'])->value('accepted_at') !== null, 'Acceptance was not persisted.');
    $assert(Role::query()->getConnection()->selectOne('SELECT DATABASE() AS database_name')->database_name === $name, 'Model connection escaped.');
    $report = ['phase' => 2, 'engine' => $version, 'database_scope' => 'disposable synthetic database only', 'eloquent_pdo_checked_before_ddl' => true, 'migration' => 'passed', 'legacy_identity_and_access_unchanged' => true, 'preview_rollback' => true, 'confirmation_and_replay' => true, 'two_roles' => true, 'invitation_after_commit' => true, 'invitation_acceptance' => true, 'session_epoch_increment' => true, 'business_database_modified' => false];
} finally {
    DB::disconnect('phase2_rehearsal');
    DB::setDefaultConnection($original);
    $pdo->exec('DROP DATABASE `'.$name.'`');
}
$report['temporary_database_removed'] = true;
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
