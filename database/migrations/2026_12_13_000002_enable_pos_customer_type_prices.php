<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_list_items', function (Blueprint $t) {
            $t->bigInteger('price')->change(); // Lossless widening. Historical rows keep their original values/meaning.
            $t->foreignId('client_type_id')->nullable()->constrained('client_types');
            $t->unique(['client_type_id', 'product_presentetion_id'], 'pos_type_presentation_price_unique');
        });
        Schema::table('pos_drafts', fn (Blueprint $t) => $t->foreignId('client_type_id')->nullable()->constrained('client_types'));
        Schema::table('operational_sale_items', function (Blueprint $t) {
            $t->foreignId('client_type_id')->nullable()->constrained('client_types');
            $t->string('client_type_name')->nullable();
            $t->decimal('reference_unit_price', 12, 2)->nullable();
            $t->string('price_origin', 20)->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva instantáneas comerciales; usa un respaldo revisado para revertir.');
    }
};
