<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $t) {
            $t->string('email')->nullable()->change();
            $t->foreignId('client_type_id')->nullable()->constrained('client_types')->restrictOnDelete();
            $t->boolean('active')->default(true);
        });
        Schema::table('sales', fn (Blueprint $t) => $t->foreignId('customer_id')->nullable()->constrained('clients')->restrictOnDelete());
        Schema::table('pos_drafts', function (Blueprint $t) {
            $t->text('discounts')->nullable();
            $t->foreignId('customer_id')->nullable()->constrained('clients')->restrictOnDelete();
            $t->foreignId('season_id')->nullable()->constrained('commercial_seasons')->restrictOnDelete();
        });
        Schema::table('pos_draft_items', fn (Blueprint $t) => $t->string('commercial_mode', 20)->default('cash'));
        Schema::create('commercial_stock_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('line_id')->unique()->constrained('commercial_lines')->restrictOnDelete();
            $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $t->foreignId('source_location_id')->constrained('inventory_locations')->restrictOnDelete();
            $t->foreignId('destination_location_id')->constrained('inventory_locations')->restrictOnDelete();
            $t->bigInteger('quantity_milli');
            $t->string('status')->default('pending');
            $t->timestamp('source_counted_at')->nullable();
            $t->timestamp('destination_counted_at')->nullable();
            $t->timestamps();
            $t->index(['product_id', 'status']);
        });
        Schema::create('pos_season_payment_requests', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $t->text('body');
            $t->string('body_hash', 64);
            $t->string('status')->default('pending');
            $t->text('receipt')->nullable();
            $t->timestamps();
            $t->index(['owner_id', 'id']);
        });
        Schema::create('cashier_customer_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained('sales')->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->text('snapshot');
            $t->timestamps();
            $t->unique(['sale_id', 'revision']);
        });
        Schema::create('pos_checkouts', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('draft_id')->unique()->constrained('pos_drafts')->restrictOnDelete();
            $t->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $t->foreignId('cash_sale_id')->nullable()->constrained('sales')->restrictOnDelete();
            $t->text('receipt'); // Encrypted immutable customer/commercial snapshot.
            $t->timestamps();
        });
        Schema::table('commercial_operations', fn (Blueprint $t) => $t->foreignId('pos_checkout_id')->nullable()->constrained('pos_checkouts')->restrictOnDelete());
        Schema::table('operational_sale_items', fn (Blueprint $t) => $t->unsignedBigInteger('discount_cents')->default(0));
        Schema::table('commercial_lines', fn (Blueprint $t) => $t->unsignedBigInteger('discount_cents')->default(0));
        Schema::table('commercial_seasons', function (Blueprint $t) {
            $t->timestamp('closed_at')->nullable();
            $t->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('closing_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('El historial comercial requiere restauración revisada, no borrado de documentos.');
    }
};
