<?php

// Explicit opt-in. Uses an empty, disposable schema on local MySQL; never the operational schema.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (getenv('PSR_COUNT_MYSQL_PROBE') !== '1') {
    throw new RuntimeException('Set PSR_COUNT_MYSQL_PROBE=1 for this isolated local probe.');
}
$source = Illuminate\Support\Facades\DB::connection();
$settings = $source->getConfig();
if ($source->getDriverName() !== 'mysql' || ! in_array($settings['host'] ?? '', ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Loopback MySQL required.');
}
$probe = 'codex_count_probe_'.bin2hex(random_bytes(4));
$directory = sys_get_temp_dir().'/'.$probe;
mkdir($directory, 0700);
$cleanupPdo = $source->getPdo();
$source->statement('CREATE DATABASE `'.$probe.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
try {
    config(['app.env' => 'testing', 'database.connections.count_probe' => array_replace($settings, ['database' => $probe, 'name' => 'count_probe']), 'database.default' => 'count_probe', 'cache.default' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
    Illuminate\Support\Facades\DB::setDefaultConnection('count_probe');
    if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== $probe || Illuminate\Support\Facades\Schema::getConnection()->getDatabaseName() !== $probe) {
        throw new RuntimeException('Disposable schema mismatch.');
    }
    // Clone structures only. Avoid migrations whose runner may reset the default connection.
    $isolated = Illuminate\Support\Facades\DB::connection('count_probe');
    $isolated->statement('SET FOREIGN_KEY_CHECKS=0');
    foreach ($source->select("SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE'", [$source->getDatabaseName()]) as $table) {
        if (! preg_match('/^[a-zA-Z0-9_]+$/D', $table->table_name)) {
            throw new RuntimeException('Unexpected table identifier.');
        }
        $ddl = array_values((array) $source->selectOne('SHOW CREATE TABLE `'.$table->table_name.'`'))[1];
        $ddl = str_replace('REFERENCES `'.$source->getDatabaseName().'`.', 'REFERENCES `'.$probe.'`.', $ddl);
        $isolated->unprepared($ddl);
    }
    if ($isolated->selectOne('SELECT DATABASE() AS name')->name !== $probe || $isolated->getName() !== 'count_probe' || (new App\Models\User)->getConnection()->getName() !== 'count_probe') {
        throw new RuntimeException('Actual schema mismatch.');
    }

    // Even an accidental explicit mysql alias must resolve to the disposable schema.
    foreach (config('database.connections') as $name => $connection) {
        if (($connection['driver'] ?? '') === 'mysql') {
            config(['database.connections.'.$name => array_replace($connection, ['database' => $probe, 'name' => $name])]);
            Illuminate\Support\Facades\DB::purge($name);
        }
    }
    if ((new App\Models\User)->getConnection()->selectOne('SELECT DATABASE() AS name')->name !== $probe) {
        throw new RuntimeException('Model schema mismatch.');
    }
    Illuminate\Support\Facades\DB::table('roles')->insert(['id' => 1, 'name' => 'admin']);
    Illuminate\Support\Facades\DB::table('product_roles')->insert(['id' => 1, 'name' => 'Prueba']);
    Illuminate\Support\Facades\DB::table('inventory_supply_control')->insert(['id' => 1, 'priority' => 'date_created', 'alert_days' => 7]);
    $actor = App\Models\User::factory()->create(['role_id' => 1, 'phone' => '3120000000']);
    $product = app(App\Services\Inventory\ProductCatalogService::class)->save(['name' => 'Conteo concurrente sintético', 'product_role_id' => 1, 'unit' => 'caja'], $actor->id)['id'];
    $location = App\Services\Inventory\InventoryData::insert('inventory_locations', ['name' => 'Almacén sintético', 'code' => 'PROBE', 'type' => 'warehouse']);
    $worker = <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app=require $argv[1].'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$probe=$argv[2];if(!preg_match('/^codex_count_probe_[a-f0-9]{8}$/D',$probe))exit(3);
$c=Illuminate\Support\Facades\DB::connection()->getConfig();if(!in_array($c['host']??'', ['127.0.0.1','localhost','::1'],true))exit(3);
config(['app.env'=>'testing','database.connections.count_probe'=>array_replace($c,['database'=>$probe,'name'=>'count_probe']),'database.default'=>'count_probe','cache.default'=>'array','queue.default'=>'sync','mail.default'=>'array']);Illuminate\Support\Facades\DB::setDefaultConnection('count_probe');
if(Illuminate\Support\Facades\DB::connection()->getDatabaseName()!==$probe)exit(3);
[$directory,$stage,$name,$actor,$key]=array_slice($argv,3);$payload=json_decode(file_get_contents($directory.'/'.$stage.'-'.$name.'.json'),true,512,JSON_THROW_ON_ERROR);
file_put_contents($directory.'/'.$stage.'-'.$name.'.ready','ready');$deadline=microtime(true)+15;while(!is_file($directory.'/'.$stage.'.go')){if(microtime(true)>$deadline)exit(4);usleep(2000);}
try{app(App\Services\Inventory\IdempotencyService::class)->run((int)$actor,$key,'inventory:count',$payload,fn()=>app(App\Services\Inventory\InventoryMovementService::class)->count($payload,(int)$actor));echo 'committed';}
catch(App\Services\Inventory\InventoryException $e){echo 'rejected:'.$e->errorCode;}
catch(Throwable $e){echo 'error:'.get_class($e);exit(5);}
WORKER;
    file_put_contents($directory.'/worker.php', $worker);
    foreach (['conflict', 'retry'] as $stage) {
        $balance = Illuminate\Support\Facades\DB::table('inventory_balances')->where('product_id', $product)->where('location_id', $location)->first();
        $version = app(App\Services\Inventory\PhysicalCountContext::class)->version(App\Models\Product::findOrFail($product), $balance, $location);
        $processes = [];
        foreach (['one', 'two'] as $name) {
            $payload = ['product_id' => $product, 'location_id' => $location, 'expected_quantity' => (float) ($balance->quantity ?? 0), 'expected_version' => $version, 'quantity' => $stage === 'retry' ? 9 : ($name === 'one' ? 3 : 4), 'purpose' => 'correction', 'notes' => ''];
            file_put_contents($directory.'/'.$stage.'-'.$name.'.json', json_encode($payload, JSON_THROW_ON_ERROR));
            $key = $stage === 'retry' ? 'same-count-retry' : 'count-'.$name;
            $processes[$name] = new Symfony\Component\Process\Process([PHP_BINARY, $directory.'/worker.php', getcwd(), $probe, $directory, $stage, $name, (string) $actor->id, $key]);
            $processes[$name]->setTimeout(25);
            $processes[$name]->start();
        }
        $deadline = microtime(true) + 15;
        while (! is_file($directory.'/'.$stage.'-one.ready') || ! is_file($directory.'/'.$stage.'-two.ready')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Workers failed to reach the test barrier.');
            }
            usleep(2000);
        }
        touch($directory.'/'.$stage.'.go');
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $results[] = trim($process->getOutput());
        }
        sort($results);
        $expected = $stage === 'conflict' ? ['committed', 'rejected:INVENTORY_COUNT_CONFLICT'] : ['committed', 'committed'];
        if ($results !== $expected) {
            throw new RuntimeException('Unexpected worker results: '.implode(', ', $results));
        }
        $count = $stage === 'conflict' ? 1 : 2;
        if (Illuminate\Support\Facades\DB::table('inventory_movements')->count() !== $count || Illuminate\Support\Facades\DB::table('inventory_audits')->where('action', 'inventory_count')->count() !== $count) {
            throw new RuntimeException('Duplicate ledger or count audit.');
        }
        echo 'PASS MySQL concurrent '.$stage.': '.implode(', ', $results)."; ledger and audit intact.\n";
    }
} finally {
    foreach ($processes ?? [] as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
    $cleanupPdo->exec('DROP DATABASE `'.$probe.'`');
    foreach (glob($directory.'/*') as $file) {
        unlink($file);
    }
    rmdir($directory);
}
