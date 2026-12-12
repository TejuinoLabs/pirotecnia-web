<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_platform_settings', function (Blueprint $t) {
            $t->id();
            $t->json('configuration');
            $t->unsignedInteger('revision')->default(1);
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::table('website_event_requests', function (Blueprint $t) {
            $t->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('expires_at')->nullable()->index();
            $t->timestamp('last_activity_at')->nullable();
        });
        Schema::create('website_request_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->constrained('website_event_requests')->restrictOnDelete();
            $t->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('action', 60);
            $t->json('details');
            $t->timestamp('created_at');
        });
        Schema::create('website_request_media', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->constrained('website_event_requests')->restrictOnDelete();
            $t->string('path')->unique();
            $t->string('mime', 60);
            $t->string('name');
            $t->timestamp('created_at');
        });
        Schema::create('website_verifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('purpose', 40);
            $t->foreignId('request_id')->nullable()->constrained('website_event_requests')->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('identity_hash', 64)->index();
            $t->text('delivery')->nullable(); // encrypted delivery envelope; erased after sending/consumption
            $t->string('secret_hash', 64);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });
        Schema::create('website_verification_cooldowns', function (Blueprint $t) {
            $t->string('identity_hash', 64)->primary();
            $t->uuid('challenge_id')->nullable();
            $t->timestamp('next_allowed_at');
        });
        Schema::create('website_profiles', function (Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $t->boolean('public_registration')->default(false);
            $t->json('preferences')->nullable();
            $t->timestamp('consented_at')->nullable();
            $t->timestamps();
        });
        Schema::create('website_customer_actions', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('request_id')->nullable()->constrained('website_event_requests')->restrictOnDelete();
            $t->foreignId('client_id')->nullable()->constrained('clients')->restrictOnDelete();
            $t->foreignId('event_id')->nullable()->constrained('events')->restrictOnDelete();
            $t->string('type', 40)->index();
            $t->text('payload'); // encrypted; changes never mutate a contract automatically
            $t->string('payload_hash', 64);
            $t->string('status', 30)->default('pending');
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('review_notes')->nullable();
            $t->timestamps();
        });
        Schema::create('website_quotation_publications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('request_id')->unique()->constrained('website_event_requests')->restrictOnDelete();
            $t->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $t->text('snapshot'); // encrypted customer-safe projection of the existing proposal
            $t->string('fingerprint', 64);
            $t->timestamp('valid_until');
            $t->timestamp('accepted_at')->nullable();
            $t->foreignId('published_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('website_recognitions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $t->string('level', 40);
            $t->text('service_benefit');
            $t->text('criteria_reference');
            $t->date('starts_on');
            $t->date('expires_on')->nullable();
            $t->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('website_publication_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('content_id')->unique()->constrained('website_contents')->restrictOnDelete();
            $t->foreignId('version_id')->constrained('website_revisions')->restrictOnDelete();
            $t->timestamp('publish_at')->index();
            $t->timestamp('expires_at')->nullable();
            $t->foreignId('scheduled_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::table('public_catalog_entries', function (Blueprint $t) {
            $t->string('publication_state', 20)->default('draft');
            $t->boolean('non_regulated_offering')->default(false);
            $t->timestamp('visible_from')->nullable();
            $t->timestamp('visible_until')->nullable();
            $t->text('public_description')->nullable();
        });
    }

    public function down(): void
    {
        // This increment stores verification, grants and customer history: rollback requires an explicit archival plan.
        foreach (['website_customer_actions', 'website_quotation_publications', 'website_recognitions', 'website_request_history', 'website_request_media', 'website_profiles', 'website_publication_schedules', 'website_platform_settings'] as $table) {
            if (\Illuminate\Support\Facades\DB::table($table)->exists()) {
                throw new RuntimeException('Conserva y archiva el historial del portal antes de revertir este incremento.');
            }
        }
        if (\Illuminate\Support\Facades\DB::table('public_catalog_entries')->where('publication_state', '!=', 'draft')->orWhere('non_regulated_offering', true)->orWhereNotNull('public_description')->orWhereNotNull('visible_from')->orWhereNotNull('visible_until')->exists()) {
            throw new RuntimeException('Archiva las autorizaciones y vigencias públicas antes de revertir.');
        }
        Schema::table('public_catalog_entries', fn (Blueprint $t) => $t->dropColumn(['publication_state', 'non_regulated_offering', 'visible_from', 'visible_until', 'public_description']));
        foreach (['website_publication_schedules', 'website_recognitions', 'website_quotation_publications', 'website_customer_actions', 'website_profiles', 'website_verification_cooldowns', 'website_verifications', 'website_request_media', 'website_request_history'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('website_event_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('assigned_to');
            $t->dropColumn(['expires_at', 'last_activity_at']);
        });
        Schema::dropIfExists('website_platform_settings');
    }
};
