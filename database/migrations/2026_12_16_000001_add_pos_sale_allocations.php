<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_drafts', function (Blueprint $t) {
            $t->string('sale_mode', 20)->default('cash');
            $t->text('mode_amounts')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Las distribuciones de venta se conservan con su historial.');
    }
};
