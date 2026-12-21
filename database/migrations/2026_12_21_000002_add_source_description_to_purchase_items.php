<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_purchase_items', function (Blueprint $table) {
            $table->text('source_description')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('operational_purchase_items', function (Blueprint $table) {
            $table->dropColumn('source_description');
        });
    }
};
