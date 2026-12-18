<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('restaurant_tables', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name', 80);
            $table->unsignedSmallInteger('capacity');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'active', 'capacity']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE restaurant_tables ADD CONSTRAINT restaurant_tables_capacity_check CHECK (capacity BETWEEN 1 AND 50)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_tables');
    }
};
