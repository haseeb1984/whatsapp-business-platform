<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('commerce_order_sessions', function (Blueprint $table): void {
            $table->string('fulfillment_type', 16)->nullable()->after('shipping_address');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('fulfillment_type', 16)->nullable()->after('shipping_address');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('fulfillment_type');
        });

        Schema::table('commerce_order_sessions', function (Blueprint $table): void {
            $table->dropColumn('fulfillment_type');
        });
    }
};
