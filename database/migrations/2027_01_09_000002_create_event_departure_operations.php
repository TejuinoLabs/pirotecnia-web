<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_departures', function (Blueprint $t) {
            $t->id();
            $t->string('folio')->unique();
            $t->foreignId('technician_id')->constrained('users');
            $t->string('status')->default('draft')->index();
            $t->unsignedInteger('version')->default(1);
            $t->dateTime('planned_at')->nullable();
            $t->dateTime('return_due_at')->nullable()->index();
            $t->dateTime('departed_at')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::table('events', fn (Blueprint $t) => $t->foreignId('active_departure_id')->nullable()->constrained('event_departures'));
        Schema::create('event_departure_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('departure_id')->constrained('event_departures');
            $t->foreignId('event_id')->constrained('events');
            $t->string('source_version', 64);
            $t->timestamps();
            $t->unique(['departure_id', 'event_id']);
        });
        Schema::create('event_departure_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('departure_id')->constrained('event_departures');
            $t->foreignId('event_id')->constrained('events');
            $t->foreignId('requirement_id')->constrained('event_requirements');
            $t->foreignId('allocation_id')->constrained('requirement_allocations');
            $t->foreignId('picking_item_id')->constrained('event_picking_items');
            $t->foreignId('product_id')->constrained('products');
            $t->decimal('quantity_prepared', 14, 3);
            $t->decimal('quantity_released', 14, 3)->default(0);
            $t->boolean('shared')->default(false);
            $t->boolean('is_active')->default(true);
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['departure_id', 'requirement_id', 'allocation_id'], 'departure_line_source_unique');
        });
        Schema::create('event_departure_handoffs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('departure_id')->constrained('event_departures');
            $t->string('folio')->unique();
            $t->string('status')->default('pending_confirmation');
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('delivered_by')->constrained('users');
            $t->dateTime('delivered_at');
            $t->foreignId('received_by')->nullable()->constrained('users');
            $t->dateTime('received_at')->nullable();
            $t->foreignId('pass_id')->nullable()->constrained('event_departure_passes');
            $t->foreignId('released_by')->nullable()->constrained('users');
            $t->dateTime('released_at')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('event_departure_handoff_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('handoff_id')->constrained('event_departure_handoffs');
            $t->foreignId('line_id')->constrained('event_departure_lines');
            $t->decimal('quantity_released', 14, 3)->default(0);
            $t->decimal('quantity_cancelled', 14, 3)->default(0);
            $t->decimal('quantity_delivered', 14, 3);
            $t->decimal('quantity_received', 14, 3)->nullable();
            $t->string('condition')->default('good');
            $t->text('notes')->nullable();
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['handoff_id', 'line_id']);
        });
        Schema::table('event_dispatches', function (Blueprint $t) {
            $t->foreignId('departure_id')->nullable()->constrained('event_departures');
            $t->foreignId('handoff_id')->nullable()->constrained('event_departure_handoffs');
        });
        Schema::table('event_dispatch_items', fn (Blueprint $t) => $t->foreignId('dispatch_movement_id')->nullable()->constrained('inventory_movements'));
        Schema::table('event_pickings', fn (Blueprint $t) => $t->foreignId('source_picking_id')->nullable()->constrained('event_pickings'));
        Schema::table('event_departure_passes', function (Blueprint $t) {
            $t->foreignId('departure_id')->nullable()->constrained('event_departures');
            $t->foreignId('handoff_id')->nullable()->constrained('event_departure_handoffs');
            $t->unsignedInteger('departure_version')->nullable();
            $t->json('handoff_item_ids')->nullable();
            $t->json('handoff_snapshot')->nullable();
        });
        Schema::create('event_custody_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('departure_id')->nullable()->constrained('event_departures');
            $t->foreignId('dispatch_item_id')->constrained('event_dispatch_items');
            $t->foreignId('product_id')->constrained('products');
            $t->string('kind')->index();
            $t->foreignId('from_user_id')->nullable()->constrained('users');
            $t->foreignId('to_user_id')->nullable()->constrained('users');
            $t->string('from_stage')->nullable();
            $t->string('to_stage')->nullable();
            $t->decimal('quantity', 14, 3);
            $t->string('source_type');
            $t->unsignedBigInteger('source_id');
            $t->foreignId('stock_movement_id')->nullable()->constrained('inventory_movements');
            $t->dateTime('occurred_at')->index();
            $t->foreignId('actor_id')->constrained('users');
            $t->text('notes')->nullable();
            $t->json('snapshot');
            $t->timestamps();
            $t->index(['dispatch_item_id', 'from_user_id', 'from_stage'], 'custody_outgoing');
            $t->index(['dispatch_item_id', 'to_user_id', 'to_stage'], 'custody_incoming');
            $t->unique(['kind', 'source_type', 'source_id', 'dispatch_item_id'], 'custody_source_once');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva salidas, acuses y custodia. La reversión compatible no elimina movimientos confirmados.');
    }
};
