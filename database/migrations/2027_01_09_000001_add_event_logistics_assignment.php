<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('responsible_technician_id')->nullable()->constrained('users');
            $table->dateTime('planned_departure_at')->nullable()->index();
            $table->dateTime('expected_return_at')->nullable();
            $table->unsignedInteger('preparation_version')->default(1);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva las asignaciones y su historial; revierte el código sin retirar estos campos.');
    }
};
