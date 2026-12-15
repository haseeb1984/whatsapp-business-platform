<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedSmallInteger('preparation_minutes')->nullable();
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->unsignedSmallInteger('preparation_minutes_snapshot')->nullable();
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestampTz('estimated_ready_at')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE products ADD CONSTRAINT products_preparation_minutes_check CHECK (preparation_minutes IS NULL OR preparation_minutes BETWEEN 1 AND 1440)');
            DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_preparation_snapshot_check CHECK (preparation_minutes_snapshot IS NULL OR preparation_minutes_snapshot BETWEEN 1 AND 1440)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_preparation_minutes_check');
            DB::statement('ALTER TABLE order_items DROP CONSTRAINT IF EXISTS order_items_preparation_snapshot_check');
        }
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('estimated_ready_at');
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('preparation_minutes_snapshot');
        });
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('preparation_minutes');
        });
    }
};
