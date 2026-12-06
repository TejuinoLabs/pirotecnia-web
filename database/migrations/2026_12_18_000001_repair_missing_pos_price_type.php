<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Some local/legacy schemas restored this table without its POS type column.
        // Preserve legacy rows with NULL type; never infer or remap their prices.
        if (! Schema::hasColumn('price_list_items', 'client_type_id')) {
            Schema::table('price_list_items', function (Blueprint $table) {
                $table->bigInteger('price')->change();
                $table->foreignId('client_type_id')->nullable()->constrained('client_types');
            });
        }
        if (! collect(Schema::getIndexes('price_list_items'))->contains(fn ($index) => $index['unique'] && $index['columns'] === ['client_type_id', 'product_presentetion_id'])) {
            Schema::table('price_list_items', fn (Blueprint $table) => $table->unique(['client_type_id', 'product_presentetion_id'], 'pos_type_presentation_price_unique'));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Conservar precios e identidades de cliente; revertir requiere respaldo revisado.');
    }
};
