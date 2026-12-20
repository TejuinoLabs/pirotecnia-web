<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_assets', function (Blueprint $t) {
            $t->foreignId('handoff_item_hold_id')->nullable()->constrained('event_departure_handoff_items');
        });
        Schema::table('event_departure_handoff_items', fn (Blueprint $t) => $t->json('received_asset_ids')->nullable());
    }

    public function down(): void
    {
        throw new RuntimeException('Conserva la evidencia de identificación y sus vínculos.');
    }
};
