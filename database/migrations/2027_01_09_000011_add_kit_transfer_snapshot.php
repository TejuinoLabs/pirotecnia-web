<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_custody_transfers', function (Blueprint $t) {
            $t->foreignId('kit_loan_id')->nullable()->constrained('event_kit_loans');
            $t->json('kit_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva la composición y condición de cada transferencia de kit.');
    }
};
