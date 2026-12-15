<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_request_family_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('public_catalog_requests')->cascadeOnDelete();
            $table->foreignId('family_id')->constrained('product_families')->cascadeOnDelete();
            $table->string('account_email_hash', 64)->nullable()->index();
            $table->foreignId('granted_by')->constrained('users');
            $table->timestamps();
            $table->unique(['request_id', 'family_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_request_family_access');
    }
};
