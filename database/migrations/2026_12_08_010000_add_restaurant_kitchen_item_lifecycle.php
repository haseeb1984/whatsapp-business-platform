<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('kitchen_status', 20)->default('queued');
            $table->timestampTz('kitchen_started_at')->nullable();
            $table->timestampTz('kitchen_ready_at')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE order_items ADD CONSTRAINT order_items_kitchen_status_check CHECK (kitchen_status IN ('queued', 'preparing', 'ready', 'cancelled'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE order_items DROP CONSTRAINT IF EXISTS order_items_kitchen_status_check');
        }

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn(['kitchen_status', 'kitchen_started_at', 'kitchen_ready_at']);
        });
    }
};
