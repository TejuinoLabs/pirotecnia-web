<?php

namespace Tests\Feature\Products;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CatalogReferenceMigrationGuardTest extends TestCase
{
    protected function prepareDatabase(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
    }

    public function test_duplicate_references_are_rejected_before_changing_schema_or_history(): void
    {
        $this->prepareDatabase();
        Schema::create('product_presentations', function (Blueprint $table) {
            $table->id();
            $table->string('sku')->nullable();
        });
        DB::table('product_presentations')->insert([['sku' => 'REF-LEGACY'], ['sku' => 'REF-LEGACY']]);
        $migration = require database_path('migrations/2026_12_04_000005_consolidate_catalog_presentations.php');
        try {
            $migration->up();
            $this->fail('Duplicated references must stop this migration.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('REF duplicadas', $exception->getMessage());
        }
        $this->assertSame(2, DB::table('product_presentations')->where('sku', 'REF-LEGACY')->count());
        $this->assertFalse(Schema::hasColumn('product_presentations', 'inventory_product_id'));
        $this->assertFalse(Schema::hasTable('product_catalog_repairs'));
    }
}
