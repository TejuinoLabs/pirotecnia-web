<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $t) {
            $t->boolean('active')->default(true);
            $t->boolean('permissions_configured')->default(false);
        });
        Schema::create('permissions', function (Blueprint $t) {
            $t->string('name')->primary();
            $t->string('module');
            $t->boolean('sensitive')->default(false);
        });
        Schema::create('role_permissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('role_id')->constrained('roles');
            $t->string('permission');
            $t->foreign('permission')->references('name')->on('permissions');
            $t->unique(['role_id', 'permission']);
        });
        Schema::create('user_permission_denials', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users');
            $t->string('permission');
            $t->unique(['user_id', 'permission']);
        });
        Schema::create('authorization_scopes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users');
            $t->string('kind');
            $t->unsignedBigInteger('resource_id');
            $t->unique(['user_id', 'kind', 'resource_id']);
        });
        Schema::table('inventory_audits', function (Blueprint $t) {
            $t->uuid('request_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_audits', fn (Blueprint $t) => $t->dropColumn('request_id'));
        foreach (['authorization_scopes', 'user_permission_denials', 'role_permissions', 'permissions'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn(['active', 'permissions_configured']));
    }
};
