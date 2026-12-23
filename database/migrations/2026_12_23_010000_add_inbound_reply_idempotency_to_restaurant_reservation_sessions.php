<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('restaurant_reservation_sessions', function (Blueprint $table): void {
            $table->uuid('last_inbound_message_id')->nullable();
            $table->text('last_reply')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_reservation_sessions', function (Blueprint $table): void {
            $table->dropColumn(['last_inbound_message_id', 'last_reply']);
        });
    }
};
