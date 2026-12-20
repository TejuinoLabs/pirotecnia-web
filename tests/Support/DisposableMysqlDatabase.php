<?php

namespace Tests\Support;

use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Owns one randomly named schema. Never connects to the configured business database. */
final class DisposableMysqlDatabase
{
    private bool $created = false;

    private function __construct(private array $configuration, private string $name) {}

    public static function create(): self
    {
        $configuration = config('database.connections.mysql');
        if (! app()->environment('testing') || getenv('PSR_RUN_MYSQL_TESTS') !== '1'
            || ! is_array($configuration) || ! empty($configuration['url'])
            || ! in_array($configuration['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true)) {
            throw new RuntimeException('MySQL integration requires explicit opt-in and a local connection without a URL.');
        }
        $configuration['database'] = null;
        $configuration['url'] = null;
        $configuration['strict'] = true;
        unset($configuration['modes']);
        $database = new self($configuration, 'psr_hybrid_test_'.bin2hex(random_bytes(8)));
        $admin = (new MySqlConnector)->connect($configuration);
        $admin->exec('CREATE DATABASE `'.$database->name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $database->created = true;
        $owner = getmypid();
        register_shutdown_function(function () use ($database, $owner) {
            if (getmypid() === $owner) {
                $database->drop();
            }
        });

        return $database;
    }

    public function activate(): void
    {
        $configuration = $this->configuration;
        $configuration['database'] = $this->name;
        config(['database.default' => 'mysql', 'database.connections.mysql' => $configuration, 'passport.connection' => 'mysql']);
        DB::purge('mysql');
        $state = DB::selectOne('SELECT DATABASE() AS name, @@SESSION.sql_mode AS modes');
        if ($state->name !== $this->name || ! str_contains($state->modes, 'ONLY_FULL_GROUP_BY')) {
            throw new RuntimeException('The test schema or strict MySQL mode is not active.');
        }
    }

    public function migrate(): void
    {
        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException('The full migration chain did not complete.');
        }
        $engine = DB::selectOne("SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'commercial_accounts'");
        if (($engine->engine ?? null) !== 'InnoDB') {
            throw new RuntimeException('The commercial tests require InnoDB.');
        }
    }

    public function drop(): void
    {
        if (! $this->created || ! preg_match('/^psr_hybrid_test_[a-f0-9]{16}$/D', $this->name)) {
            return;
        }
        $admin = (new MySqlConnector)->connect($this->configuration);
        $admin->exec('DROP DATABASE `'.$this->name.'`');
        $this->created = false;
    }
}
