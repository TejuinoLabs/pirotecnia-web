<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_physical_preparation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_requirement_id')->unique()->constrained('event_requirements');
            $table->string('status');
            $table->foreignId('prepared_product_id')->nullable()->constrained('products');
            $table->decimal('prepared_quantity', 14, 3)->nullable();
            $table->string('requirement_fingerprint', 64);
            $table->json('snapshot');
            $table->foreignId('prepared_by')->constrained('users');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_physical_preparation_items');
    }
};
