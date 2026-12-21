<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_drafts', function (Blueprint $t) {
            $t->boolean('is_account')->default(false)->index();
            $t->unsignedBigInteger('account_scope')->nullable();
            $t->unsignedBigInteger('account_number')->nullable();
            $t->unsignedTinyInteger('account_color')->nullable();
            $t->foreignId('account_created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('merged_into_id')->nullable()->constrained('pos_drafts')->restrictOnDelete();
            $t->timestamp('ready_at')->nullable()->index();
            $t->timestamp('account_closed_at')->nullable();
            $t->bigInteger('account_total_cents')->default(0);
            $t->unique(['account_scope', 'account_number']);
            $t->index(['is_account', 'location_id', 'status']);
        });
        Schema::table('pos_draft_items', fn (Blueprint $t) => $t->bigInteger('account_units_milli')->nullable());
        if (! Schema::hasTable('pos_account_devices')) Schema::create('pos_account_devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->uuid('device_id');
            $t->text('vault_key');
            $t->foreignId('last_draft_id')->nullable()->constrained('pos_drafts')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'device_id']);
        });
        Schema::create('pos_account_links', function (Blueprint $t) {
            $t->id();
            $t->uuid('request_id')->index();
            $t->string('operation', 20);
            $t->foreignId('source_id')->constrained('pos_drafts')->restrictOnDelete();
            $t->foreignId('target_id')->constrained('pos_drafts')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->json('details');
            $t->timestamps();
            $t->unique(['request_id', 'source_id', 'target_id']);
        });
        Schema::create('pos_account_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $t->unsignedInteger('number');
            $t->string('code', 64)->unique();
            $t->boolean('enabled')->default(true);
            $t->foreignId('current_draft_id')->nullable()->unique()->constrained('pos_drafts')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['location_id', 'number']);
        });
        Schema::create('pos_account_token_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('token_id')->constrained('pos_account_tokens')->restrictOnDelete();
            $t->foreignId('draft_id')->constrained('pos_drafts')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->uuid('device_id')->nullable();
            $t->timestamp('assigned_at');
            $t->timestamp('released_at')->nullable();
            $t->index(['token_id', 'released_at']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva cuentas, fichas y auditoría. Desactiva nuevas aperturas con POS_MULTI_ACCOUNTS_ENABLED; no elimines historia.');
    }
};
