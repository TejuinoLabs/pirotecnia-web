<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_assets', fn (Blueprint $t) => $t->uuid('photo_media_id')->nullable()->index());
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva las fotografías privadas y el historial del activo.');
    }
};
