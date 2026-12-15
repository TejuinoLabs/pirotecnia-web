<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_catalog_carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users');
            $table->unsignedBigInteger('revision')->default(0);
            $table->text('items');
            $table->timestamps();
        });
        Schema::create('public_catalog_cart_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('public_catalog_carts');
            $table->uuid('operation_id');
            $table->string('payload_hash', 64);
            $table->timestamp('created_at');
            $table->unique(['cart_id', 'operation_id'], 'public_cart_operation_unique');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('public_catalog_carts')->exists()) {
            throw new RuntimeException('Conserva los carritos guardados antes de retirar esta migración.');
        }
        Schema::dropIfExists('public_catalog_cart_operations');
        Schema::dropIfExists('public_catalog_carts');
    }
};
