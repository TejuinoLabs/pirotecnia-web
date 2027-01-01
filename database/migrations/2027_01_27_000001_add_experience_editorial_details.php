<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_commercial_media', fn (Blueprint $table) => $table->foreignUuid('media_asset_id')->nullable()->constrained('website_media_assets')->restrictOnDelete());
        Schema::table('website_commercial_profiles', function (Blueprint $table) {
            $table->json('experience_details')->nullable();
            $table->json('experience_draft')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('website_commercial_media', fn (Blueprint $table) => $table->dropConstrainedForeignId('media_asset_id'));
        Schema::table('website_commercial_profiles', fn (Blueprint $table) => $table->dropColumn(['experience_details', 'experience_draft']));
    }
};
