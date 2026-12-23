<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('technician_default_rates', fn (Blueprint $table) => $table->unsignedBigInteger('allowance_cents')->nullable());
        Schema::table('employee_event', fn (Blueprint $table) => $table->unsignedBigInteger('allowance_cents')->nullable());
    }

    public function down(): void
    {
        Schema::table('employee_event', fn (Blueprint $table) => $table->dropColumn('allowance_cents'));
        Schema::table('technician_default_rates', fn (Blueprint $table) => $table->dropColumn('allowance_cents'));
    }
};
