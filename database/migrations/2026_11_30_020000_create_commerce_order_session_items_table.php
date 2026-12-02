<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('commerce_order_sessions', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'commerce_sessions_tenant_id_unique');
        });
        Schema::create('commerce_order_session_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('session_id');
            $table->uuid('product_id');
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id','session_id'])->references(['tenant_id','id'])->on('commerce_order_sessions')->cascadeOnDelete();
            $table->foreign(['tenant_id','product_id'])->references(['tenant_id','id'])->on('products')->restrictOnDelete();
            $table->unique(['tenant_id','session_id','product_id'],'commerce_session_items_product_unique');
            $table->index(['tenant_id','session_id']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('commerce_order_session_items');
        Schema::table('commerce_order_sessions', fn(Blueprint $table)=>$table->dropUnique('commerce_sessions_tenant_id_unique'));
    }
};
