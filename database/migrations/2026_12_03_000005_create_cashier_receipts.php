<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->unique()->constrained('sales');
            $t->foreignId('received_by')->constrained('users');
            $t->bigInteger('amount_cents');
            $t->string('method')->default('cash');
            $t->json('receipt');
            $t->timestamps();
        });
        Schema::create('sale_cancellation_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained('sales');
            $t->foreignId('requested_by')->constrained('users');
            $t->uuid('request_id');
            $t->string('status')->default('pending');
            $t->text('reason');
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->text('decision_reason')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->unique(['requested_by', 'request_id']);
            $t->index(['sale_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_cancellation_requests');
        Schema::dropIfExists('cashier_receipts');
    }
};
