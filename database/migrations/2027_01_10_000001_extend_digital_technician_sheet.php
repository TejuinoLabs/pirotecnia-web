<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['events.preparation.view', 'events.preparation.start', 'events.preparation.edit', 'events.preparation.quantities', 'events.preparation.availability', 'events.preparation.shortages', 'events.preparation.notes', 'events.preparation.equipment', 'events.preparation.kits', 'events.preparation.extras', 'events.preparation.finalize', 'events.preparation.deliver', 'events.preparation.collect', 'events.preparation.intake', 'events.preparation.differences', 'events.preparation.history', 'events.preparation.documents', 'events.sheet.view', 'events.sheet.review'] as $name) {
            \Illuminate\Support\Facades\DB::table('permissions')->insertOrIgnore(['name' => $name, 'module' => 'events', 'sensitive' => false]);
        }
        Schema::table('event_preparations', function (Blueprint $t) {
            $t->string('sealed_revision', 64)->nullable();
            $t->foreignId('sealed_by')->nullable()->constrained('users');
            $t->timestamp('sealed_at')->nullable();
        });
        Schema::table('event_physical_preparation_items', fn (Blueprint $t) => $t->unsignedInteger('evidence_version')->default(1));
        Schema::table('event_departure_handoff_items', function (Blueprint $t) {
            $t->text('warehouse_notes')->nullable();
            $t->text('technician_notes')->nullable();
            $t->string('delivered_condition')->default('good');
            $t->unsignedInteger('delivered_revision')->default(1);
            $t->unsignedInteger('verified_revision')->nullable();
            $t->unsignedInteger('preparation_revision')->nullable();
            $t->foreignId('received_by')->nullable()->constrained('users');
            $t->timestamp('received_at')->nullable();
            $t->unsignedInteger('evidence_version')->default(1);
        });
        \Illuminate\Support\Facades\DB::table('event_departure_handoff_items')->whereNull('quantity_received')->update(['warehouse_notes' => \Illuminate\Support\Facades\DB::raw('notes')]);
        \Illuminate\Support\Facades\DB::table('event_departure_handoff_items')->whereNotNull('quantity_received')->update(['technician_notes' => \Illuminate\Support\Facades\DB::raw('notes')]);
        // Older confirmations remain explicit historical declarations, not invented new reviews.
        Illuminate\Support\Facades\DB::table('event_departure_handoff_items')->whereNotNull('quantity_received')->update(['verified_revision' => 1]);
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva revisiones, autores y evidencias de la hoja digital.');
    }
};
