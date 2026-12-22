<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const LEAD_CONVERSATION_CONSTRAINT = 'professional_service_leads_tenant_id_customer_id_conversation_id_foreign';

    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'customer_id', 'id'], 'conversations_tenant_customer_id_unique');
        });

        Schema::table('professional_service_leads', function (Blueprint $table): void {
            $table->dropForeign(['conversation_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // PostgreSQL can null only the optional reference column in this composite FK.
            DB::statement('ALTER TABLE professional_service_leads ADD CONSTRAINT ' . self::LEAD_CONVERSATION_CONSTRAINT . ' FOREIGN KEY (tenant_id, customer_id, conversation_id) REFERENCES conversations (tenant_id, customer_id, id) ON DELETE SET NULL (conversation_id)');
        } else {
            Schema::table('professional_service_leads', function (Blueprint $table): void {
                $table->foreign(['tenant_id', 'customer_id', 'conversation_id'], self::LEAD_CONVERSATION_CONSTRAINT)
                    ->references(['tenant_id', 'customer_id', 'id'])
                    ->on('conversations');
            });

            if (DB::getDriverName() === 'sqlite') {
                // SQLite cannot target one column in a composite SET NULL action.
                DB::statement(<<<'SQL'
                    CREATE TRIGGER professional_service_leads_clear_conversation_before_delete
                    BEFORE DELETE ON conversations
                    BEGIN
                        UPDATE professional_service_leads
                        SET conversation_id = NULL
                        WHERE conversation_id = OLD.id
                          AND tenant_id = OLD.tenant_id
                          AND customer_id = OLD.customer_id;
                    END
                SQL);
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS professional_service_leads_clear_conversation_before_delete');
        }

        Schema::table('professional_service_leads', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'customer_id', 'conversation_id']);
            $table->foreign('conversation_id')
                ->references('id')
                ->on('conversations')
                ->nullOnDelete();
        });

        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropUnique('conversations_tenant_customer_id_unique');
        });
    }
};
