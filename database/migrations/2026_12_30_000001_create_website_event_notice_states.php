<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_event_notice_states', function (Blueprint $table) {
            $table->foreignId('event_id')->primary()->constrained('events')->restrictOnDelete();
            $table->string('status', 40);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_event_notice_states');
    }
};
