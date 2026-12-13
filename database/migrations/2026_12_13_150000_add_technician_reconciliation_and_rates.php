<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technician_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->string('status', 30);
            $t->unsignedBigInteger('historical_paid_cents')->nullable();
            $t->date('historical_paid_on')->nullable();
            $t->text('notes')->nullable();
            $t->string('evidence_path')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('reviewed_at');
            $t->timestamps();
            $t->unique(['employee_id', 'event_id']);
            $t->index('status');
        });
        Schema::create('technician_default_rates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->unique()->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('base_cents')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        DB::table('permissions')->insertOrIgnore(['name' => 'technicians.reconcile', 'module' => 'technicians', 'sensitive' => true]);
        foreach (DB::table('roles')->whereIn('name', ['root', 'admin'])->where('permissions_configured', true)->pluck('id') as $role) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission' => 'technicians.reconcile']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('technician_default_rates');
        Schema::dropIfExists('technician_reconciliations');
    }
};
