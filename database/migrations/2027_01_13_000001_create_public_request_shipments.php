<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_request_shipments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('request_id')->constrained('public_catalog_requests')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('mode', 16);
            $table->string('status', 32);
            $table->string('resume_status', 32)->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->char('content_hash', 64);
            $table->foreignId('responsible_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('responsible_label', 100)->nullable();
            $table->string('carrier', 100)->nullable();
            $table->string('tracking_number', 120)->nullable();
            $table->text('tracking_url')->nullable();
            $table->timestamp('estimated_from')->nullable();
            $table->timestamp('estimated_until')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('delivered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('customer_note')->nullable();
            $table->text('internal_note')->nullable();
            $table->foreignId('sale_id')->nullable()->constrained('sales')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['request_id', 'number']);
        });
        Schema::create('public_request_shipment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('public_request_shipments')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('presentation_id')->constrained('product_presentations')->restrictOnDelete();
            $table->string('name');
            $table->string('presentation_label');
            $table->unsignedInteger('quantity');
            $table->unique(['shipment_id', 'presentation_id']);
        });
        Schema::create('public_request_shipment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('public_catalog_requests')->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained('public_request_shipments')->restrictOnDelete();
            $table->uuid('operation_id');
            $table->char('payload_hash', 64);
            $table->unsignedInteger('revision');
            $table->string('action', 32);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->text('customer_note')->nullable();
            $table->text('internal_note')->nullable();
            $table->text('reason')->nullable();
            $table->text('snapshot');
            $table->timestamps();
            $table->unique(['request_id', 'operation_id']);
            $table->unique(['shipment_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_request_shipment_events');
        Schema::dropIfExists('public_request_shipment_items');
        Schema::dropIfExists('public_request_shipments');
    }
};
