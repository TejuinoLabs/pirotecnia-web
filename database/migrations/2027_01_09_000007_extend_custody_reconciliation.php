<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_return_declarations', function (Blueprint $t) {
            $t->boolean('custody_report')->default(false);
            $t->foreignId('custodian_id')->nullable()->constrained('users');
            $t->foreignId('superseded_by')->nullable()->constrained('mobile_return_declarations');
        });
        Schema::table('event_departure_lines', fn (Blueprint $t) => $t->decimal('quantity_cancelled', 14, 3)->default(0));
        Schema::create('event_custody_adjustments', function (Blueprint $t) {
            $t->id();
            $t->string('folio')->unique();
            $t->foreignId('custodian_id')->constrained('users');
            $t->foreignId('confirmed_by')->constrained('users');
            $t->string('kind');
            $t->text('notes');
            $t->timestamps();
        });
        Schema::create('event_custody_adjustment_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('adjustment_id')->constrained('event_custody_adjustments');
            $t->foreignId('dispatch_item_id')->constrained('event_dispatch_items');
            $t->foreignId('product_id')->constrained('products');
            $t->decimal('quantity', 14, 3);
            $t->string('serial_number')->nullable();
            $t->foreignId('incident_id')->nullable()->constrained('mobile_incidents');
            $t->timestamps();
            $t->unique(['adjustment_id', 'dispatch_item_id'], 'custody_adjustment_dispatch_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva declaraciones, conciliaciones y ajustes autorizados.');
    }
};
