<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_request_customer_drafts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->unique()->constrained('public_catalog_requests');
            $t->unsignedInteger('version')->default(0);
            $t->unsignedInteger('base_revision');
            $t->text('payload');
            $t->uuid('last_operation_id')->nullable();
            $t->string('last_payload_hash', 64)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('public_request_customer_drafts')->exists()) {
            throw new RuntimeException('Conserva los borradores de los clientes antes de retirar la tabla.');
        }
        Schema::dropIfExists('public_request_customer_drafts');
    }
};
