<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_incidents', function (Blueprint $t) {
            $t->string('origin_type')->nullable()->index();
            $t->unsignedBigInteger('origin_id')->nullable();
            $t->string('deduplication_key', 190)->nullable()->unique();
            $t->unsignedInteger('version')->default(1);
            $t->string('workflow_stage')->default('detected');
            $t->foreignId('subject_user_id')->nullable()->constrained('users');
            $t->foreignId('assigned_to')->nullable()->constrained('users');
            $t->string('responsibility')->default('undetermined');
            $t->unsignedBigInteger('confirmed_cost_cents')->default(0);
            $t->text('review_notes')->nullable();
            $t->text('corrective_action')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->dateTime('decision_at')->nullable();
            $t->dateTime('closed_at')->nullable();
        });
        Schema::table('event_collections', fn (Blueprint $t) => $t->dateTime('intake_due_at')->nullable()->index());
        Schema::create('event_operation_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('version')->default(1);
            foreach (['collection_reminder_hours', 'collection_escalation_hours', 'intake_reminder_hours', 'intake_escalation_hours', 'transfer_expiry_hours'] as $field) {
                $t->unsignedInteger($field);
            }
            $t->unsignedBigInteger('high_value_threshold_cents');
            $t->foreignId('updated_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        DB::table('event_operation_settings')->insert(['id' => 1, 'version' => 1, 'collection_reminder_hours' => 12, 'collection_escalation_hours' => 24, 'intake_reminder_hours' => 12, 'intake_escalation_hours' => 24, 'transfer_expiry_hours' => 12, 'high_value_threshold_cents' => 100000, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('event_operation_cuts', function (Blueprint $t) {
            $t->id();
            $t->date('day');
            $t->string('timezone', 80);
            $t->string('scope_key', 100);
            $t->foreignId('warehouse_location_id')->nullable()->constrained('inventory_locations');
            $t->foreignId('created_by')->constrained('users');
            $t->dateTime('cutoff_at');
            $t->unsignedInteger('version')->default(1);
            $t->string('fingerprint', 64);
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['day', 'timezone', 'scope_key'], 'event_cut_day_scope_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva expedientes, cortes y decisiones; usa reversión compatible.');
    }
};
