<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_media_assets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->char('origin_hash', 64)->unique();
            $t->char('upload_hash', 64)->nullable();
            $t->string('title');
            $t->string('alt')->default('');
            $t->string('path')->nullable();
            $t->string('mime', 100)->nullable();
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->string('video_url', 2048)->nullable();
            $t->string('provider', 30)->nullable();
            $t->text('rights_evidence')->nullable();
            $t->timestamp('rights_confirmed_at')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('revision')->default(1);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->index(['archived_at', 'created_at']);
        });
        Schema::create('website_manager_submissions', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->char('payload_hash', 64);
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('content_id')->nullable()->constrained('website_contents')->restrictOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('website_media_assets')->exists() || DB::table('website_manager_submissions')->exists()) {
            throw new RuntimeException('Conserva la biblioteca y los guardados: utiliza una migración hacia adelante.');
        }
        Schema::dropIfExists('website_manager_submissions');
        Schema::dropIfExists('website_media_assets');
    }
};
