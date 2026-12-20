<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->timestampTz('whatsapp_opted_out_at')->nullable();
            $table->string('whatsapp_opt_out_keyword', 32)->nullable();
            $table->timestampTz('whatsapp_opted_in_at')->nullable();
            $table->string('whatsapp_opt_in_keyword', 32)->nullable();
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'tenant_subscriptions_tenant_id_id_unique');
        });

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'billing_invoices_tenant_id_id_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            Schema::table('billing_invoices', function (Blueprint $table): void {
                $table->foreign(['tenant_id', 'tenant_subscription_id'], 'billing_invoices_tenant_subscription_same_tenant_fk')
                    ->references(['tenant_id', 'id'])->on('tenant_subscriptions');
            });
            Schema::table('billing_payments', function (Blueprint $table): void {
                $table->foreign(['tenant_id', 'billing_invoice_id'], 'billing_payments_invoice_same_tenant_fk')
                    ->references(['tenant_id', 'id'])->on('billing_invoices')->cascadeOnDelete();
            });
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE TRIGGER billing_invoices_same_tenant_subscription_insert
                BEFORE INSERT ON billing_invoices
                WHEN NEW.tenant_subscription_id IS NOT NULL
                 AND NOT EXISTS (
                    SELECT 1 FROM tenant_subscriptions
                    WHERE id = NEW.tenant_subscription_id AND tenant_id = NEW.tenant_id
                 )
                BEGIN
                    SELECT RAISE(ABORT, 'billing invoice subscription must belong to the same tenant');
                END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER billing_invoices_same_tenant_subscription_update
                BEFORE UPDATE OF tenant_id, tenant_subscription_id ON billing_invoices
                WHEN NEW.tenant_subscription_id IS NOT NULL
                 AND NOT EXISTS (
                    SELECT 1 FROM tenant_subscriptions
                    WHERE id = NEW.tenant_subscription_id AND tenant_id = NEW.tenant_id
                 )
                BEGIN
                    SELECT RAISE(ABORT, 'billing invoice subscription must belong to the same tenant');
                END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER billing_payments_same_tenant_invoice_insert
                BEFORE INSERT ON billing_payments
                WHEN NOT EXISTS (
                    SELECT 1 FROM billing_invoices
                    WHERE id = NEW.billing_invoice_id AND tenant_id = NEW.tenant_id
                )
                BEGIN
                    SELECT RAISE(ABORT, 'billing payment invoice must belong to the same tenant');
                END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER billing_payments_same_tenant_invoice_update
                BEFORE UPDATE OF tenant_id, billing_invoice_id ON billing_payments
                WHEN NOT EXISTS (
                    SELECT 1 FROM billing_invoices
                    WHERE id = NEW.billing_invoice_id AND tenant_id = NEW.tenant_id
                )
                BEGIN
                    SELECT RAISE(ABORT, 'billing payment invoice must belong to the same tenant');
                END
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE billing_payments DROP CONSTRAINT billing_payments_invoice_same_tenant_fk');
            DB::statement('ALTER TABLE billing_invoices DROP CONSTRAINT billing_invoices_tenant_subscription_same_tenant_fk');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS billing_payments_same_tenant_invoice_insert');
            DB::statement('DROP TRIGGER IF EXISTS billing_payments_same_tenant_invoice_update');
            DB::statement('DROP TRIGGER IF EXISTS billing_invoices_same_tenant_subscription_insert');
            DB::statement('DROP TRIGGER IF EXISTS billing_invoices_same_tenant_subscription_update');
        }

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->dropUnique('billing_invoices_tenant_id_id_unique');
        });
        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->dropUnique('tenant_subscriptions_tenant_id_id_unique');
        });
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['whatsapp_opted_out_at', 'whatsapp_opt_out_keyword', 'whatsapp_opted_in_at', 'whatsapp_opt_in_keyword']);
        });
    }
};
