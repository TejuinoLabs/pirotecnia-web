<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_search_misses', function (Blueprint $table) {
            $table->string('review_status', 20)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->json('review_details')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('La revisión conserva historial: restaura un respaldo revisado para revertir.');
    }
};
