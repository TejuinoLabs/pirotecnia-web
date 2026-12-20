<?php

namespace Tests\Integration;

use Tests\Feature\Products\CatalogReferenceMigrationGuardTest;
use Tests\Support\DisposableMysqlDatabase;

class CatalogReferenceMigrationMysqlTest extends CatalogReferenceMigrationGuardTest
{
    protected function prepareDatabase(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('Opt in to disposable local MySQL tests with PSR_RUN_MYSQL_TESTS=1.');
        }
        $database = DisposableMysqlDatabase::create();
        $database->activate();
        $this->beforeApplicationDestroyed(fn () => $database->drop());
    }
}
