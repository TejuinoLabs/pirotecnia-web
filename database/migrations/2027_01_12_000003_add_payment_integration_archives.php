<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_provider_accounts', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
        });
        Schema::table('payment_terminals', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_terminals', fn (Blueprint $table) => $table->dropColumn('archived_at'));
        Schema::table('payment_provider_accounts', fn (Blueprint $table) => $table->dropColumn('archived_at'));
    }
};
