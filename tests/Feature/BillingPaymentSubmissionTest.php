<?php

namespace Tests\\Feature;

use App\\Models\\BillingInvoice;
use App\\Models\\BillingPayment;
use App\\Models\\BillingPaymentMethod;
use App\\Models\\Tenant;
use App\\Models\\User;
use App\\Support\\Tenancy\\TenantContext;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Http\\UploadedFile;
use Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Storage;
use Mockery;
use Tests\\TestCase;

class BillingPaymentSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_proof_is_not_submitted_when_private_receipt_storage_fails(): void
    {
        $user = User::query()->create([
            'name' => 'Billing Owner',
            'email' => 'receipt-storage-owner@example.test',
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $tenant = Tenant::query()->create([
            'name' => 'Receipt Storage Workspace',
            'slug' => 'receipt-storage-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        $invoice = TenantContext::runForTenant($tenant->id, function () use ($tenant): BillingInvoice {
            return BillingInvoice::query()->create([
                'tenant_id' => $tenant->id,
                'invoice_number' => 'JWA-'.now()->format('Ym').'-RECEIPT',
                'status' => 'unpaid',
                'currency' => 'PKR',
                'subtotal' => 2500,
                'discount_total' => 0,
                'total' => 2500,
                'line_items' => [['type' => 'onboarding', 'description' => 'Assisted onboarding', 'quantity' => 1, 'unit_price' => 2500, 'total' => 2500]],
                'issued_at' => today(),
                'due_at' => today()->addDays(7),
            ]);
        });

        $method = BillingPaymentMethod::query()->create([
            'name' => 'Bank Transfer',
            'type' => 'bank_transfer',
            'currency' => 'PKR',
            'is_active' => true,
            'is_public' => true,
            'sort_order' => 1,
        ]);

        $disk = Mockery::mock();
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/billing/invoices/'.$invoice->id.'/payments', [
                'billing_payment_method_id' => $method->id,
                'transaction_reference' => 'RECEIPT-STORAGE-FAILURE-001',
                'receipt' => UploadedFile::fake()->image('receipt.jpg'),
            ])
            ->assertSessionHasErrors('receipt');

        $this->assertSame(0, DB::table('billing_payments')->count());
    }
}
