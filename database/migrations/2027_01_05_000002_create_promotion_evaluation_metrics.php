<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_evaluations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('promotion_id')->constrained('promotions');
            $t->string('channel', 20);
            $t->string('stage', 20);
            $t->boolean('passed');
            $t->string('reason', 255);
            $t->timestamp('created_at');
            $t->index(['created_at', 'promotion_id', 'passed']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_evaluations');
    }
};
