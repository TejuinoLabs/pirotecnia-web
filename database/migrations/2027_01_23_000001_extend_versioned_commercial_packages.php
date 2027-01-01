<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('package_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('number');
            $t->string('status', 24)->default('draft');
            $t->unsignedInteger('revision')->default(1);
            $t->json('content');
            $t->foreignId('based_on_id')->nullable()->constrained('package_versions')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->foreignId('published_by')->nullable()->constrained('users');
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->unique(['package_id', 'number']);
            $t->index(['package_id', 'status']);
        });
        Schema::table('packages', function (Blueprint $t) {
            $t->string('package_kind', 24)->nullable();
            $t->foreignId('current_version_id')->nullable()->constrained('package_versions')->restrictOnDelete();
        });
        Schema::table('package_requirements', function (Blueprint $t) {
            $t->foreignId('package_version_id')->nullable()->constrained('package_versions')->restrictOnDelete();
            $t->string('label')->nullable();
            $t->text('description')->nullable();
            $t->string('commercial_unit', 100)->nullable();
            $t->decimal('commercial_quantity', 14, 3)->nullable();
            $t->foreignId('presentation_id')->nullable()->constrained('product_presentations')->restrictOnDelete();
            $t->boolean('requires_validation')->default(false);
        });
        Schema::table('event_package', function (Blueprint $t) {
            $t->foreignId('package_version_id')->nullable()->constrained('package_versions')->restrictOnDelete();
            $t->json('contract_snapshot')->nullable();
            $t->json('selected_options')->nullable();
        });
        Schema::table('event_requirements', function (Blueprint $t) {
            $t->foreignId('package_version_id')->nullable()->constrained('package_versions')->restrictOnDelete();
            $t->string('label')->nullable();
            $t->text('description')->nullable();
            $t->string('commercial_unit', 100)->nullable();
            $t->decimal('commercial_quantity', 14, 3)->nullable();
            $t->foreignId('presentation_id')->nullable()->constrained('product_presentations')->restrictOnDelete();
            $t->boolean('requires_validation')->default(false);
        });
        Schema::create('event_requirement_validations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_requirement_id')->constrained()->restrictOnDelete();
            $t->foreignId('validated_by')->constrained('users');
            $t->string('assignment_fingerprint', 64);
            $t->boolean('no_physical_products')->default(false);
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['event_requirement_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_requirement_validations');
        foreach (['event_requirements', 'package_requirements'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('package_version_id');
                $t->dropConstrainedForeignId('presentation_id');
                $t->dropColumn(['label', 'description', 'commercial_unit', 'commercial_quantity', 'requires_validation']);
            });
        }
        Schema::table('event_package', function (Blueprint $t) {
            $t->dropConstrainedForeignId('package_version_id');
            $t->dropColumn(['contract_snapshot', 'selected_options']);
        });
        Schema::table('packages', function (Blueprint $t) {
            $t->dropConstrainedForeignId('current_version_id');
            $t->dropColumn('package_kind');
        });
        Schema::dropIfExists('package_versions');
    }
};
