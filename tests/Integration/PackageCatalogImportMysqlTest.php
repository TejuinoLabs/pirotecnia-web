<?php

namespace Tests\Integration;

use App\Models\Role;
use App\Models\User;
use App\Services\Packages\PackageCatalogImport;
use App\Services\Packages\PackageCatalogPdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class PackageCatalogImportMysqlTest extends TestCase
{
    public function test_two_simultaneous_imports_cannot_silently_create_the_same_service_twice(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires explicit local MySQL opt-in and pcntl.');
        }
        $database = DisposableMysqlDatabase::create();
        $directory = sys_get_temp_dir().'/psr-catalog-race-'.Str::uuid();
        mkdir($directory, 0700);
        try {
            $database->activate();
            $database->migrate();
            $role = Role::create(['name' => 'admin']);
            $actors = [User::factory()->create(['role_id' => $role->id, 'phone' => '3125550451']), User::factory()->create(['role_id' => $role->id, 'phone' => '3125550452'])];
            $this->seed(\Database\Seeders\AuthorizationSeeder::class);
            $extraction = app(PackageCatalogPdf::class)->parse("PAQUETE PRUEBA\nServicio comercial sintetico.\nCosto $1500.00") + ['pages' => 1];
            $commands = [];
            foreach ($actors as $actor) {
                $id = (string) Str::uuid();
                DB::table('package_catalog_imports')->insert(['id' => $id, 'created_by' => $actor->id, 'sha256' => str_repeat('a', 64), 'filename' => 'Synthetic.pdf', 'document_path' => 'synthetic/not-opened.pdf', 'extraction' => json_encode($extraction, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
                $commands[] = ['actor' => $actor->id, 'id' => $id];
            }
            DB::disconnect('mysql');
            $workers = [];
            foreach ($commands as $index => $command) {
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid);
                if ($pid === 0) {
                    DB::purge('mysql');
                    $deadline = microtime(true) + 5;
                    while (! is_file($directory.'/go') && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    try {
                        app(PackageCatalogImport::class)->confirm(User::findOrFail($command['actor']), $command['id'], ['revision' => 1, 'decisions' => [['index' => 0, 'action' => 'create', 'name' => 'Prueba']]]);
                        $result = 200;
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                        $result = $error->getStatusCode();
                    } catch (\Throwable $error) {
                        $result = get_class($error);
                    }
                    file_put_contents($directory.'/result-'.$index, json_encode($result, JSON_THROW_ON_ERROR));
                    exit(0);
                }$workers[] = $pid;
            }
            touch($directory.'/go');
            $deadline = microtime(true) + 30;
            foreach ($workers as $pid) {
                while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                    if (microtime(true) > $deadline) {
                        posix_kill($pid, SIGKILL);
                        pcntl_waitpid($pid, $status);
                        $this->fail('Import exceeded deadline.');
                    }usleep(10000);
                }$this->assertSame(0, pcntl_wexitstatus($status));
            }
            DB::purge('mysql');
            $results = [];
            foreach (array_keys($commands) as $index) {
                $results[] = json_decode(file_get_contents($directory.'/result-'.$index), true);
            }sort($results);
            $this->assertSame([200, 409], $results);
            $this->assertDatabaseCount('packages', 1);
            $this->assertDatabaseCount('package_versions', 1);
            $this->assertDatabaseCount('inventory_movements', 0);
            $this->assertSame(1, DB::table('package_catalog_imports')->where('status', 'imported')->count());
        } finally {
            $database->drop();
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }rmdir($directory);
        }
    }
}
