<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_collections', function (Blueprint $t) {
            $t->id();
            $t->string('folio')->unique();
            $t->foreignId('custodian_id')->constrained('users');
            $t->foreignId('collector_id')->constrained('users');
            $t->unsignedInteger('version')->default(1);
            $t->string('status')->default('pending_intake')->index();
            $t->dateTime('collected_at')->index();
            $t->text('location_note')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('event_collection_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('collection_id')->constrained('event_collections');
            $t->foreignId('dispatch_item_id')->constrained('event_dispatch_items');
            $t->decimal('quantity', 14, 3);
            $t->decimal('quantity_intaken', 14, 3)->default(0);
            $t->string('condition')->default('good');
            $t->text('notes')->nullable();
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['collection_id', 'dispatch_item_id']);
        });
        Schema::create('event_intakes', function (Blueprint $t) {
            $t->id();
            $t->string('folio')->unique();
            $t->foreignId('collection_id')->constrained('event_collections');
            $t->foreignId('received_by')->constrained('users');
            $t->foreignId('warehouse_location_id')->constrained('inventory_locations');
            $t->foreignId('damaged_location_id')->nullable()->constrained('inventory_locations');
            $t->dateTime('received_at')->index();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('event_intake_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('intake_id')->constrained('event_intakes');
            $t->foreignId('collection_item_id')->constrained('event_collection_items');
            $t->foreignId('dispatch_item_id')->constrained('event_dispatch_items');
            $t->foreignId('product_id')->constrained('products');
            $t->decimal('quantity_good', 14, 3)->default(0);
            $t->decimal('quantity_damaged', 14, 3)->default(0);
            $t->string('serial_number')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->unique(['intake_id', 'collection_item_id']);
        });
        Schema::create('event_custody_transfers', function (Blueprint $t) {
            $t->id();
            $t->string('folio')->unique();
            $t->foreignId('sender_id')->constrained('users');
            $t->foreignId('recipient_id')->constrained('users');
            $t->string('status')->default('pending')->index();
            $t->unsignedInteger('version')->default(1);
            $t->boolean('requires_approval')->default(false);
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->dateTime('approved_at')->nullable();
            $t->dateTime('expires_at')->index();
            $t->dateTime('resolved_at')->nullable();
            $t->text('notes');
            $t->text('resolution_note')->nullable();
            $t->timestamps();
        });
        Schema::create('event_custody_transfer_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('transfer_id')->constrained('event_custody_transfers');
            $t->foreignId('dispatch_item_id')->constrained('event_dispatch_items');
            $t->decimal('quantity', 14, 3);
            $t->decimal('quantity_accepted', 14, 3)->default(0);
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['transfer_id', 'dispatch_item_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva comprobantes y movimientos de custodia; desactiva las funciones para una reversión compatible.');
    }
};
