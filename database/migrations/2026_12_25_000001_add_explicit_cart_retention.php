<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_drafts', fn (Blueprint $table) => $table->boolean('preserve_cart')->default(false));
    }

    public function down(): void
    {
        Schema::table('pos_drafts', fn (Blueprint $table) => $table->dropColumn('preserve_cart'));
    }
};
