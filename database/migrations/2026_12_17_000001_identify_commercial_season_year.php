<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_seasons', function (Blueprint $t) {
            $t->unsignedSmallInteger('year')->nullable();
            $t->unique(['account_id', 'year']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('No borrar la identidad anual de temporadas con historial.');
    }
};
