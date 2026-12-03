<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->boolean('tracks_individual_assets')->default(false);
            // Conservative default: an administrator must explicitly classify non-regulated articles.
            $t->boolean('requires_document_review')->default(true);
        });
        Schema::create('inventory_capture_drafts', function (Blueprint $t) {
            $t->id();
            $t->uuid('request_id');
            $t->foreignId('user_id')->constrained('users');
            $t->string('status')->default('draft')->index();
            $t->unsignedInteger('version')->default(1);
            $t->json('conversation');
            $t->json('proposal')->nullable();
            $t->json('interpretation')->nullable();
            $t->json('receipt')->nullable();
            $t->string('error')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'request_id']);
        });
        Schema::create('inventory_capture_corrections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('draft_id')->unique()->constrained('inventory_capture_drafts');
            $t->foreignId('requested_by')->constrained('users');
            $t->foreignId('authorized_by')->nullable()->constrained('users');
            $t->text('reason');
            $t->string('status')->default('requested');
            $t->json('movement_ids')->nullable();
            $t->timestamps();
        });
        Schema::create('inventory_capture_evidence', function (Blueprint $t) {
            $t->id();
            $t->foreignId('draft_id')->constrained('inventory_capture_drafts');
            $t->string('path');
            $t->string('mime');
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64)->index();
            $t->text('transcription')->nullable();
            $t->timestamps();
            $t->unique(['draft_id', 'sha256']);
        });
        Schema::create('inventory_product_aliases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained('products');
            $t->string('normalized')->unique();
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('inventory_assets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained('products');
            $t->string('code')->unique();
            $t->string('serial_number')->nullable()->unique();
            $t->string('brand')->nullable();
            $t->string('model')->nullable();
            $t->string('condition')->default('good');
            $t->foreignId('location_id')->nullable()->constrained('inventory_locations');
            $t->foreignId('responsible_id')->nullable()->constrained('users');
            $t->timestamps();
        });
        Schema::create('inventory_capture_incidents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('draft_id')->constrained('inventory_capture_drafts');
            $t->foreignId('asset_id')->nullable()->constrained('inventory_assets');
            $t->foreignId('created_by')->constrained('users');
            $t->uuid('request_id');
            $t->text('description');
            $t->string('status')->default('open');
            $t->foreignId('resolved_by')->nullable()->constrained('users');
            $t->text('resolution')->nullable();
            $t->timestamps();
            $t->unique(['created_by', 'request_id']);
        });
        Schema::create('inventory_capture_custodies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('draft_id')->constrained('inventory_capture_drafts');
            $t->foreignId('product_id')->constrained('products');
            $t->foreignId('asset_id')->nullable()->constrained('inventory_assets');
            $t->foreignId('responsible_id')->constrained('users');
            $t->foreignId('event_id')->nullable()->constrained('events');
            $t->decimal('quantity', 14, 3);
            $t->decimal('returned_quantity', 14, 3)->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['inventory_capture_custodies', 'inventory_capture_incidents', 'inventory_assets', 'inventory_product_aliases', 'inventory_capture_evidence', 'inventory_capture_corrections', 'inventory_capture_drafts'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['tracks_individual_assets', 'requires_document_review']));
    }
};
