<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_contents', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('approval_fingerprint', 64)->nullable();
        });
        Schema::create('website_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('content_id')->constrained('website_contents')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('action', 30);
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->unique(['content_id', 'number']);
        });
        Schema::table('website_contents', function (Blueprint $table) {
            $table->foreignId('published_version_id')->nullable()->constrained('website_revisions')->restrictOnDelete();
        });
        // Preserve the exact existing public content. Never infer a historical approver.
        DB::table('website_contents')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                if (Schema::hasTable('inventory_audits')) {
                    $audits = DB::table('inventory_audits')->where('entity_type', 'website_content')->where('entity_id', $row->id)->orderBy('id')->get();
                    foreach ($audits as $audit) {
                        $snapshot = json_decode($audit->new_values ?? '', true);
                        if (! is_array($snapshot) || ($snapshot['id'] ?? null) != $row->id || ($snapshot['section'] ?? null) !== $row->section || ! is_numeric($snapshot['revision'] ?? null) || $snapshot['revision'] < 1 || $snapshot['revision'] > $row->revision) {
                            continue;
                        }
                        $snapshot = array_intersect_key($snapshot, (array) $row);
                        if (is_array($snapshot['payload'] ?? null)) {
                            $snapshot['payload'] = json_encode($snapshot['payload'], JSON_THROW_ON_ERROR);
                        }
                        $actor = $audit->actor_id && DB::table('users')->where('id', $audit->actor_id)->exists() ? $audit->actor_id : null;
                        DB::table('website_revisions')->updateOrInsert(['content_id' => $row->id, 'number' => $snapshot['revision']], [
                            'action' => 'legacy_import', 'actor_id' => $actor, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => $audit->created_at,
                        ]);
                    }
                }
                // Current DB attributes are authoritative for the active legacy version.
                DB::table('website_revisions')->updateOrInsert(['content_id' => $row->id, 'number' => $row->revision], [
                    'action' => 'legacy_import',
                    'actor_id' => $row->updated_by, 'snapshot' => json_encode((array) $row, JSON_THROW_ON_ERROR), 'created_at' => now(),
                ]);
                $version = DB::table('website_revisions')->where('content_id', $row->id)->where('number', $row->revision)->value('id');
                if ($row->status === 'published' && $row->publication_confirmed && trim((string) $row->publication_evidence) !== '' && $row->published_at) {
                    DB::table('website_contents')->where('id', $row->id)->update(['published_version_id' => $version]);
                }
            }
        });
    }

    public function down(): void
    {
        if (DB::table('website_revisions')->exists()) {
            throw new RuntimeException('Respalda y revisa las revisiones editoriales antes de revertir; no se elimina historial automáticamente.');
        }
        Schema::table('website_contents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('published_version_id');
        });
        Schema::dropIfExists('website_revisions');
        Schema::table('website_contents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approved_at', 'approval_fingerprint']);
        });
    }
};
