<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_commercial_profiles', function (Blueprint $table) {
            $table->string('price_mode', 16)->nullable();
            $table->text('commercial_terms')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('website_commercial_profiles')->whereNotNull('price_mode')->orWhereNotNull('commercial_terms')->exists()) {
            throw new RuntimeException('Conserva las modalidades y condiciones comerciales mediante una migración hacia adelante.');
        }
        Schema::table('website_commercial_profiles', fn (Blueprint $table) => $table->dropColumn(['price_mode', 'commercial_terms']));
    }
};
