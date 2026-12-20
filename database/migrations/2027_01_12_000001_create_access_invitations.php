<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->unsignedBigInteger('session_version')->default(0));
        Schema::create('access_invitations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $t->string('token_hash', 64)->unique();
            $t->string('email_hash', 64);
            $t->boolean('activate_on_accept')->default(false);
            $t->timestamp('expires_at');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->timestamps();
            $t->index(['user_id', 'accepted_at', 'revoked_at'], 'access_invitation_user_state');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva invitaciones y versión de sesiones; recupera con código compatible sin reactivar sesiones revocadas.');
    }
};
