<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_deletion_requests', function (Blueprint $table): void {
            $table->char('customer_identifier_hash', 64)->nullable();
            $table->index(
                ['tenant_id', 'customer_identifier_hash', 'status'],
                'customer_deletion_identifier_lookup'
            );
        });
    }

    public function down(): void
    {
        Schema::table('customer_deletion_requests', function (Blueprint $table): void {
            $table->dropIndex('customer_deletion_identifier_lookup');
            $table->dropColumn('customer_identifier_hash');
        });
    }
};
