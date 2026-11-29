<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->boolean('is_internal')->default(false)->index();
            $table->string('internal_key', 40)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropUnique(['internal_key']);
            $table->dropColumn('internal_key');
            $table->dropIndex(['is_internal']);
            $table->dropColumn('is_internal');
        });
    }
};
