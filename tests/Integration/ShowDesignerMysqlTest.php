<?php

namespace Tests\Integration;

use App\Models\Role;
use App\Models\User;
use App\Services\Shows\ShowDesigner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class ShowDesignerMysqlTest extends TestCase
{
    public function test_concurrent_editors_preserve_one_revision_without_operational_writes(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires explicit local MySQL opt-in and pcntl.');
        }
        $database = DisposableMysqlDatabase::create();
        $directory = sys_get_temp_dir().'/psr-show-race-'.Str::uuid();
        mkdir($directory, 0700);
        try {
            $database->activate();
            $database->migrate();
            $role = Role::create(['name' => 'admin']);
            $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550621']);
            $this->seed(\Database\Seeders\AuthorizationSeeder::class);
            $design = app(ShowDesigner::class)->create($actor, ['request_id' => (string) Str::uuid(), 'name' => 'Diseño sintético']);
            DB::disconnect('mysql');
            $workers = [];
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid);
                if ($pid === 0) {
                    DB::purge('mysql');
                    $deadline = microtime(true) + 5;
                    while (! is_file($directory.'/go') && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    try {
                        $doc = $design['document'];
                        $doc['name'] = 'Editor '.$index;
                        app(ShowDesigner::class)->save(User::findOrFail($actor->id), $design['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc]);
                        $result = 'saved';
                    } catch (HttpException $error) {
                        $result = (string) $error->getStatusCode();
                    } catch (\Throwable $error) {
                        $result = get_class($error);
                    }
                    file_put_contents($directory.'/result-'.$index, $result);
                    exit(0);
                }
                $workers[] = $pid;
            }
            touch($directory.'/go');
            foreach ($workers as $pid) {
                $deadline = microtime(true) + 20;
                while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                    if (microtime(true) > $deadline) {
                        posix_kill($pid, SIGKILL);
                        pcntl_waitpid($pid, $status);
                        $this->fail('Concurrent save exceeded deadline.');
                    }
                    usleep(10000);
                }
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            DB::purge('mysql');
            $results = [file_get_contents($directory.'/result-0'), file_get_contents($directory.'/result-1')];
            sort($results);
            $this->assertSame(['409', 'saved'], $results);
            $this->assertDatabaseCount('show_design_versions', 2);
            $this->assertDatabaseHas('show_designs', ['id' => $design['id'], 'revision' => 2]);
            $this->assertDatabaseCount('show_design_tracks', 1);
            foreach (['sales', 'inventory_movements', 'requirement_allocations', 'event_physical_preparation_items'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
        } finally {
            $database->drop();
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
