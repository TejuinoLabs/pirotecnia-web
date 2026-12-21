<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_payment_intents', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('draft_id')->constrained('pos_drafts')->restrictOnDelete();
            $t->unsignedBigInteger('active_draft_id')->nullable()->unique();
            $t->foreign('active_draft_id')->references('id')->on('pos_drafts')->restrictOnDelete();
            $t->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('register_id')->nullable()->constrained('pos_registers')->restrictOnDelete();
            $t->foreignId('shift_id')->nullable()->constrained('pos_shifts')->restrictOnDelete();
            $t->foreignId('sale_id')->nullable()->unique()->constrained('sales')->restrictOnDelete();
            $t->string('provider')->default('mercadopago');
            $t->string('provider_order_id', 80)->nullable()->unique();
            $t->string('provider_payment_id', 80)->nullable();
            $t->string('external_reference', 64)->unique();
            $t->uuid('idempotency_key')->unique();
            $t->uuid('cancel_key')->unique();
            $t->unsignedBigInteger('amount_cents');
            $t->unsignedBigInteger('total_cents');
            $t->unsignedBigInteger('cash_applied_cents')->default(0);
            $t->unsignedBigInteger('transfer_applied_cents')->default(0);
            $t->string('transfer_reference', 150)->nullable();
            $t->string('currency', 3)->default('MXN');
            $t->boolean('physical_stock_confirmed')->default(false);
            $t->string('status', 40)->default('creating')->index();
            $t->string('provider_status', 40)->nullable();
            $t->string('provider_status_detail', 80)->nullable();
            $t->char('snapshot_hash', 64);
            $t->unsignedSmallInteger('snapshot_version')->default(1);
            $t->mediumText('snapshot');
            $t->mediumText('provider_request');
            $t->text('checkout_url')->nullable();
            $t->dateTime('provider_updated_at', 6)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->timestamp('cancel_requested_at')->nullable();
            $t->timestamp('last_synced_at')->nullable()->index();
            $t->timestamp('finalize_after')->nullable();
            $t->string('reconciliation_reason', 80)->nullable();
            $t->timestamps();
            $t->index(['location_id', 'created_at']);
        });
        Schema::create('pos_payment_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('intent_id')->constrained('pos_payment_intents')->restrictOnDelete();
            $t->string('event_key', 180)->unique();
            $t->string('kind', 50);
            $t->string('status', 40);
            $t->json('metadata')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('mercadopago_webhook_events', function (Blueprint $t) {
            $t->id();
            $t->char('event_key', 64)->unique();
            $t->string('order_id', 80)->index();
            $t->timestamp('processed_at')->nullable();
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mercadopago_webhook_events');
        Schema::dropIfExists('pos_payment_events');
        Schema::dropIfExists('pos_payment_intents');
    }
};
