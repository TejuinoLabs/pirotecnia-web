<?php

namespace Tests\Integration;

use App\Models\Role;
use App\Models\User;
use App\Services\Packages\PackageEditions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class PackagePublicationMysqlTest extends TestCase
{
    public function test_two_editors_publish_only_one_version_of_the_same_draft(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires explicit local MySQL opt-in and pcntl.');
        }
        $database = DisposableMysqlDatabase::create();
        $directory = sys_get_temp_dir().'/psr-package-race-'.Str::uuid();
        mkdir($directory, 0700);
        try {
            $database->activate();
            $database->migrate();
            $role = Role::create(['name' => 'admin']);
            $actors = [User::factory()->create(['role_id' => $role->id, 'phone' => '3125550321']), User::factory()->create(['role_id' => $role->id, 'phone' => '3125550322'])];
            $this->seed(\Database\Seeders\AuthorizationSeeder::class);
            $content = ['kind' => 'custom', 'commercial' => ['name' => 'Servicio sintético', 'summary' => 'Resumen', 'description' => 'Prueba aislada de publicación', 'price' => '1500.00', 'price_mode' => 'fixed', 'public_visible' => false, 'sort_order' => 0], 'requirements' => [], 'options' => []];
            $draft = app(PackageEditions::class)->save($actors[0], null, ['request_id' => (string) Str::uuid(), 'expected_revision' => 0, 'content' => $content]);
            $id = $draft['package']['id'];
            DB::disconnect('mysql');
            $workers = [];
            foreach ($actors as $index => $actor) {
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid);
                if ($pid === 0) {
                    DB::purge('mysql');
                    $deadline = microtime(true) + 5;
                    while (! is_file($directory.'/go') && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    try {
                        app(PackageEditions::class)->publish(User::findOrFail($actor->id), $id, ['request_id' => (string) Str::uuid(), 'expected_revision' => 1]);
                        $result = 200;
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                        $result = $e->getStatusCode();
                    } catch (\Throwable $e) {
                        $result = get_class($e);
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
                        $this->fail('Publication exceeded deadline.');
                    }usleep(10000);
                }$this->assertSame(0, pcntl_wexitstatus($status));
            }
            DB::purge('mysql');
            $results = [];
            foreach (array_keys($actors) as $index) {
                $results[] = json_decode(file_get_contents($directory.'/result-'.$index), true);
            }sort($results);
            $this->assertSame([200, 409], $results);
            $this->assertDatabaseCount('package_versions', 1);
            $this->assertDatabaseHas('package_versions', ['package_id' => $id, 'status' => 'published']);
            $this->assertDatabaseCount('inventory_movements', 0);
        } finally {
            $database->drop();
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }rmdir($directory);
        }
    }
}
