<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->unsignedInteger('edit_revision')->default(0);
            $t->string('client_permit', 100)->nullable();
        });
        Schema::table('operational_sale_items', function (Blueprint $t) {
            $t->unsignedInteger('sale_revision')->default(0);
            $t->dropUnique(['sale_id', 'product_id', 'price_tier']);
            $t->unique(['sale_id', 'product_id', 'price_tier', 'sale_revision'], 'sale_items_revision_unique');
        });
        Schema::create('sale_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained('sales');
            $t->unsignedInteger('revision');
            $t->foreignId('actor_id')->constrained('users');
            $t->longText('snapshot');
            $t->string('reason', 1000)->nullable();
            $t->timestamps();
            $t->unique(['sale_id', 'revision']);
        });
    }

    public function down(): void
    {
        if (DB::table('sale_revisions')->exists() || DB::table('sales')->where('edit_revision', '>', 0)->exists()) {
            throw new RuntimeException('Conserva las revisiones de ventas y sus referencias de inventario.');
        }
        Schema::dropIfExists('sale_revisions');
        Schema::table('operational_sale_items', function (Blueprint $t) {
            $t->dropUnique('sale_items_revision_unique');
            $t->dropColumn('sale_revision');
            $t->unique(['sale_id', 'product_id', 'price_tier']);
        });
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn(['edit_revision', 'client_permit']));
    }
};
