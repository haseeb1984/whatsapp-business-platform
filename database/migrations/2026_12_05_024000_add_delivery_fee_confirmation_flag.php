<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('commerce_order_sessions', function (Blueprint $table): void {
            $table->boolean('delivery_fee_pending')->default(false);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->boolean('delivery_fee_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('delivery_fee_pending'));
        Schema::table('commerce_order_sessions', fn (Blueprint $table) => $table->dropColumn('delivery_fee_pending'));
    }
};
