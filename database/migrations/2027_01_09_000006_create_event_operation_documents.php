<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_operation_documents', function (Blueprint $t) {
            $t->id();
            $t->string('kind');
            $t->unsignedBigInteger('resource_id');
            $t->boolean('financial')->default(false);
            $t->unsignedInteger('revision');
            $t->string('fingerprint', 64);
            $t->json('snapshot');
            $t->foreignId('generated_by')->constrained('users');
            $t->timestamps();
            $t->unique(['kind', 'resource_id', 'financial', 'revision'], 'event_document_revision_unique');
            $t->index(['kind', 'resource_id', 'financial', 'fingerprint'], 'event_document_source');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Las revisiones impresas son históricas; conserva sus datos al revertir.');
    }
};
