<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_presentations', function (Blueprint $t) {
            $t->string('qr_code')->nullable()->index();
        });
        Schema::table('inventory_product_aliases', function (Blueprint $t) {
            $t->dropUnique(['normalized']);
            $t->string('alias')->nullable();
            $t->string('kind', 16)->default('alias');
            $t->boolean('active')->default(true);
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->unique(['product_id', 'kind', 'normalized'], 'product_search_alias_unique');
            $t->index(['normalized', 'active']);
        });
        DB::table('inventory_product_aliases')->update(['alias' => DB::raw('normalized')]);
        Schema::create('product_families', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('normalized')->unique();
            $t->json('aliases');
            $t->boolean('active')->default(true)->index();
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('updated_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('product_family_product', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $t->foreignId('family_id')->constrained('product_families')->cascadeOnDelete();
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->unique(['product_id', 'family_id']);
            $t->index(['family_id', 'product_id']);
        });
        Schema::create('product_search_misses', function (Blueprint $t) {
            $t->id();
            $t->string('term');
            $t->string('normalized')->unique();
            $t->unsignedBigInteger('search_count')->default(1);
            $t->timestamp('last_searched_at')->index();
        });
    }

    // Preserving legacy aliases and ambiguities makes an automatic down destructive.
    public function down(): void
    {
        throw new RuntimeException('Migración aditiva de catálogo: restaura el respaldo revisado para revertir sin perder alias ambiguos.');
    }
};
