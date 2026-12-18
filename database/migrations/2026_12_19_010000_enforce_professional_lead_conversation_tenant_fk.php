<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('professional_service_leads', function (Blueprint $table): void {
            $table->dropForeign(['conversation_id']);
            $table->foreign(['tenant_id', 'conversation_id'])
                ->references(['tenant_id', 'id'])
                ->on('conversations');
        });
    }

    public function down(): void
    {
        Schema::table('professional_service_leads', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'conversation_id']);
            $table->foreign('conversation_id')
                ->references('id')
                ->on('conversations')
                ->nullOnDelete();
        });
    }
};
