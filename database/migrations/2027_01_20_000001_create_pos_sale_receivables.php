<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_sale_receivables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->unique()->constrained('sales')->restrictOnDelete();
            $table->bigInteger('total_cents');
            $table->foreignId('paid_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->text('payment_receipt')->nullable();
            $table->timestamps();
            $table->index(['paid_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_sale_receivables');
    }
};
