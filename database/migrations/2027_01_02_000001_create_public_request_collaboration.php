<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_request_collaborations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->unique()->constrained('public_catalog_requests');
            $t->unsignedInteger('revision')->default(0);
            $t->text('original_snapshot');
            $t->text('snapshot');
            $t->string('phase', 30)->default('submitted');
            $t->unsignedInteger('proposal_revision')->nullable();
            $t->unsignedInteger('accepted_revision')->nullable();
            $t->unsignedInteger('customer_read_revision')->default(0);
            $t->timestamp('accepted_at')->nullable();
            $t->string('attention', 30)->default('administrator')->index();
            $t->timestamps();
        });
        Schema::create('public_request_activities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->constrained('public_catalog_requests');
            $t->unsignedInteger('revision');
            $t->uuid('operation_id');
            $t->string('payload_hash', 64);
            $t->string('actor_kind', 20);
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->string('action', 30);
            $t->text('payload');
            $t->timestamps();
            $t->unique(['request_id', 'operation_id']);
            $t->unique(['request_id', 'revision']);
        });
        Schema::create('public_request_access_challenges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('request_id')->constrained('public_catalog_requests');
            $t->string('session_hash', 64);
            $t->string('code_hash');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
            $t->index(['request_id', 'created_at']);
        });
        Schema::table('public_catalog_requests', function (Blueprint $t) {
            $t->index(['status', 'assigned_to', 'created_at'], 'public_requests_attention_idx');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('public_request_collaborations')->exists()) {
            throw new RuntimeException('Conserva el historial de colaboración y aceptaciones.');
        }
        Schema::dropIfExists('public_request_access_challenges');
        Schema::dropIfExists('public_request_activities');
        Schema::dropIfExists('public_request_collaborations');
        Schema::table('public_catalog_requests', fn (Blueprint $t) => $t->dropIndex('public_requests_attention_idx'));
    }
};
