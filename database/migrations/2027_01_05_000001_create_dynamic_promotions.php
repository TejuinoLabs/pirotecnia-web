<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_identities', function (Blueprint $t) {
            $t->id();
            $t->string('contact_hash', 64)->unique();
            $t->foreignId('client_id')->nullable()->constrained('clients');
            $t->timestamp('registered_at')->nullable();
            $t->timestamp('verified_at');
            $t->timestamps();
        });
        Schema::create('promotion_contacts', function (Blueprint $t) {
            $t->id();
            $t->string('contact_hash', 64)->index();
            $t->foreignId('client_id')->constrained('clients');
            $t->unique(['contact_hash', 'client_id']);
        });
        Schema::create('promotion_items', function (Blueprint $t) {
            $t->foreignId('product_id')->primary()->constrained('products');
            $t->string('classification')->default('unknown');
            $t->text('reason');
            $t->foreignId('reviewed_by')->constrained('users');
            $t->timestamp('reviewed_at');
        });
        Schema::create('promotion_segments', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->text('conditions');
            $t->timestamps();
        });
        Schema::create('promotion_group_members', function (Blueprint $t) {
            $t->id();
            $t->string('group_key', 100);
            $t->foreignId('client_id')->constrained('clients');
            $t->unique(['group_key', 'client_id']);
        });
        Schema::create('promotions', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedInteger('version')->default(1);
            $t->string('publication_state')->default('draft')->index();
            $t->timestamp('starts_at')->nullable()->index();
            $t->timestamp('ends_at')->nullable()->index();
            $t->integer('priority')->default(0);
            $t->text('configuration');
            $t->foreignId('updated_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('promotion_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('promotion_id')->constrained('promotions');
            $t->unsignedInteger('version');
            $t->text('snapshot');
            $t->foreignId('actor_id')->constrained('users');
            $t->timestamp('created_at');
            $t->unique(['promotion_id', 'version']);
        });
        Schema::create('promotion_purchases', function (Blueprint $t) {
            $t->foreignId('sale_id')->primary()->constrained('sales');
            $t->foreignId('identity_id')->nullable()->constrained('promotion_identities');
            $t->foreignId('client_id')->nullable()->constrained('clients');
            $t->string('channel', 20);
            $t->string('status', 20);
            $t->unsignedBigInteger('eligible_cents');
            $t->timestamp('completed_at');
            $t->index(['client_id', 'status', 'completed_at']);
            $t->index(['identity_id', 'status', 'completed_at']);
        });
        Schema::create('promotion_redemptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('promotion_id')->constrained('promotions');
            $t->unsignedInteger('version');
            $t->foreignId('identity_id')->nullable()->constrained('promotion_identities');
            $t->foreignId('client_id')->nullable()->constrained('clients');
            $t->foreignId('sale_id')->constrained('sales');
            $t->string('status')->default('confirmed');
            $t->string('channel', 20);
            $t->bigInteger('estimated_margin_cents')->default(0);
            $t->string('account_status', 20)->nullable();
            $t->boolean('first_purchase')->nullable();
            $t->unsignedBigInteger('discount_cents');
            $t->text('snapshot');
            $t->timestamps();
            $t->unique(['promotion_id', 'sale_id']);
            $t->index(['promotion_id', 'identity_id']);
            $t->index(['promotion_id', 'client_id']);
        });
        Schema::create('promotion_runtime', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->text('value');
            $t->timestamp('updated_at')->nullable();
        });
        Schema::table('public_catalog_requests', function (Blueprint $t) {
            $t->foreignId('promotion_identity_id')->nullable()->constrained('promotion_identities');
            $t->text('promotion_estimate')->nullable();
            $t->string('promotion_code', 40)->nullable();
        });
        Schema::table('pos_drafts', function (Blueprint $t) {
            $t->string('promotion_code', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_drafts', function (Blueprint $t) {
            $t->dropColumn('promotion_code');
        });
        Schema::table('public_catalog_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('promotion_identity_id');
            $t->dropColumn(['promotion_estimate', 'promotion_code']);
        });
        foreach (['promotion_runtime', 'promotion_redemptions', 'promotion_purchases', 'promotion_versions', 'promotions', 'promotion_group_members', 'promotion_segments', 'promotion_items', 'promotion_contacts', 'promotion_identities'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
