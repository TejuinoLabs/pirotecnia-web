<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('pos_phone_key', 30)->nullable()->unique();
        });
        Schema::table('pos_drafts', function (Blueprint $table) {
            $table->uuid('device_id')->nullable()->index();
            $table->string('client_email')->nullable();
            // NULL for suspended/closed and legacy carts. No historical reassignment.
            $table->string('active_device_key', 100)->nullable()->unique();
            $table->index(['owner_id', 'device_id', 'status']);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('pos_drafts')->whereNotNull('device_id')->exists()) {
            throw new RuntimeException('No se puede retirar el aislamiento de carritos con ventas por dispositivo.');
        }
        Schema::table('clients', function (Blueprint $table) {
            $table->dropUnique(['pos_phone_key']);
            $table->dropColumn('pos_phone_key');
        });
        Schema::table('pos_drafts', function (Blueprint $table) {
            $table->dropUnique(['active_device_key']);
            $table->dropIndex(['owner_id', 'device_id', 'status']);
            $table->dropIndex(['device_id']);
            $table->dropColumn(['device_id', 'active_device_key', 'client_email']);
        });
    }
};
