<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_contents', function (Blueprint $table) {
            $table->id();
            $table->string('section', 30);
            $table->string('slot', 30)->nullable()->unique();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
            $table->json('payload')->nullable();
            $table->string('published_slug', 100)->nullable()->unique();
            $table->string('status', 20)->default('draft');
            $table->text('publication_evidence')->nullable();
            $table->boolean('publication_confirmed')->default(false);
            $table->string('media_path')->nullable();
            $table->string('media_mime', 80)->nullable();
            $table->unsignedInteger('media_width')->nullable();
            $table->unsignedInteger('media_height')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['section', 'status']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('website_contents') && DB::table('website_contents')->exists()) {
            throw new RuntimeException('El contenido editorial y sus referencias requieren respaldo y revisión antes de revertir.');
        }
        Schema::dropIfExists('website_contents');
    }
};
