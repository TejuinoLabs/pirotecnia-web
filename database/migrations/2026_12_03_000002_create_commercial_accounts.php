<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('type');
            $t->string('mode')->default('consignment');
            $t->foreignId('principal_id')->constrained('users');
            $t->foreignId('client_id')->nullable()->constrained('clients');
            $t->foreignId('location_id')->nullable()->unique()->constrained('inventory_locations');
            $t->string('contact')->nullable();
            $t->text('notes')->nullable();
            $t->string('document_reference')->nullable();
            $t->boolean('active')->default(true);
            $t->string('authorization')->default('pending');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('commercial_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('commercial_accounts');
            $t->foreignId('user_id')->constrained('users');
            $t->boolean('can_report')->default(true);
            $t->boolean('can_receive')->default(true);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['account_id', 'user_id']);
        });
        Schema::table('inventory_capture_drafts', function (Blueprint $t) {
            $t->string('context')->default('inventory')->index();
            $t->foreignId('commercial_account_id')->nullable()->constrained('commercial_accounts');
        });
        Schema::create('commercial_operations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('commercial_accounts');
            $t->foreignId('capture_id')->unique()->constrained('inventory_capture_drafts');
            $t->foreignId('related_id')->nullable()->constrained('commercial_operations');
            $t->foreignId('receipt_for')->nullable()->unique()->constrained('commercial_operations');
            $t->string('type')->default('report');
            $t->string('status')->default('draft');
            $t->string('mode');
            $t->date('business_date')->nullable();
            $t->bigInteger('amount_cents')->default(0);
            $t->string('method')->nullable();
            $t->string('reference')->nullable();
            $t->text('notes')->nullable();
            $t->json('receipt')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('confirmed_by')->nullable()->constrained('users');
            $t->timestamp('confirmed_at')->nullable();
            $t->boolean('requires_resolution')->default(false);
            $t->text('resolution')->nullable();
            $t->foreignId('resolved_by')->nullable()->constrained('users');
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['account_id', 'status', 'business_date']);
        });
        Schema::create('commercial_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('operation_id')->constrained('commercial_operations');
            $t->foreignId('delivery_line_id')->nullable()->constrained('commercial_lines');
            $t->foreignId('product_id')->constrained('products');
            $t->string('product_name');
            $t->string('unit');
            $t->bigInteger('quantity_milli');
            $t->bigInteger('unit_price_cents');
            $t->bigInteger('amount_cents');
            $t->bigInteger('consumer_amount_cents')->nullable();
            $t->foreignId('inventory_movement_id')->nullable()->unique()->constrained('inventory_movements');
            $t->timestamps();
        });
        Schema::create('commercial_applications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('commercial_accounts');
            $t->foreignId('payment_id')->constrained('commercial_operations');
            $t->foreignId('charge_id')->nullable()->constrained('commercial_operations');
            $t->bigInteger('amount_cents');
            $t->date('business_date');
            $t->foreignId('created_by')->constrained('users');
            $t->uuid('request_id');
            $t->timestamps();
            $t->unique(['created_by', 'request_id']);
        });
        Schema::create('commercial_ledger', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('commercial_accounts');
            $t->foreignId('operation_id')->constrained('commercial_operations');
            $t->foreignId('application_id')->nullable()->constrained('commercial_applications');
            $t->string('entry_key');
            $t->string('kind');
            $t->bigInteger('amount_cents');
            $t->date('business_date');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->unique(['operation_id', 'entry_key']);
            $t->index(['account_id', 'business_date', 'id']);
        });
        Schema::create('commercial_cuts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('commercial_accounts');
            $t->date('from_date');
            $t->date('to_date');
            $t->string('season')->nullable();
            $t->json('snapshot');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->unique(['account_id', 'from_date', 'to_date']);
        });
    }

    public function down(): void
    {
        foreach (['commercial_cuts', 'commercial_ledger', 'commercial_applications', 'commercial_lines', 'commercial_operations'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('inventory_capture_drafts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('commercial_account_id');
            $t->dropColumn('context');
        });
        Schema::dropIfExists('commercial_members');
        Schema::dropIfExists('commercial_accounts');
    }
};
