<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_event_requests', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('request_hash', 64);
            $t->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('client_id')->nullable()->constrained('clients')->restrictOnDelete();
            $t->foreignId('event_id')->nullable()->constrained('events')->restrictOnDelete();
            $t->date('requested_date')->index();
            $t->text('contact');
            $t->text('details');
            $t->string('status')->default('received')->index();
            $t->unsignedInteger('revision')->default(1);
            $t->timestamps();
        });
        Schema::create('website_customer_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $t->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $t->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('website_event_access', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $t->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $t->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['client_id', 'event_id']);
        });
        Schema::create('website_availability', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->string('status');
            $t->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('reviewed_at');
        });
        Schema::create('website_daily_metrics', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->string('metric', 40);
            $t->unsignedBigInteger('count')->default(0);
            $t->unique(['date', 'metric']);
        });
    }

    public function down(): void
    {
        foreach (['website_daily_metrics', 'website_availability', 'website_event_access', 'website_customer_links', 'website_event_requests'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
