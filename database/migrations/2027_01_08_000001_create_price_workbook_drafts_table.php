<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_workbook_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('source_hash', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->json('state');
            $table->timestamps();
            $table->unique(['user_id', 'source_hash']);
        });
    }

    public function down(): void
    {
        if (DB::table('price_workbook_drafts')->exists()) {
            throw new RuntimeException('Existen avances de importación. Respáldalos antes de retirar esta tabla.');
        }
        Schema::dropIfExists('price_workbook_drafts');
    }
};
