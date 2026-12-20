<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing identities stay on the compatibility resolver until explicitly migrated.
        Schema::table('users', fn (Blueprint $t) => $t->unsignedTinyInteger('authorization_version')->default(1));
        Schema::table('roles', fn (Blueprint $t) => $t->string('canonical_key', 40)->nullable()->unique());
        foreach (['role', 'permission'] as $kind) {
            Schema::create('authorization_'.$kind.'_assignments', function (Blueprint $t) use ($kind) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
                if ($kind === 'role') {
                    $t->foreignId('role_id')->constrained('roles')->restrictOnDelete();
                } else {
                    $t->string('permission');
                    $t->foreign('permission')->references('name')->on('permissions')->restrictOnDelete();
                }
                $t->string('scope_type', 32);
                $t->unsignedBigInteger('scope_id')->nullable();
                $t->timestamp('starts_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->json('limits')->nullable();
                $t->foreignId('granted_by')->constrained('users')->restrictOnDelete();
                $t->text('reason');
                $t->uuid('request_id');
                $t->string('payload_hash', 64);
                $t->timestamp('revoked_at')->nullable();
                $t->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
                $t->text('revocation_reason')->nullable();
                $t->timestamps();
                $t->unique(['user_id', 'request_id'], 'auth_'.$kind.'_request_unique');
                $t->index(['user_id', 'revoked_at', 'scope_type', 'scope_id'], 'auth_'.$kind.'_scope_index');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva concesiones y revocaciones. Recupera mediante código compatible, sin borrar historia de autorización.');
    }
};
