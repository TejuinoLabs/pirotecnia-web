<?php

namespace Tests\Feature\Website;

use App\Models\WebsiteContent;
use App\Services\Website\PublicWebsiteService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WebsiteWorkflowMigrationTest extends TestCase
{
    public function test_backfill_preserves_exact_legacy_publication_without_inventing_approval(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-08 12:00:00'));
        $previous = DB::getDefaultConnection();
        config(['database.connections.website_legacy_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('website_legacy_test');
        try {
            Schema::create('users', fn (Blueprint $t) => $t->id());
            DB::table('users')->insert(['id' => 1]);
            (require database_path('migrations/2026_12_22_000001_create_website_contents.php'))->up();
            $data = ['section' => 'faqs', 'title' => 'Texto público original', 'body' => 'Respuesta conservada', 'payload' => '{}', 'status' => 'published', 'publication_confirmed' => true, 'publication_evidence' => 'Referencia original', 'updated_by' => 1, 'revision' => 4, 'published_at' => '2026-12-01 12:00:00', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 12:00:00'];
            $id = DB::table('website_contents')->insertGetId($data);
            Schema::create('inventory_audits', function (Blueprint $t) {
                $t->id();
                $t->string('entity_type');
                $t->unsignedBigInteger('entity_id');
                $t->unsignedBigInteger('actor_id')->nullable();
                $t->text('new_values');
                $t->timestamp('created_at');
            });
            DB::table('inventory_audits')->insert(['entity_type' => 'website_content', 'entity_id' => $id, 'actor_id' => 1, 'new_values' => json_encode(array_replace($data, ['id' => $id, 'revision' => 3, 'title' => 'Versión histórica anterior', 'payload' => ['category' => 'Anterior']])), 'created_at' => '2026-12-01 11:00:00']);
            DB::table('website_contents')->insert(array_replace($data, ['title' => 'Borrador anterior', 'status' => 'draft', 'revision' => 1, 'published_at' => null]));
            $migration = require database_path('migrations/2026_12_23_000001_version_website_publication.php');
            $migration->up();
            $content = WebsiteContent::findOrFail($id);
            $this->assertNotNull($content->published_version_id);
            $this->assertNull($content->approved_by);
            $this->assertNull($content->approved_at);
            $this->assertSame(4, $content->revision);
            $snapshot = $content->publishedVersion->snapshot;
            foreach ($data as $key => $value) {
                $this->assertEquals($value, $snapshot[$key]);
            }
            $site = app(PublicWebsiteService::class)->published();
            $this->assertCount(1, $site['entries']['faqs']);
            $this->assertSame('Texto público original', $site['entries']['faqs'][0]['title']);
            $this->assertSame(3, DB::table('website_revisions')->count());
            $historical = $content->versions()->where('number', 3)->firstOrFail();
            $this->assertSame('Versión histórica anterior', $historical->snapshot['title']);
            $this->assertSame(['category' => 'Anterior'], json_decode($historical->snapshot['payload'], true));
            $this->expectException(\RuntimeException::class);
            $migration->down();
        } finally {
            DB::setDefaultConnection($previous);
            DB::purge('website_legacy_test');
        }
    }
}
