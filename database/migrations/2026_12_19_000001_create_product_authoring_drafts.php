<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_authoring_drafts', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete();
            $t->unsignedInteger('revision')->default(0);
            $t->string('status', 20)->default('open');
            $t->unsignedTinyInteger('step')->default(1);
            $t->text('payload');
            $t->timestamps();
            $t->index(['owner_id', 'product_id', 'status']);
        });
        Schema::create('product_attribute_roles', function (Blueprint $t) {
            $t->foreignId('attribute_definition_id')->constrained('attribute_definitions')->cascadeOnDelete();
            $t->foreignId('product_role_id')->constrained('product_roles')->cascadeOnDelete();
            $t->primary(['attribute_definition_id', 'product_role_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Los borradores conservan trabajo recuperable; revisar respaldo antes de revertir.');
    }
};
