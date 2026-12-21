<?php

namespace Tests\Integration;

use Tests\Feature\Authorization\PosContinuityTest;
use Tests\Support\DisposableMysqlDatabase;

/** Reuses HTTP acceptance on local strict InnoDB, never the business database. */
class PosContinuityMysqlTest extends PosContinuityTest
{
    private static ?DisposableMysqlDatabase $database = null;

    public function refreshDatabase(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('Requires opt-in disposable local MySQL.');
        }
        if (self::$database === null) {
            self::$database = DisposableMysqlDatabase::create();
            self::$database->activate();
            self::$database->migrate();
        } else {
            self::$database->activate();
        }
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
