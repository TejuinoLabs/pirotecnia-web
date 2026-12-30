<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_drafts', function (Blueprint $table) {
            $table->decimal('total_weight_kg', 8, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_drafts', function (Blueprint $table) {
            $table->dropColumn('total_weight_kg');
        });
    }
};
