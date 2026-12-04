<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->unsignedInteger('inventory_pack_size')->default(1);
            $t->string('open_unit_name', 100)->default('unidad');
            foreach (['package', 'wholesale_package', 'distributor'] as $tier) {
                $t->decimal('price_'.$tier, 14, 2)->nullable();
                $t->unsignedInteger('units_'.$tier)->nullable();
            }
        });
        Schema::table('operational_sale_items', function (Blueprint $t) {
            $t->string('price_tier', 32)->default('unit');
            $t->string('presentation_label')->nullable();
            $t->unsignedInteger('presentation_units')->default(1);
            $t->unsignedInteger('inventory_pack_size')->default(1);
            $t->boolean('opens_package')->default(false);
        });
        Schema::table('operational_sale_items', function (Blueprint $t) {
            $t->index('sale_id', 'sale_items_sale_lookup');
            $t->dropUnique(['sale_id', 'product_id']);
            $t->unique(['sale_id', 'product_id', 'price_tier']);
        });
        Schema::create('pos_open_stock', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained('products');
            $t->foreignId('location_id')->constrained('inventory_locations');
            $t->decimal('quantity', 18, 3)->default(0);
            $t->timestamps();
            $t->unique(['product_id', 'location_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva precios históricos y saldos de paquetes abiertos.');
    }
};
