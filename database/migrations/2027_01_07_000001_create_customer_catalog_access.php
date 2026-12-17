<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_catalog_requests', function (Blueprint $table) {
            $table->foreignId('catalog_client_id')->nullable()->constrained('clients')->restrictOnDelete();
            $table->foreignId('catalog_client_type_id')->nullable()->constrained('client_types')->restrictOnDelete();
        });
        Schema::create('public_customer_catalog_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->unique()->constrained('clients')->restrictOnDelete();
            $table->foreignId('client_type_id')->constrained('client_types')->restrictOnDelete();
            $table->string('email_hash', 64)->unique();
            $table->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('public_customer_catalog_access')->exists() || DB::table('public_catalog_requests')->whereNotNull('catalog_client_id')->exists()) {
            throw new RuntimeException('No se puede retirar el esquema con habilitaciones o pedidos de clientes registrados.');
        }
        Schema::dropIfExists('public_customer_catalog_access');
        Schema::table('public_catalog_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('catalog_client_id');
            $table->dropConstrainedForeignId('catalog_client_type_id');
        });
    }
};
