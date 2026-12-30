<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_event_requests', fn (Blueprint $t) => $t->date('requested_date')->nullable()->change());
    }

    public function down(): void
    {
        if (DB::table('website_event_requests')->whereNull('requested_date')->exists()) {
            throw new RuntimeException('Confirma las fechas pendientes mediante el flujo administrativo antes de retirar esta compatibilidad.');
        }
        Schema::table('website_event_requests', fn (Blueprint $t) => $t->date('requested_date')->nullable(false)->change());
    }
};
