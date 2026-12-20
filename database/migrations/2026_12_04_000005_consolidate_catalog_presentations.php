<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('product_presentations')->select('sku')->whereNotNull('sku')->groupBy('sku')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Existen REF duplicadas en presentaciones heredadas. Revisa y concilia antes de migrar; no se modificó el esquema.');
        }
        Schema::table('products', function (Blueprint $t) {
            $t->foreignId('catalog_parent_id')->nullable()->constrained('products');
            $t->string('catalog_handle')->nullable()->unique();
            $t->string('catalog_name')->nullable();
            $t->timestamp('catalog_archived_at')->nullable();
        });
        Schema::table('product_presentations', function (Blueprint $t) {
            $t->foreignId('inventory_product_id')->nullable()->unique()->constrained('products');
            $t->decimal('price', 14, 2)->nullable();
            $t->decimal('cost', 14, 2)->nullable();
            $t->boolean('equivalence_verified')->default(false);
            $t->string('inventory_mode', 24)->default('independent');
            $t->unique('sku', 'product_presentations_ref_unique');
        });
        Schema::table('product_csv_variants', function (Blueprint $t) {
            $t->foreignId('presentation_id')->nullable()->unique()->constrained('product_presentations');
        });
        Schema::table('operational_sale_items', function (Blueprint $t) {
            $t->foreignId('presentation_id')->nullable()->constrained('product_presentations');
        });
        Schema::create('product_catalog_repairs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('actor_id')->constrained('users');
            $t->string('file_hash', 64);
            $t->string('before_hash', 64);
            $t->string('after_hash', 64);
            $t->string('backup_hash', 64);
            $t->text('reason');
            $t->json('before_state');
            $t->json('result');
            $t->timestamp('reverted_at')->nullable();
            $t->timestamps();
        });
        Schema::create('product_catalog_mappings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('legacy_product_id')->unique()->constrained('products');
            $t->foreignId('catalog_product_id')->constrained('products');
            $t->foreignId('presentation_id')->unique()->constrained('product_presentations');
            $t->string('reference')->unique();
            $t->string('handle')->index();
            $t->uuid('repair_id')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->foreign('repair_id')->references('id')->on('product_catalog_repairs');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Usa la reversión auditada de catálogo; conserva referencias históricas y presentaciones.');
    }
};
