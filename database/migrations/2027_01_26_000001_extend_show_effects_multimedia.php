<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_visual_effects', function (Blueprint $t) {
            $t->string('kind', 20)->default('gif')->index();
            $t->text('description')->nullable();
            $t->json('definition')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->uuid('family_uuid')->nullable()->index();
            $t->foreignId('parent_id')->nullable()->constrained('product_visual_effects')->restrictOnDelete();
            $t->foreignId('superseded_by')->nullable()->constrained('product_visual_effects')->restrictOnDelete();
        });
        Schema::table('show_design_items', function (Blueprint $t) {
            $t->decimal('gain', 7, 5)->default(1);
            $t->boolean('muted')->default(false);
        });
        Schema::create('effect_media_files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('effect_id')->constrained('product_visual_effects')->restrictOnDelete();
            $t->string('role', 20);
            $t->string('path');
            $t->string('mime', 80);
            $t->unsignedBigInteger('bytes');
            $t->char('sha256', 64);
            $t->json('metadata')->nullable();
            $t->timestamps();
            $t->unique(['effect_id', 'role']);
        });
        Schema::create('effect_components', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('effect_id')->constrained('product_visual_effects')->restrictOnDelete();
            $t->foreignId('resource_id')->constrained('product_visual_effects')->restrictOnDelete();
            $t->unsignedInteger('position');
            $t->unsignedInteger('start_ms');
            $t->unsignedInteger('duration_ms');
            $t->decimal('gain', 7, 5)->default(1);
            $t->boolean('muted')->default(false);
            $t->boolean('active')->default(true);
            $t->boolean('loop')->default(false);
            $t->json('transform');
            $t->timestamps();
            $t->index(['effect_id', 'position']);
        });
        Schema::create('effect_exports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('effect_id')->constrained('product_visual_effects')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->uuid('request_id');
            $t->char('request_hash', 64);
            $t->string('format', 16);
            $t->string('status', 16)->default('queued');
            $t->unsignedTinyInteger('progress')->default(0);
            $t->json('options');
            $t->string('directory');
            $t->string('output_path')->nullable();
            $t->string('error_code', 40)->nullable();
            $t->timestamps();
            $t->unique(['created_by', 'request_id']);
            $t->index(['created_by', 'status']);
        });
        Schema::create('effect_favorites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('effect_id')->constrained('product_visual_effects')->restrictOnDelete();
            $t->unique(['user_id', 'effect_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('effect_favorites');
        Schema::dropIfExists('effect_exports');
        Schema::dropIfExists('effect_components');
        Schema::dropIfExists('effect_media_files');
        Schema::table('show_design_items', fn (Blueprint $t) => $t->dropColumn(['gain', 'muted']));
        Schema::table('product_visual_effects', function (Blueprint $t) {
            $t->dropConstrainedForeignId('parent_id');
            $t->dropConstrainedForeignId('superseded_by');
            $t->dropColumn(['kind', 'description', 'definition', 'version', 'family_uuid']);
        });
    }
};
