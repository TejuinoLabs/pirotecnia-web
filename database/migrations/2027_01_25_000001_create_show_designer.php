<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_visual_effects', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->uuid('request_id');
            $t->char('request_hash', 64);
            $t->string('name', 160);
            $t->string('category', 40);
            $t->string('directory');
            $t->char('sha256', 64);
            $t->unsignedInteger('width');
            $t->unsignedInteger('height');
            $t->unsignedInteger('duration_ms');
            $t->unsignedInteger('frame_count');
            $t->json('frames');
            $t->unsignedSmallInteger('atlas_count');
            $t->decimal('anchor_x', 8, 5)->default(.5);
            $t->decimal('anchor_y', 8, 5)->default(1);
            $t->decimal('default_scale', 8, 4)->default(1);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['created_by', 'request_id']);
            $t->index(['active', 'category']);
        });
        Schema::create('show_designs', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160);
            $t->foreignId('event_id')->nullable()->constrained('events')->restrictOnDelete();
            $t->foreignId('package_id')->nullable()->constrained('packages')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->uuid('request_id');
            $t->char('request_hash', 64);
            $t->string('status', 20)->default('draft');
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedInteger('duration_ms')->default(30000);
            $t->json('settings');
            $t->string('thumbnail_path')->nullable();
            $t->timestamps();
            $t->unique(['created_by', 'request_id']);
            $t->index(['status', 'updated_at']);
        });
        Schema::create('show_design_tracks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('show_design_id')->constrained('show_designs')->cascadeOnDelete();
            $t->string('name', 80);
            $t->unsignedSmallInteger('position');
            $t->string('color', 7)->default('#d90083');
            $t->timestamps();
            $t->index(['show_design_id', 'position']);
        });
        Schema::create('show_design_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('show_design_id')->constrained('show_designs')->cascadeOnDelete();
            $t->uuid('track_id');
            $t->foreign('track_id')->references('id')->on('show_design_tracks')->restrictOnDelete();
            $t->foreignId('effect_id')->constrained('product_visual_effects')->restrictOnDelete();
            $t->string('name', 160);
            $t->unsignedInteger('start_ms');
            $t->unsignedInteger('duration_ms');
            foreach (['x', 'y', 'anchor_x', 'anchor_y'] as $field) {
                $t->decimal($field, 9, 6);
            }
            $t->decimal('rotation', 9, 3)->default(0);
            $t->decimal('scale', 8, 4)->default(1);
            $t->decimal('opacity', 7, 5)->default(1);
            $t->integer('z_index')->default(0);
            $t->boolean('visible')->default(true);
            $t->boolean('locked')->default(false);
            $t->boolean('flip_x')->default(false);
            $t->uuid('group_id')->nullable();
            $t->timestamps();
            $t->index(['show_design_id', 'start_ms']);
        });
        Schema::create('show_design_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('show_design_id')->constrained('show_designs')->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->uuid('request_id');
            $t->char('request_hash', 64);
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['show_design_id', 'revision']);
            $t->unique(['created_by', 'request_id']);
        });
        Schema::create('show_design_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->uuid('request_id');
            $t->char('request_hash', 64);
            $t->json('composition');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['created_by', 'request_id']);
        });
        foreach (['view', 'manage', 'approve', 'effects.manage'] as $action) {
            $permission = 'shows.'.$action;
            DB::table('permissions')->insertOrIgnore(['name' => $permission, 'module' => 'shows', 'sensitive' => $action !== 'view']);
            foreach (DB::table('roles')->whereIn('name', ['root', 'admin'])->where('permissions_configured', true)->pluck('id') as $role) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission' => $permission]);
            }
        }
    }

    public function down(): void
    {
        foreach (['show_design_templates', 'show_design_versions', 'show_design_items', 'show_design_tracks', 'show_designs', 'product_visual_effects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
