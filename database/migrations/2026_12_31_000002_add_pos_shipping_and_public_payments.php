<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_drafts', fn (Blueprint $t) => $t->unsignedBigInteger('shipping_cents')->default(0));
        Schema::table('sales', fn (Blueprint $t) => $t->decimal('shipping_cost', 12, 2)->default(0));
        Schema::create('public_request_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id')->unique();
            $t->uuid('uuid')->unique();
            $t->string('provider_id')->nullable()->unique();
            $t->string('status')->default('created');
            $t->unsignedBigInteger('amount_cents');
            $t->string('currency', 3)->default('MXN');
            $t->char('snapshot_hash', 64);
            $t->text('checkout_url')->nullable();
            $t->text('provider_request');
            $t->dateTime('provider_updated_at', 6)->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
            $t->foreign('request_id')->references('id')->on('public_catalog_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_request_payments');
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('shipping_cost'));
        Schema::table('pos_drafts', fn (Blueprint $t) => $t->dropColumn('shipping_cents'));
    }
};
