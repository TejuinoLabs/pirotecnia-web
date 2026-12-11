<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_operations', function (Blueprint $t) {
            $t->string('pricing_status', 20)->default('valued')->index();
            $t->unsignedInteger('pricing_revision')->default(0);
        });
        Schema::table('commercial_lines', function (Blueprint $t) {
            $t->bigInteger('unit_price_cents')->nullable()->change();
            $t->bigInteger('amount_cents')->nullable()->change();
            $t->unsignedBigInteger('presentation_id')->nullable();
            $t->string('presentation_label', 120)->nullable();
            $t->decimal('presentation_quantity', 12, 3)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('commercial_lines')->whereNull('unit_price_cents')->exists() || DB::table('commercial_operations')->where('pricing_revision', '>', 0)->exists()) {
            throw new RuntimeException('Conserva el historial de las consignaciones con valoración diferida.');
        }
        Schema::table('commercial_lines', function (Blueprint $t) {
            $t->bigInteger('unit_price_cents')->nullable(false)->change();
            $t->bigInteger('amount_cents')->nullable(false)->change();
            $t->dropColumn(['presentation_id', 'presentation_label', 'presentation_quantity']);
        });
        Schema::table('commercial_operations', fn (Blueprint $t) => $t->dropColumn(['pricing_status', 'pricing_revision']));
    }
};
