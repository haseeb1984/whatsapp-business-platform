<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
            $table->foreign(['tenant_id', 'tenant_subscription_id'], 'billing_invoices_tenant_subscription_same_tenant_fk')
                ->references(['tenant_id', 'id'])->on('tenant_subscriptions');
        });
        Schema::table('billing_payments', function (Blueprint $table): void {
            $table->foreign(['tenant_id', 'billing_invoice_id'], 'billing_payments_invoice_same_tenant_fk')
                ->references(['tenant_id', 'id'])->on('billing_invoices')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('billing_payments', fn (Blueprint $table) => $table->dropForeign('billing_payments_invoice_same_tenant_fk'));
        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->dropForeign('billing_invoices_tenant_subscription_same_tenant_fk');
            $table->dropUnique('billing_invoices_tenant_id_id_unique');
        });
        Schema::table('tenant_subscriptions', fn (Blueprint $table) => $table->dropUnique('tenant_subscriptions_tenant_id_id_unique'));
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['whatsapp_opted_out_at', 'whatsapp_opt_out_keyword', 'whatsapp_opted_in_at', 'whatsapp_opt_in_keyword']);
        });
    }
};
