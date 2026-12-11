<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_catalog_settings', function (Blueprint $t) {
            $t->id();
            $t->json('configuration');
            $t->unsignedInteger('revision')->default(0);
            $t->foreignId('updated_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('public_catalog_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->unique()->constrained('products');
            $t->boolean('active')->default(false);
            $t->boolean('image_approved')->default(false);
            $t->string('approved_image_url', 2048)->nullable();
            $t->string('authorization_reference', 500);
            $t->foreignId('approved_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('public_catalog_requests', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('reference', 40)->unique();
            $t->string('payload_hash', 64);
            $t->text('customer'); // encrypted; never linked automatically to existing customers
            $t->json('items'); // immutable quoted prices, no private price lists
            $t->json('delivery_quote')->nullable(); // private origin/configuration snapshot
            $t->string('status', 30)->default('received')->index();
            $t->unsignedInteger('revision')->default(0);
            $t->foreignId('assigned_to')->nullable()->constrained('users');
            $t->foreignId('draft_id')->nullable()->unique()->constrained('pos_drafts');
            $t->string('review_notes', 1000)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('public_catalog_requests')->exists()) {
            throw new RuntimeException('Conserva las solicitudes públicas y su trazabilidad.');
        }
        Schema::dropIfExists('public_catalog_requests');
        Schema::dropIfExists('public_catalog_entries');
        Schema::dropIfExists('public_catalog_settings');
    }
};
