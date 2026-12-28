<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_capture_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('organization', 100);
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->uuid('last_operation')->nullable();
            $table->char('payload_hash', 64)->nullable();
            $table->text('payload');
            $table->string('file_path')->nullable();
            $table->string('file_mime', 100)->nullable();
            $table->char('file_hash', 64)->nullable();
            $table->char('confirmed_document_hash', 64)->nullable();
            $table->unique(['organization', 'confirmed_document_hash'], 'purchase_capture_original_unique');
            $table->text('extraction')->nullable();
            $table->timestamp('extracting_at')->nullable();
            $table->foreignId('purchase_id')->nullable()->unique()->constrained('purchases')->restrictOnDelete();
            $table->timestamps();
            $table->index(['organization', 'user_id', 'updated_at']);
        });
        Schema::table('operational_purchase_items', function (Blueprint $table) {
            $table->foreignId('presentation_id')->nullable()->constrained('product_presentations')->restrictOnDelete();
            $table->string('presentation_label')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('operational_purchase_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('presentation_id');
            $table->dropColumn('presentation_label');
        });
        Schema::dropIfExists('purchase_capture_drafts');
    }
};
