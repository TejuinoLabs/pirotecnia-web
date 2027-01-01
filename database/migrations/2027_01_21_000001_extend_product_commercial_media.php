<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_commercial_profiles', function (Blueprint $table) {
            $table->text('visual_features')->nullable();
        });
        Schema::table('product_presentations', function (Blueprint $table) {
            $table->json('commercial_content')->nullable();
        });
        Schema::table('website_commercial_media', function (Blueprint $table) {
            $table->foreignId('presentation_id')->nullable()->constrained('product_presentations')->restrictOnDelete();
            $table->string('title')->nullable();
            $table->boolean('is_public')->default(true);
            $table->timestamp('rights_confirmed_at')->nullable();
            $table->foreignId('rights_confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['profile_id', 'presentation_id', 'sort_order'], 'commercial_media_presentation_order');
        });
    }

    public function down(): void
    {
        Schema::table('website_commercial_media', function (Blueprint $table) {
            $table->dropIndex('commercial_media_presentation_order');
            $table->dropConstrainedForeignId('presentation_id');
            $table->dropConstrainedForeignId('rights_confirmed_by');
            $table->dropColumn(['title', 'is_public', 'rights_confirmed_at']);
        });
        Schema::table('product_presentations', fn (Blueprint $table) => $table->dropColumn('commercial_content'));
        Schema::table('website_commercial_profiles', fn (Blueprint $table) => $table->dropColumn('visual_features'));
    }
};
