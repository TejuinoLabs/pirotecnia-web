<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_catalog_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->char('sha256', 64);
            $table->string('filename');
            $table->string('document_path');
            $table->string('cover_path')->nullable();
            $table->json('extraction');
            $table->string('status', 24)->default('review');
            $table->unsignedInteger('revision')->default(1);
            $table->char('confirmation_hash', 64)->nullable();
            $table->json('result')->nullable();
            $table->boolean('landing_decision')->nullable();
            $table->char('landing_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['created_by', 'created_at']);
        });
        // Keep the currently public presentation stable until the post-import decision.
        Schema::table('website_commercial_profiles', function (Blueprint $table) {
            $table->json('package_projection')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('website_commercial_profiles', fn (Blueprint $table) => $table->dropColumn('package_projection'));
        Schema::dropIfExists('package_catalog_imports');
    }
};
