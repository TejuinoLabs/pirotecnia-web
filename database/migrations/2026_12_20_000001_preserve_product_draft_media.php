<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_authoring_media', function (Blueprint $t) {
            $t->foreignId('draft_id')->constrained('product_authoring_drafts')->cascadeOnDelete();
            $t->uuid('media_id');
            $t->foreign('media_id')->references('id')->on('admin_media')->restrictOnDelete();
            $t->primary(['draft_id', 'media_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Los borradores conservan referencias de imágenes; revisar respaldo antes de revertir.');
    }
};
