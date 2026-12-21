<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_request_payments', function (Blueprint $table) {
            $table->string('provider')->default('mercadopago');
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('transfer_reference', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('public_request_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['provider', 'transfer_reference']);
        });
    }
};
