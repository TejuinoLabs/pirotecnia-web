<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_seasons', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('commercial_accounts')->restrictOnDelete();
            $t->foreignId('principal_id')->constrained('users')->restrictOnDelete();
            $t->string('principal_name');
            $t->string('name', 120);
            $t->date('from_date');
            $t->date('to_date');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['account_id', 'name']);
        });
        Schema::table('commercial_operations', function (Blueprint $t) {
            $t->foreignId('season_id')->nullable()->constrained('commercial_seasons')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Las temporadas conservan trazabilidad financiera. Revertir requiere un respaldo revisado.');
    }
};
