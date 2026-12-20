<?php

namespace Tests\Integration;

use Tests\Feature\Commercial\HybridConsignmentTest;
use Tests\Support\DisposableMysqlDatabase;

/** Runs the existing HTTP acceptance cases on native MySQL with the complete schema. */
class HybridConsignmentMysqlTest extends HybridConsignmentTest
{
    private static ?DisposableMysqlDatabase $database = null;

    public function refreshDatabase(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('Opt in to disposable local MySQL tests with PSR_RUN_MYSQL_TESTS=1.');
        }
        if (self::$database === null) {
            self::$database = DisposableMysqlDatabase::create();
            self::$database->activate();
            self::$database->migrate();
        } else {
            self::$database->activate();
        }
        // Schema is already migrated. Use the inherited rollback; never migrate:fresh.
        $this->beginDatabaseTransaction();
    }

    public static function tearDownAfterClass(): void
    {
        try {
            self::$database?->drop();
            self::$database = null;
        } finally {
            parent::tearDownAfterClass();
        }
    }
}
