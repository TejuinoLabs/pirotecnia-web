<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_season_payment_requests', function (Blueprint $t) {
            $t->foreignId('operation_id')->nullable()->constrained('commercial_operations')->restrictOnDelete();
        });
        Schema::create('pos_registers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $t->string('name', 100);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['location_id', 'name']);
        });
        Schema::create('pos_shifts', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
            $t->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $t->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $t->unsignedBigInteger('active_register')->nullable()->unique();
            $t->unsignedBigInteger('active_owner')->nullable()->unique();
            $t->string('status', 20)->default('open');
            $t->unsignedBigInteger('opening_cents');
            $t->bigInteger('expected_cents')->nullable();
            $t->unsignedBigInteger('counted_cents')->nullable();
            $t->foreignId('validated_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('opened_at');
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('pos_shift_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_id')->constrained('pos_shifts')->restrictOnDelete();
            $t->string('document_type', 20);
            $t->unsignedBigInteger('document_id');
            $t->unique(['document_type', 'document_id']);
            $t->bigInteger('cash_cents');
            $t->bigInteger('transfer_cents');
            $t->timestamp('created_at');
        });
        Schema::create('pos_authorizations', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('draft_id')->constrained('pos_drafts')->restrictOnDelete();
            $t->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->string('permission', 100);
            $t->string('fingerprint', 64);
            $t->json('limits');
            $t->text('reason');
            $t->string('status', 20)->default('pending');
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('decision_reason')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->index(['draft_id', 'status']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva turnos, cortes y autorizaciones; revierte mediante código compatible sin borrar historia.');
    }
};
