<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_drafts', function (Blueprint $t) {
            $t->foreignId('consignment_season_id')->nullable()->constrained('commercial_seasons')->restrictOnDelete();
        });
        Schema::table('commercial_accounts', function (Blueprint $t) {
            $t->string('consignment_model', 20)->default('legacy')->index();
            $t->foreignId('pos_location_id')->nullable()->constrained('inventory_locations')->restrictOnDelete();
        });
        Schema::table('commercial_seasons', function (Blueprint $t) {
            $t->string('consignment_kind', 20)->nullable();
            $t->string('operating_status', 30)->nullable()->index();
        });
        Schema::table('commercial_operations', function (Blueprint $t) {
            $t->string('hybrid_action', 30)->nullable()->index();
            $t->foreignId('reverses_id')->nullable()->unique()->constrained('commercial_operations')->restrictOnDelete();
        });
        Schema::table('pos_shift_documents', function (Blueprint $t) {
            $t->bigInteger('card_cents')->default(0);
            $t->bigInteger('other_cents')->default(0);
        });
        Schema::table('commercial_lines', function (Blueprint $t) {
            $t->bigInteger('commercial_quantity_milli')->nullable();
            $t->bigInteger('units_per_presentation_milli')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conservar cuentas, comprobantes y movimientos híbridos. Revertir requiere conciliación y respaldo revisados.');
    }
};
