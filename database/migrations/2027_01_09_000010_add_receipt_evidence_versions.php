<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['event_intakes', 'mobile_return_declarations'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('evidence_version')->default(1));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva la evidencia privada de los comprobantes y declaraciones.');
    }
};
