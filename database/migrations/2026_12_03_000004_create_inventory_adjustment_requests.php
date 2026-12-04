<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_adjustment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('location_id')->constrained('inventory_locations');
            $table->decimal('quantity', 15, 3);
            $table->decimal('expected_quantity', 15, 3);
            $table->string('purpose');
            $table->text('notes');
            $table->string('status')->default('pending');
            $table->unsignedInteger('version')->default(1);
            $table->uuid('request_id');
            $table->string('fingerprint', 64);
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->text('reason')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
            $table->unique(['requested_by', 'request_id']);
            $table->index(['status', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_adjustment_requests');
    }
};
