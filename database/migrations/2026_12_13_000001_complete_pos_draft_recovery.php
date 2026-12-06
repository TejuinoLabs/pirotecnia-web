<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_drafts', function (Blueprint $table) {
            $table->date('sale_date')->nullable();
            $table->uuid('last_save_id')->nullable();
            $table->string('last_save_hash', 64)->nullable();
            $table->text('payment_request')->nullable(); // Encrypted by the application; immutable while awaiting confirmation.
        });
        Schema::table('pos_draft_items', function (Blueprint $table) {
            $table->decimal('reference_price', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva solicitudes de cobro e instantáneas; restaura un respaldo revisado para revertir.');
    }
};
