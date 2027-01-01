<?php

namespace Tests\Integration;

use App\Models\ProductVisualEffect;
use App\Models\Role;
use App\Models\User;
use App\Services\Shows\Effects\EffectBuilder;
use App\Services\Shows\Effects\EffectDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class EffectBuilderMysqlTest extends TestCase
{
    public function test_concurrent_new_versions_preserve_one_winner_and_the_original_resource(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires local MySQL opt-in and pcntl.');
        }
        $database = DisposableMysqlDatabase::create();
        $directory = sys_get_temp_dir().'/psr-effect-race-'.Str::uuid();
        mkdir($directory, 0700);
        try {
            $database->activate();
            $database->migrate();
            config(['filesystems.disks.local' => ['driver' => 'local', 'root' => $directory.'/media', 'throw' => true]]);
            Storage::forgetDisk('local');
            $role = Role::create(['name' => 'admin']);
            $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550643']);
            $this->seed(\Database\Seeders\AuthorizationSeeder::class);
            $body = ['request_id' => (string) Str::uuid(), 'name' => 'Recurso sintético', 'kind' => 'procedural', 'category' => 'genericos', 'product_id' => null, 'anchor_x' => .5, 'anchor_y' => 1, 'default_scale' => 1, 'active' => true, 'config' => EffectDefinition::catalog()['visual_defaults']];
            $initial = app(EffectBuilder::class)->save($actor, $body);
            $id = $initial['id'];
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
                        $input = $body;
                        $input['request_id'] = (string) Str::uuid();
                        $input['base_version'] = 1;
                        $input['config']['seed'] = 500 + $index;
                        app(EffectBuilder::class)->save(User::findOrFail($actor->id), $input, null, ProductVisualEffect::findOrFail($id));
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
                        $this->fail('Version save exceeded deadline.');
                    }
                    usleep(10000);
                }
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            DB::purge('mysql');
            $results = [file_get_contents($directory.'/result-0'), file_get_contents($directory.'/result-1')];
            sort($results);
            $this->assertSame(['409', 'saved'], $results);
            $this->assertDatabaseCount('product_visual_effects', 2);
            $this->assertDatabaseCount('effect_media_files', 2);
            $original = ProductVisualEffect::findOrFail($id);
            $this->assertSame(12345, $original->definition['seed']);
            $this->assertNotNull($original->superseded_by);
            $this->assertDatabaseHas('product_visual_effects', ['id' => $original->superseded_by, 'version' => 2, 'parent_id' => $id]);
            foreach (['inventory_movements', 'sales', 'requirement_allocations', 'event_physical_preparation_items'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
        } finally {
            $database->drop();
            File::deleteDirectory($directory);
        }
    }
}
