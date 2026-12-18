<?php

namespace Tests\Feature;

use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BillingPortalPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_billing_page_does_not_expose_receipt_storage_paths_or_internal_payment_fields(): void
    {
        $user = User::query()->create([
            'name' => 'Billing Owner',
            'email' => 'billing-owner@example.test',
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $tenant = Tenant::query()->create([
            'name' => 'Billing Privacy Workspace',
            'slug' => 'billing-privacy-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        $invoice = BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'invoice_number' => 'JWA-202612-PRIVACY',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 2500,
            'discount_total' => 0,
            'total' => 2500,
            'line_items' => [['type' => 'subscription', 'description' => 'Growth', 'quantity' => 1, 'unit_price' => 2500, 'total' => 2500]],
            'issued_at' => today(),
            'due_at' => today()->addDays(7),
        ]);

        BillingPayment::query()->create([
            'tenant_id' => $tenant->id,
            'billing_invoice_id' => $invoice->id,
            'billing_payment_method_id' => null,
            'submitted_by' => $user->id,
            'reviewed_by' => null,
            'amount' => 2500,
            'currency' => 'PKR',
            'transaction_reference' => 'PRIVACY-TEST-REFERENCE',
            'receipt_path' => 'billing-receipts/private-receipt.pdf',
            'status' => 'pending',
            'customer_note' => 'Private customer note',
            'review_note' => null,
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Index')
                ->has('invoices', 1)
                ->has('invoices.0.payments', 1)
                ->where('invoices.0.payments.0.transaction_reference', 'PRIVACY-TEST-REFERENCE')
                ->missing('invoices.0.payments.0.receipt_path')
                ->missing('invoices.0.payments.0.customer_note')
                ->missing('invoices.0.payments.0.submitted_by')
                ->missing('invoices.0.payments.0.reviewed_by')
            );
    }
}
