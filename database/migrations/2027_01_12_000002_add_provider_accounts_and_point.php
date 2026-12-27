<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['payments.accounts.link', 'payments.accounts.disconnect', 'payments.accounts.switch', 'payments.terminals.manage', 'payments.terminals.assign', 'payments.transactions.view', 'payments.initiate', 'payments.cancel', 'payments.refunds.authorize', 'payments.reconcile'] as $permission) {
            \Illuminate\Support\Facades\DB::table('permissions')->insertOrIgnore(['name' => $permission, 'module' => 'payments', 'sensitive' => true]);
        }
        Schema::create('payment_provider_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('organization_key', 80);
            $t->string('environment', 12);
            $t->string('provider', 30)->default('mercadopago');
            $t->string('external_user_id', 80);
            $t->string('auth_type', 10);
            $t->string('status', 30)->default('connected');
            $t->text('access_token')->nullable();
            $t->text('refresh_token')->nullable();
            $t->text('legacy_access_token')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->uuid('refresh_owner')->nullable();
            $t->timestamp('refresh_started_at')->nullable();
            $t->string('last_error', 80)->nullable();
            $t->timestamp('last_synced_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_key', 'environment', 'provider', 'external_user_id'], 'payment_accounts_identity');
        });
        Schema::create('payment_provider_settings', function (Blueprint $t) {
            $t->id();
            $t->string('organization_key', 80);
            $t->string('environment', 12);
            $t->string('provider', 30)->default('mercadopago');
            $t->foreignId('active_account_id')->nullable()->constrained('payment_provider_accounts')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['organization_key', 'environment', 'provider'], 'payment_settings_scope');
        });
        Schema::create('payment_oauth_states', function (Blueprint $t) {
            $t->id();
            $t->char('state_hash', 64)->unique();
            $t->char('session_hash', 64);
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->string('organization_key', 80);
            $t->string('environment', 12);
            $t->text('verifier');
            $t->timestamp('expires_at');
            $t->timestamp('consumed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('payment_terminals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('payment_provider_accounts')->restrictOnDelete();
            $t->string('external_id', 150);
            $t->string('model', 80);
            $t->string('store_id', 80)->nullable();
            $t->string('pos_id', 80)->nullable();
            $t->string('operating_mode', 30);
            $t->boolean('active')->default(false);
            $t->boolean('available')->default(true);
            $t->boolean('configuring')->default(false);
            $t->foreignId('register_id')->nullable()->unique()->constrained('pos_registers')->restrictOnDelete();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            $t->unique(['account_id', 'external_id']);
        });
        Schema::create('payment_refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('intent_id')->unique()->constrained('pos_payment_intents')->restrictOnDelete();
            $t->uuid('request_id')->unique();
            $t->foreignId('authorized_by')->constrained('users')->restrictOnDelete();
            $t->unsignedBigInteger('amount_cents');
            $t->string('reason', 500);
            $t->string('status', 30)->default('requested');
            $t->timestamps();
        });
        Schema::table('mercadopago_webhook_events', function (Blueprint $t) {
            $t->foreignId('provider_account_id')->nullable()->constrained('payment_provider_accounts')->restrictOnDelete();
        });
        Schema::table('pos_payment_intents', function (Blueprint $t) {
            $t->foreignId('provider_account_id')->nullable()->constrained('payment_provider_accounts')->restrictOnDelete();
            $t->foreignId('terminal_id')->nullable()->constrained('payment_terminals')->restrictOnDelete();
            $t->foreignId('active_terminal_id')->nullable()->unique()->constrained('payment_terminals')->restrictOnDelete();
            $t->string('payment_channel', 20)->default('online');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
        Schema::table('pos_payment_intents', function (Blueprint $t) {
            $t->dropForeign(['active_terminal_id']);
            $t->dropUnique(['active_terminal_id']);
            $t->dropColumn('active_terminal_id');
            $t->dropConstrainedForeignId('terminal_id');
            $t->dropConstrainedForeignId('provider_account_id');
            $t->dropColumn('payment_channel');
        });
        Schema::table('mercadopago_webhook_events', function (Blueprint $t) {
            $t->dropConstrainedForeignId('provider_account_id');
        });
        Schema::dropIfExists('payment_terminals');
        Schema::dropIfExists('payment_oauth_states');
        Schema::dropIfExists('payment_provider_settings');
        Schema::dropIfExists('payment_provider_accounts');
    }
};
