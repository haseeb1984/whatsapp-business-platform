<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('professional_service_leads', function (Blueprint $table): void {
            $table->dropForeign('professional_service_leads_conversation_id_foreign');
            $table->foreign(['tenant_id', 'conversation_id'], 'professional_leads_tenant_conversation_fk')
                ->references(['tenant_id', 'id'])
                ->on('conversations');
        });
    }

    public function down(): void
    {
        Schema::table('professional_service_leads', function (Blueprint $table): void {
            $table->dropForeign('professional_leads_tenant_conversation_fk');
            $table->foreign('conversation_id')
                ->references('id')
                ->on('conversations')
                ->nullOnDelete();
        });
    }
};
