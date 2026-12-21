<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Shared by legacy emergency recovery and multi-account carts; no second key store.
        if (Schema::hasTable('pos_account_devices')) {
            return;
        }
        Schema::create('pos_account_devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->uuid('device_id');
            $t->text('vault_key');
            $t->foreignId('last_draft_id')->nullable()->constrained('pos_drafts')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'device_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva las claves de recuperación de carritos existentes.');
    }
};
