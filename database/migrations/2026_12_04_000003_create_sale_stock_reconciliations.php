<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_stock_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_item_id')->unique()->constrained('operational_sale_items');
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('location_id')->constrained('inventory_locations');
            $table->decimal('quantity', 18, 3);
            $table->string('status', 20)->default('pending');
            $table->foreignId('reconciled_by')->nullable()->constrained('users');
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamps();
            $table->index(['product_id', 'location_id', 'status'], 'sale_stock_pending_index');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('sale_stock_reconciliations')->exists()) {
            throw new RuntimeException('Conserva el historial de ventas pendientes de conciliación.');
        }
        Schema::dropIfExists('sale_stock_reconciliations');
    }
};
