<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_commercial_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->nullable()->unique()->constrained('products')->restrictOnDelete();
            $t->foreignId('package_id')->nullable()->unique()->constrained('packages')->restrictOnDelete();
            $t->string('name')->nullable();
            $t->string('slug', 180)->nullable();
            $t->text('summary')->nullable();
            $t->text('description')->nullable();
            $t->string('visual_category', 100)->nullable();
            $t->json('features')->nullable();
            $t->unsignedBigInteger('price_cents')->nullable();
            $t->boolean('show_price')->default(false);
            $t->boolean('featured')->default(false);
            $t->unsignedInteger('sort_order')->default(0);
            $t->string('status', 20)->default('draft')->index();
            $t->unsignedInteger('revision')->default(0);
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['status', 'sort_order']);
        });
        Schema::create('website_profile_event_types', function (Blueprint $t) {
            $t->foreignId('profile_id')->constrained('website_commercial_profiles')->cascadeOnDelete();
            $t->foreignId('event_type_id')->constrained('event_types')->restrictOnDelete();
            $t->primary(['profile_id', 'event_type_id']);
        });
        Schema::create('website_portfolio_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->nullable()->constrained('events')->restrictOnDelete();
            $t->foreignId('event_type_id')->nullable()->constrained('event_types')->restrictOnDelete();
            $t->string('title');
            $t->string('slug', 180);
            $t->text('description')->nullable();
            $t->string('category', 100)->nullable();
            $t->string('public_location')->nullable();
            $t->date('performed_on')->nullable()->index();
            $t->boolean('featured')->default(false);
            $t->string('status', 20)->default('draft')->index();
            $t->unsignedInteger('revision')->default(0);
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['status', 'featured']);
        });
        Schema::create('website_commercial_media', function (Blueprint $t) {
            $t->id();
            $t->foreignId('profile_id')->nullable()->constrained('website_commercial_profiles')->cascadeOnDelete();
            $t->foreignId('portfolio_id')->nullable()->constrained('website_portfolio_events')->cascadeOnDelete();
            $t->uuid('admin_media_id')->nullable();
            $t->foreign('admin_media_id')->references('id')->on('admin_media')->restrictOnDelete();
            $t->string('video_url', 2048)->nullable();
            $t->string('provider', 30)->nullable();
            $t->string('alt')->default('');
            $t->text('description')->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->boolean('is_cover')->default(false);
            $t->timestamps();
            $t->index(['profile_id', 'sort_order']);
            $t->index(['portfolio_id', 'sort_order']);
        });
        Schema::create('website_commercial_services', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->text('description')->nullable();
            $t->unsignedBigInteger('price_cents')->nullable();
            $t->boolean('published')->default(false)->index();
            $t->unsignedInteger('revision')->default(0);
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
        });
        Schema::table('website_event_requests', function (Blueprint $t) {
            $t->foreignId('event_type_id')->nullable()->constrained('event_types')->restrictOnDelete();
            $t->foreignId('package_id')->nullable()->constrained('packages')->restrictOnDelete();
            $t->foreignId('portfolio_id')->nullable()->constrained('website_portfolio_events')->restrictOnDelete();
            $t->string('municipality', 120)->nullable()->index();
            $t->unsignedBigInteger('estimate_cents')->nullable();
        });
        Schema::create('website_request_search_terms', function (Blueprint $t) {
            $t->foreignId('request_id')->constrained('website_event_requests')->cascadeOnDelete();
            $t->char('term_hash', 64)->index();
            $t->primary(['request_id', 'term_hash']);
        });
        Schema::table('website_quotation_publications', function (Blueprint $t) {
            $t->unsignedBigInteger('event_id')->nullable()->change();
            $t->unsignedInteger('current_version')->default(0);
            $t->string('commercial_status', 20)->nullable();
        });
        Schema::create('website_quotation_versions', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('publication_id')->constrained('website_quotation_publications')->restrictOnDelete();
            $t->unsignedInteger('number');
            $t->text('snapshot');
            $t->char('fingerprint', 64);
            $t->timestamp('valid_until');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['publication_id', 'number']);
        });
        Schema::create('website_commercial_identities', function (Blueprint $t) {
            $t->char('identity_hash', 64)->primary();
            $t->foreignId('client_id')->nullable()->constrained('clients')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('website_commercial_services')->exists() || \Illuminate\Support\Facades\DB::table('website_event_requests')->whereNotNull('estimate_cents')->exists() || \Illuminate\Support\Facades\DB::table('website_commercial_profiles')->exists() || \Illuminate\Support\Facades\DB::table('website_portfolio_events')->exists() || \Illuminate\Support\Facades\DB::table('website_quotation_versions')->exists()) {
            throw new RuntimeException('Conserva los registros comerciales; usa una migración hacia adelante.');
        }
        foreach (['website_commercial_identities', 'website_quotation_versions', 'website_request_search_terms'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('website_quotation_publications', function (Blueprint $t) {
            $t->dropColumn(['current_version', 'commercial_status']);
            $t->unsignedBigInteger('event_id')->nullable(false)->change();
        });
        Schema::table('website_event_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('event_type_id');
            $t->dropConstrainedForeignId('package_id');
            $t->dropConstrainedForeignId('portfolio_id');
            $t->dropColumn(['municipality', 'estimate_cents']);
        });
        foreach (['website_commercial_services', 'website_commercial_media', 'website_portfolio_events', 'website_profile_event_types', 'website_commercial_profiles'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
