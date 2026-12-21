<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_receipt_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('draft_id')->constrained('pos_drafts')->restrictOnDelete();
            $table->unsignedBigInteger('draft_revision');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->mediumText('snapshot');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_receipt_shares');
    }
};
