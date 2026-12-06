<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive schema for the cashier notebook: server-persisted drafts, provisional
 * items, administrative regularization issues and usability instrumentation.
 *
 * No existing table is altered: confirmed sales, receipts, inventory movements
 * and audits keep their current contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_drafts', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('owner_id')->constrained('users');
            $t->foreignId('location_id')->nullable()->constrained('inventory_locations')->nullOnDelete();
            $t->string('label', 120)->nullable();
            $t->string('client_name', 255)->default('');
            $t->string('client_address', 255)->default('');
            $t->string('client_phone', 100)->default('');
            $t->string('client_permit', 100)->default('');
            $t->string('status', 20)->default('open')->index();
            $t->unsignedInteger('revision')->default(0);
            $t->unsignedInteger('item_count')->default(0);
            $t->bigInteger('known_total_cents')->default(0);
            $t->unsignedInteger('pending_prices')->default(0);
            $t->unsignedInteger('provisional_items')->default(0);
            $t->unsignedInteger('blocking_issues')->default(0);
            $t->timestamp('last_activity_at')->nullable()->index();
            $t->timestamp('suspended_at')->nullable();
            $t->foreignId('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $t->timestamps();
            $t->index(['owner_id', 'status', 'last_activity_at']);
        });

        Schema::create('pos_draft_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('draft_id')->constrained('pos_drafts')->cascadeOnDelete();
            $t->uuid('line_uuid');
            $t->unsignedInteger('position')->default(0);
            // Nullable: a captured article may not exist in the catalog yet.
            $t->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $t->foreignId('presentation_id')->nullable()->constrained('product_presentations')->nullOnDelete();
            $t->string('price_tier', 30)->default('unit');
            // Original wording is never overwritten, even after resolution.
            $t->string('captured_name', 255);
            $t->string('display_name', 255)->default('');
            $t->string('presentation_label', 120)->nullable();
            $t->decimal('quantity', 12, 3)->default(1);
            $t->decimal('unit_price', 12, 2)->nullable();
            $t->string('price_state', 20)->default('pending');
            $t->boolean('provisional')->default(false);
            $t->string('inventory_state', 30)->nullable();
            $t->string('inventory_note', 255)->nullable();
            $t->decimal('unit_weight_kg', 9, 3)->nullable();
            $t->string('notes', 500)->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['draft_id', 'line_uuid']);
            $t->index(['draft_id', 'position']);
        });

        Schema::create('pos_regularization_issues', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 40)->index();
            $t->string('severity', 20)->default('review')->index();
            $t->string('status', 20)->default('open')->index();
            $t->string('summary', 255);
            $t->foreignId('detected_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('detected_at')->nullable();
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->foreignId('location_id')->nullable()->constrained('inventory_locations')->nullOnDelete();
            $t->foreignId('draft_id')->nullable()->constrained('pos_drafts')->nullOnDelete();
            $t->unsignedBigInteger('draft_item_id')->nullable()->index();
            $t->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $t->unsignedBigInteger('presentation_id')->nullable()->index();
            $t->foreignId('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $t->json('payload')->nullable();
            $t->json('resolution')->nullable();
            $t->json('previous_values')->nullable();
            $t->json('new_values')->nullable();
            $t->timestamps();
            $t->index(['kind', 'status']);
            $t->index(['draft_id', 'status']);
        });

        Schema::create('pos_usability_events', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 40)->index();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedBigInteger('draft_id')->nullable()->index();
            $t->unsignedBigInteger('location_id')->nullable()->index();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->decimal('value', 12, 3)->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('occurred_at')->index();
        });

        Schema::create('pos_search_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->string('term', 255);
            $t->string('normalized', 255);
            $t->unsignedInteger('hits')->default(0);
            $t->unsignedInteger('uses')->default(1);
            $t->timestamp('last_used_at')->index();
            $t->timestamps();
            $t->unique(['user_id', 'normalized']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_search_history');
        Schema::dropIfExists('pos_usability_events');
        Schema::dropIfExists('pos_regularization_issues');
        Schema::dropIfExists('pos_draft_items');
        Schema::dropIfExists('pos_drafts');
    }
};
