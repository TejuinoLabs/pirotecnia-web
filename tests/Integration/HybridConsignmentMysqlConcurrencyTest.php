<?php

namespace Tests\Integration;

use Tests\Feature\Commercial\HybridConsignmentConcurrencyTest;
use Tests\Support\DisposableMysqlDatabase;

class HybridConsignmentMysqlConcurrencyTest extends HybridConsignmentConcurrencyTest
{
    protected string $raceConnection = 'mysql';

    private ?DisposableMysqlDatabase $database = null;

    protected function prepareRaceDatabase(string $directory): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('Opt in to disposable local MySQL tests with PSR_RUN_MYSQL_TESTS=1.');
        }
        $this->database = DisposableMysqlDatabase::create();
        $this->database->activate();
    }

    protected function closeRaceDatabase(): void
    {
        parent::closeRaceDatabase();
        $this->database?->drop();
        $this->database = null;
    }
}
