<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->json('variants')->nullable();
        });
        Schema::table('commerce_order_sessions', function (Blueprint $table): void {
            $table->uuid('variant_id')->nullable();
        });
        Schema::table('commerce_order_session_items', function (Blueprint $table): void {
            $table->json('selected_variant')->nullable();
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->json('variant_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('variant_snapshot'));
        Schema::table('commerce_order_session_items', fn (Blueprint $table) => $table->dropColumn('selected_variant'));
        Schema::table('commerce_order_sessions', fn (Blueprint $table) => $table->dropColumn('variant_id'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('variants'));
    }
};
