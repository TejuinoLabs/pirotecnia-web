<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_requirements', function (Blueprint $table) {
            $table->json('original_snapshot')->nullable();
        });
        Schema::table('requirement_allocations', function (Blueprint $table) {
            $table->foreignId('presentation_id')->nullable()->constrained('product_presentations')->restrictOnDelete();
            $table->json('actual_snapshot')->nullable();
            $table->foreignId('parent_allocation_id')->nullable()->constrained('requirement_allocations')->restrictOnDelete();
            $table->decimal('requirement_quantity', 14, 3)->nullable();
            $table->boolean('manual_assignment')->default(false);
            $table->boolean('stock_tracked')->default(true);
            $table->string('assignment_kind', 24)->nullable();
            $table->text('assignment_reason')->nullable();
            $table->index(['event_requirement_id', 'manual_assignment', 'status'], 'requirement_actual_preparation_state');
        });
    }

    public function down(): void
    {
        Schema::table('requirement_allocations', function (Blueprint $table) {
            $table->dropIndex('requirement_actual_preparation_state');
            $table->dropConstrainedForeignId('presentation_id');
            $table->dropConstrainedForeignId('parent_allocation_id');
            $table->dropColumn(['actual_snapshot', 'requirement_quantity', 'manual_assignment', 'stock_tracked', 'assignment_kind', 'assignment_reason']);
        });
        Schema::table('event_requirements', fn (Blueprint $table) => $table->dropColumn('original_snapshot'));
    }
};
