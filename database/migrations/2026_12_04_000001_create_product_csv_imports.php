<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_csv_variants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->unique()->constrained('products');
            $t->string('reference')->unique();
            $t->string('handle')->index();
            $t->string('base_name');
            $t->boolean('sold_by_weight')->default(false);
            $t->json('options');
            $t->string('barcode')->nullable();
            $t->unsignedInteger('position');
            $t->timestamps();
        });
        Schema::create('product_csv_imports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained('users');
            $t->string('file_hash', 64);
            $t->json('payload')->nullable();
            $t->json('summary');
            $t->json('result')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('product_csv_variants')->exists()) {
            throw new RuntimeException('Conserva los metadatos de variantes importadas; usa una versión de código compatible.');
        }
        Schema::dropIfExists('product_csv_imports');
        Schema::dropIfExists('product_csv_variants');
    }
};
