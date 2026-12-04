<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->create('inventory_supply_control', function (Blueprint $t) {
            $t->unsignedInteger('id')->primary();
            $t->string('priority')->default('date_created');
            $t->unsignedInteger('alert_days')->default(7);
            $t->timestamps();
        });
        DB::table('inventory_supply_control')->insertOrIgnore(['id' => 1, 'priority' => 'date_created', 'alert_days' => 7, 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('events', function (Blueprint $t) {
            // Historical events are adopted explicitly; migration never fabricates reservations.
            if (! Schema::hasColumn('events', 'inventory_automation')) {
                $t->boolean('inventory_automation')->default(false)->index();
            }
            if (! Schema::hasColumn('events', 'inventory_location_id')) {
                $t->foreignId('inventory_location_id')->nullable()->constrained('inventory_locations');
            }
            if (! Schema::hasColumn('events', 'inventory_requested_by')) {
                $t->foreignId('inventory_requested_by')->nullable()->constrained('users');
            }
        });
        $this->create('inventory_stock_policies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('location_id')->constrained('inventory_locations');
            $t->decimal('minimum_stock', 14, 3)->default(0);
            $t->foreignId('updated_by')->constrained('users');
            $t->timestamps();
            $t->unique(['product_id', 'location_id']);
        });
        $this->create('inventory_alert_states', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->string('kind')->index();
            $t->foreignId('product_id')->nullable()->constrained();
            $t->foreignId('location_id')->nullable()->constrained('inventory_locations');
            $t->foreignId('event_id')->nullable()->constrained();
            $t->string('severity');
            $t->boolean('active')->default(true);
            $t->unsignedInteger('revision')->default(1);
            $t->string('fingerprint', 64);
            $t->json('details');
            $t->timestamps();
        });
        $this->create('inventory_transfers', function (Blueprint $t) {
            $t->id();
            $t->uuid('request_id');
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('from_location_id')->constrained('inventory_locations');
            $t->foreignId('to_location_id')->constrained('inventory_locations');
            $t->foreignId('transit_location_id')->nullable()->constrained('inventory_locations');
            $t->string('status')->default('draft')->index();
            $t->text('notes');
            $t->foreignId('sent_by')->nullable()->constrained('users');
            $t->foreignId('received_by')->nullable()->constrained('users');
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->timestamps();
            $t->unique(['created_by', 'request_id']);
        });
        $this->create('inventory_transfer_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('transfer_id')->constrained('inventory_transfers');
            $t->foreignId('product_id')->constrained();
            $t->decimal('quantity', 14, 3);
            $t->json('asset_ids')->nullable();
            $t->foreignId('sent_movement_id')->nullable()->constrained('inventory_movements');
            $t->foreignId('received_movement_id')->nullable()->constrained('inventory_movements');
            $t->timestamps();
            $t->unique(['transfer_id', 'product_id']);
        });
        if (! Schema::hasColumn('inventory_transfer_items', 'asset_ids')) {
            Schema::table('inventory_transfer_items', fn (Blueprint $t) => $t->json('asset_ids')->nullable());
        }
        if (! Schema::hasIndex('requirement_allocations', 'inventory_allocation_stock_lookup')) {
            Schema::table('requirement_allocations', fn (Blueprint $t) => $t->index(['product_id', 'warehouse_location_id', 'status'], 'inventory_allocation_stock_lookup'));
        }
        if (! Schema::hasIndex('event_requirements', 'inventory_requirement_event_lookup')) {
            Schema::table('event_requirements', fn (Blueprint $t) => $t->index(['event_id', 'status'], 'inventory_requirement_event_lookup'));
        }
    }

    private function create(string $table, Closure $definition): void
    {
        if (! Schema::hasTable($table)) {
            Schema::create($table, $definition);
        }
    }

    public function down(): void
    {
        // Refuse destructive rollback once the new operational history exists.
        if (DB::table('inventory_transfers')->exists() || DB::table('events')->where('inventory_automation', true)->exists() || DB::table('inventory_stock_policies')->exists()) {
            throw new RuntimeException('Hay historia de abastecimiento. Conserva la migración y realiza un rollback de código compatible.');
        }
        Schema::table('event_requirements', fn (Blueprint $t) => $t->dropIndex('inventory_requirement_event_lookup'));
        Schema::table('requirement_allocations', fn (Blueprint $t) => $t->dropIndex('inventory_allocation_stock_lookup'));
        Schema::dropIfExists('inventory_transfer_items');
        Schema::dropIfExists('inventory_transfers');
        Schema::dropIfExists('inventory_alert_states');
        Schema::dropIfExists('inventory_stock_policies');
        Schema::table('events', function (Blueprint $t) {
            $t->dropConstrainedForeignId('inventory_location_id');
            $t->dropConstrainedForeignId('inventory_requested_by');
            $t->dropColumn('inventory_automation');
        });
        Schema::dropIfExists('inventory_supply_control');
    }
};
