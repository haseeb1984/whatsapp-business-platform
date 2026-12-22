<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BillingTenantIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_cannot_reference_another_tenants_subscription(): void
    {
        $tenantA = Tenant::query()->create(['name' => 'Billing A', 'slug' => 'billing-a']);
        $tenantB = Tenant::query()->create(['name' => 'Billing B', 'slug' => 'billing-b']);
        $planId = (string) Str::uuid();
        $subscriptionId = (string) Str::uuid();

        DB::table('subscription_plans')->insert([
            'id' => $planId,
            'name' => 'Integrity Plan',
            'slug' => 'integrity-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => json_encode([]),
            'limits' => json_encode([]),
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_subscriptions')->insert([
            'id' => $subscriptionId,
            'tenant_id' => $tenantA->id,
            'subscription_plan_id' => $planId,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 1000,
            'plan_snapshot' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::transaction(function () use ($tenantA, $tenantB, $subscriptionId): void {
                DB::table('billing_invoices')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantB->id,
                'tenant_subscription_id' => $subscriptionId,
                'invoice_number' => 'JWA-TEST-CROSS-TENANT',
                'status' => 'unpaid',
                'currency' => 'PKR',
                'subtotal' => 1000,
                'discount_total' => 0,
                'total' => 1000,
                'line_items' => json_encode([]),
                'issued_at' => today(),
                'created_at' => now(),
                'updated_at' => now(),
                ]);
                $this->fail('A tenant invoice must not reference another tenant subscription.');
            });
        } catch (QueryException) {
            $this->assertDatabaseMissing('billing_invoices', ['invoice_number' => 'JWA-TEST-CROSS-TENANT']);
        }
    }

    public function test_payment_cannot_reference_another_tenants_invoice(): void
    {
        $tenantA = Tenant::query()->create(['name' => 'Payment A', 'slug' => 'payment-a']);
        $tenantB = Tenant::query()->create(['name' => 'Payment B', 'slug' => 'payment-b']);
        $user = User::query()->create([
            'name' => 'Payment Submitter',
            'email' => 'payment-submitter@example.test',
            'password' => 'StrongPassword123',
        ]);
        $invoiceId = (string) Str::uuid();

        DB::table('billing_invoices')->insert([
            'id' => $invoiceId,
            'tenant_id' => $tenantA->id,
            'tenant_subscription_id' => null,
            'invoice_number' => 'JWA-TEST-OWN-INVOICE',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 1000,
            'discount_total' => 0,
            'total' => 1000,
            'line_items' => json_encode([]),
            'issued_at' => today(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::transaction(function () use ($tenantB, $invoiceId, $user): void {
                DB::table('billing_payments')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantB->id,
                'billing_invoice_id' => $invoiceId,
                'billing_payment_method_id' => null,
                'submitted_by' => $user->id,
                'reviewed_by' => null,
                'amount' => 1000,
                'currency' => 'PKR',
                'transaction_reference' => 'CROSS-TENANT-REF-001',
                'receipt_path' => null,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
                ]);
                $this->fail('A payment must not reference another tenant invoice.');
            });
        } catch (QueryException) {
            $this->assertDatabaseMissing('billing_payments', ['transaction_reference' => 'CROSS-TENANT-REF-001']);
        }
    }
}
