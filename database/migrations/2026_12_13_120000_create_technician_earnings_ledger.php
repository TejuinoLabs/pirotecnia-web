<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Register new grants for the existing permission editor. Explicit denials remain authoritative.
        foreach (['view', 'configure', 'pay', 'reverse'] as $action) {
            $name = 'technicians.'.$action;
            \Illuminate\Support\Facades\DB::table('permissions')->insertOrIgnore(['name' => $name, 'module' => 'technicians', 'sensitive' => $action !== 'view']);
            foreach (\Illuminate\Support\Facades\DB::table('roles')->whereIn('name', ['root', 'admin'])->where('permissions_configured', true)->pluck('id') as $role) {
                \Illuminate\Support\Facades\DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission' => $name]);
            }
        }
        Schema::create('technician_compensations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('base_cents');
            $t->unsignedBigInteger('bonus_cents')->default(0);
            $t->unsignedBigInteger('allowance_cents')->default(0);
            $t->bigInteger('adjustment_cents')->default(0);
            $t->unsignedBigInteger('cancellation_cents')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['employee_id', 'event_id']);
        });
        Schema::create('technician_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->uuid('idempotency_key')->unique();
            $t->string('payload_hash', 64);
            $t->unsignedBigInteger('amount_cents');
            $t->string('method', 20);
            $t->date('paid_on')->index();
            $t->string('reference')->nullable();
            $t->text('notes')->nullable();
            $t->string('attachment_path')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('technician_payment_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_id')->constrained('technician_payments')->restrictOnDelete();
            $t->foreignId('compensation_id')->constrained('technician_compensations')->restrictOnDelete();
            $t->unsignedBigInteger('amount_cents');
            $t->unsignedInteger('compensation_version');
            $t->unique(['payment_id', 'compensation_id']);
        });
        Schema::create('technician_payment_reversals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_id')->unique()->constrained('technician_payments')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technician_payment_reversals');
        Schema::dropIfExists('technician_payment_allocations');
        Schema::dropIfExists('technician_payments');
        Schema::dropIfExists('technician_compensations');
    }
};
