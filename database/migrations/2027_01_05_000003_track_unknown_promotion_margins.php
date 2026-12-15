<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotion_redemptions', fn (Blueprint $t) => $t->boolean('margin_known')->default(true));
    }

    public function down(): void
    {
        Schema::table('promotion_redemptions', fn (Blueprint $t) => $t->dropColumn('margin_known'));
    }
};
