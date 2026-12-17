<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('commerce_order_sessions', function (Blueprint $table): void {
            $table->decimal('shipping_fee_snapshot', 12, 2)->default(0);
            $table->string('delivery_zone_name', 120)->nullable();
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('delivery_zone_name', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('delivery_zone_name'));
        Schema::table('commerce_order_sessions', function (Blueprint $table): void {
            $table->dropColumn(['shipping_fee_snapshot', 'delivery_zone_name']);
        });
    }
};
