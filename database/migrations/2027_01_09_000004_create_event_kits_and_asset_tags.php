<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->boolean('hybrid_asset_tracking')->default(false));
        Schema::table('inventory_assets', function (Blueprint $t) {
            $t->unsignedInteger('version')->default(1);
            $t->text('maintenance_notes')->nullable();
        });
        Schema::create('event_kit_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedInteger('version')->default(1);
            $t->json('components');
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('event_kits', function (Blueprint $t) {
            $t->id();
            $t->string('folio')->unique();
            $t->foreignId('template_id')->constrained('event_kit_templates');
            $t->unsignedInteger('version')->default(1);
            $t->json('components');
            $t->string('condition')->default('good');
            $t->foreignId('warehouse_location_id')->constrained('inventory_locations');
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('event_kit_loans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('kit_id')->constrained('event_kits');
            $t->foreignId('departure_id')->constrained('event_departures');
            $t->foreignId('assigned_by')->constrained('users');
            $t->string('status')->default('assigned');
            $t->json('snapshot');
            $t->text('notes')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->timestamps();
            $t->unique(['departure_id', 'kit_id']);
        });
        Schema::table('event_kits', fn (Blueprint $t) => $t->foreignId('active_loan_id')->nullable()->constrained('event_kit_loans'));
        Schema::create('event_kit_loan_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained('event_kit_loans');
            $t->foreignId('requirement_id')->nullable()->constrained('event_requirements');
            $t->foreignId('product_id')->constrained('products');
            $t->decimal('quantity_expected', 14, 3);
            $t->decimal('quantity_existing', 14, 3);
            $t->timestamps();
            $t->unique(['loan_id', 'product_id']);
        });
        Schema::create('inventory_identity_tags', function (Blueprint $t) {
            $t->id();
            $t->foreignId('asset_id')->nullable()->constrained('inventory_assets');
            $t->foreignId('kit_id')->nullable()->constrained('event_kits');
            $t->string('kind');
            $t->string('value_hash', 64)->unique();
            $t->uuid('public_token')->unique();
            $t->foreignId('created_by')->constrained('users');
            $t->dateTime('revoked_at')->nullable();
            $t->foreignId('revoked_by')->nullable()->constrained('users');
            $t->text('revocation_reason')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('No elimines identidades ni copias históricas de kits. Desactiva las funciones conservando datos.');
    }
};
