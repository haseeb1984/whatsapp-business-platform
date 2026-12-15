<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('commerce_order_session_items', function (Blueprint $table): void {
            $table->decimal('unit_price_snapshot', 12, 2)->nullable();
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('base_unit_price', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('base_unit_price'));
        Schema::table('commerce_order_session_items', fn (Blueprint $table) => $table->dropColumn('unit_price_snapshot'));
    }
};
