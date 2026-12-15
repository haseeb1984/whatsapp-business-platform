<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->json('modifiers')->nullable();
        });
        Schema::table('commerce_order_session_items', function (Blueprint $table): void {
            $table->json('selected_modifiers')->nullable();
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->json('modifiers_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('modifiers_snapshot'));
        Schema::table('commerce_order_session_items', fn (Blueprint $table) => $table->dropColumn('selected_modifiers'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('modifiers'));
    }
};
