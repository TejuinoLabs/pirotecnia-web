<?php

/** Test-only bootstrap. Never loads this repository's .env or cached configuration. */
function earningsBridgeApplication(): \Illuminate\Foundation\Application
{
    $database = getenv('DB_DATABASE');
    if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
        || ! is_string($database) || ! preg_match('~^/tmp/psr-earnings-[a-zA-Z0-9_-]+\.sqlite$~D', $database)
        || is_link($database) || (file_exists($database) && realpath($database) !== '/private'.$database && realpath($database) !== $database)) {
        throw new RuntimeException('Bridge requires testing and an isolated /tmp/psr-earnings-*.sqlite database.');
    }
    if (file_exists('/tmp/psr-earnings-no-cached-config.php') || file_exists('/tmp/psr-earnings-no-cached-routes.php') || file_exists('/tmp/psr-earnings-bridge-nonexistent.env')) {
        throw new RuntimeException('Bridge isolation sentinel paths must not exist.');
    }
    putenv('APP_CONFIG_CACHE=/tmp/psr-earnings-no-cached-config.php');
    putenv('APP_ROUTES_CACHE=/tmp/psr-earnings-no-cached-routes.php');
    require_once dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->useEnvironmentPath('/tmp')->loadEnvironmentFrom('psr-earnings-bridge-nonexistent.env');
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $app['config']->set([
        'app.env' => 'testing', 'app.debug' => false, 'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
        'app.url' => 'http://127.0.0.1:8765', 'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $database,
        'cache.default' => 'array', 'session.driver' => 'array', 'queue.default' => 'sync',
        'mail.default' => 'array', 'logging.default' => 'errorlog',
        'filesystems.default' => 'local', 'filesystems.disks.local.root' => '/tmp/psr-earnings-bridge-files',
    ]);
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Notification::fake();
    \Illuminate\Support\Facades\Mail::fake();
    \Illuminate\Support\Facades\Queue::fake();

    return $app;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $app = earningsBridgeApplication();
    $database = getenv('DB_DATABASE');
    if (file_exists($database)) {
        throw new RuntimeException('Use a new database filename; the seed never overwrites a database.');
    }
    touch($database);
    \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
    \App\Models\Role::firstOrCreate(['name' => 'admin']);
    \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => \Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
    $admin = \App\Models\User::factory()->create(['name' => 'Bridge admin', 'email' => 'bridge-admin@example.test', 'phone' => '3120010001', 'role_id' => \App\Models\Role::where('name', 'admin')->value('id')]);
    $employees = [];
    foreach (['a', 'b'] as $index => $suffix) {
        $user = \App\Models\User::factory()->create(['name' => 'Bridge employee '.$suffix, 'email' => 'bridge-employee-'.$suffix.'@example.test', 'phone' => '312001000'.($index + 2), 'role_id' => \App\Models\Role::where('name', 'technician')->value('id')]);
        $employees[$suffix] = \App\Services\Inventory\InventoryData::insert('employees', ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'user_id' => $user->id, 'salary' => '0']);
    }
    app(\App\Services\Technicians\ReconciliationService::class)->rate($admin, $employees['a'], ['base' => '1200', 'allowance' => '300', 'version' => 0]);
    $event = \App\Models\Event::create(['date' => '2026-12-22', 'event_date' => '2026-12-20 20:00:00', 'client_name' => 'Bridge earnings event', 'event_address' => 'Test fixture Colima', 'phone' => '3120010000']);
    $event->employees()->attach(array_values($employees));
    // Assign before the fixture's event date, then restore the clock before confirming/payment tests.
    $previousClock = \Carbon\CarbonImmutable::getTestNow();
    \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-19 12:00:00', config('mobile.event_timezone')));
    try {
        app(\App\Services\Technicians\AssignmentProposals::class)->snapshotNew($event->id, array_values($employees));
        $proposal = \Illuminate\Support\Facades\DB::table('employee_event')->where('event_id', $event->id)->where('employee_id', $employees['a'])->first();
        if (app(\App\Services\Technicians\EarningsService::class)->money((string) $proposal->salary, 'salary') !== 120000 || (int) $proposal->allowance_cents !== 30000) {
            throw new RuntimeException('The real assignment default snapshot did not match the configured fixture rate.');
        }
    } finally {
        \Carbon\CarbonImmutable::setTestNow($previousClock);
    }
    $ledger = app(\App\Services\Technicians\EarningsService::class);
    $ledger->configure($admin, $employees['a'], $event->id, ['base' => '1200', 'allowance' => '300', 'version' => 0]);
    $ledger->configure($admin, $employees['b'], $event->id, ['base' => '800', 'allowance' => '100', 'version' => 0]);
    $event->forceFill(['status' => 'closed'])->save();
    $other = \App\Models\Event::create(['date' => '2026-12-22', 'event_date' => now(config('mobile.event_timezone'))->addYear()->format('Y-m-d').' 20:00:00', 'client_name' => 'Bridge separate proposed event', 'event_address' => 'Separate test fixture', 'phone' => '3120010000']);
    $other->employees()->attach($employees['a'], ['salary' => '500.00', 'allowance_cents' => 0]);
    echo json_encode(['event_id' => $event->id, 'other_event_id' => $other->id, 'employee_a_id' => $employees['a'], 'employee_b_id' => $employees['b'], 'admin_id' => $admin->id], JSON_THROW_ON_ERROR).PHP_EOL;
}
