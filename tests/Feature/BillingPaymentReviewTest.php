<?php

namespace Tests\Feature;

use App\Models\AssistedOnboardingRequest;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BillingPaymentReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['platform.admin_emails' => ['billing-admin@example.test']]);
    }

    public function test_tenant_member_cannot_download_a_private_payment_receipt(): void
    {
        [$admin, , , $payment] = $this->pendingSubscriptionPayment();
        Storage::fake('local');
        Storage::disk('local')->put('billing-receipts/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.pdf', 'private proof');
        $payment->update(['receipt_path' => 'billing-receipts/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.pdf']);

        $tenantUser = User::query()->create([
            'name' => 'Tenant Member',
            'email' => 'receipt-tenant-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'StrongPassword123',
        ]);
        $tenantUser->forceFill(['email_verified_at' => now()])->save();
        $payment->tenant->users()->attach($tenantUser->id, ['role' => 'business_admin', 'status' => 'active']);

        $this->actingAs($tenantUser)
            ->get(route('platform.billing.payments.receipt', $payment))
            ->assertForbidden();
    }

    public function test_verified_platform_admin_with_mfa_can_download_private_payment_receipt(): void
    {
        [$admin, , , $payment] = $this->pendingSubscriptionPayment();
        Storage::fake('local');
        Storage::disk('local')->put('billing-receipts/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.pdf', 'private proof');
        $payment->update(['receipt_path' => 'billing-receipts/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.pdf']);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->get(route('platform.billing.payments.receipt', $payment))
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_platform_admin_cannot_download_receipt_with_traversal_or_non_generated_path(): void
    {
        [$admin, , , $payment] = $this->pendingSubscriptionPayment();
        Storage::fake('local');
        Storage::disk('local')->put('private/secret.pdf', 'not a receipt');
        $payment->update(['receipt_path' => 'billing-receipts/../private/secret.pdf']);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->get(route('platform.billing.payments.receipt', $payment))
            ->assertNotFound();
    }

    public function test_invoice_marks_its_own_tenant_onboarding_request_paid(): void
    {
        [$admin, , $invoice, $payment] = $this->pendingSubscriptionPayment();
        $tenantId = $invoice->tenant_id;
        $onboardingRequest = TenantContext::runForTenant($tenantId, function () use ($tenantId): AssistedOnboardingRequest {
            return AssistedOnboardingRequest::query()->create([
                'tenant_id' => $tenantId,
                'package_name_snapshot' => 'Workspace onboarding',
                'setup_fee_snapshot' => 5000,
                'currency_snapshot' => 'PKR',
                'contact_name' => 'Workspace Contact',
                'business_name' => 'Workspace Business',
                'email' => 'workspace-contact@example.test',
                'phone' => '+923001112233',
                'business_type' => 'retail',
                'requirements' => 'Workspace onboarding request',
                'consent_to_contact' => true,
                'status' => 'requested',
                'payment_status' => 'pending',
            ]);
        });

        $invoice->update([
            'tenant_subscription_id' => null,
            'subtotal' => 5000,
            'total' => 5000,
            'line_items' => [[
                'type' => 'onboarding',
                'onboarding_request_id' => $onboardingRequest->id,
                'description' => 'Assisted onboarding',
                'quantity' => 1,
                'unit_price' => 5000,
                'total' => 5000,
            ]],
        ]);
        $payment->update(['amount' => 5000]);

        $this->review($admin, $payment, 'approve')->assertRedirect();

        $this->assertDatabaseHas('assisted_onboarding_requests', [
            'id' => $onboardingRequest->id,
            'tenant_id' => $tenantId,
            'status' => 'reviewing',
            'payment_status' => 'paid',
        ]);
    }

    public function test_cancelled_onboarding_request_cannot_be_paid(): void
    {
        [$admin, , $invoice, $payment] = $this->pendingSubscriptionPayment();
        $tenantId = $invoice->tenant_id;
        $onboardingRequest = TenantContext::runForTenant($tenantId, function () use ($tenantId): AssistedOnboardingRequest {
            return AssistedOnboardingRequest::query()->create([
                'tenant_id' => $tenantId,
                'package_name_snapshot' => 'Cancelled onboarding',
                'setup_fee_snapshot' => 5000,
                'currency_snapshot' => 'PKR',
                'contact_name' => 'Workspace Contact',
                'business_name' => 'Workspace Business',
                'email' => 'cancelled-onboarding@example.test',
                'phone' => '+923001112233',
                'business_type' => 'retail',
                'requirements' => 'Cancelled onboarding request',
                'consent_to_contact' => true,
                'status' => 'cancelled',
                'payment_status' => 'pending',
            ]);
        });

        $invoice->update([
            'tenant_subscription_id' => null,
            'subtotal' => 5000,
            'total' => 5000,
            'line_items' => [[
                'type' => 'onboarding',
                'onboarding_request_id' => $onboardingRequest->id,
                'description' => 'Assisted onboarding',
                'quantity' => 1,
                'unit_price' => 5000,
                'total' => 5000,
            ]],
        ]);
        $payment->update(['amount' => 5000]);

        $this->review($admin, $payment, 'approve')->assertStatus(409);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertSame('pending', $onboardingRequest->fresh()->payment_status);
    }

    public function test_invoice_cannot_mark_another_tenants_onboarding_request_as_paid(): void
    {
        [$admin, , $invoice, $payment] = $this->pendingSubscriptionPayment();
        $otherTenant = Tenant::query()->create([
            'name' => 'Other Onboarding Workspace',
            'slug' => 'other-onboarding-'.Str::lower(Str::random(8)),
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $onboardingRequest = TenantContext::runForTenant($otherTenant->id, function () use ($otherTenant): AssistedOnboardingRequest {
            return AssistedOnboardingRequest::query()->create([
                'tenant_id' => $otherTenant->id,
                'package_name_snapshot' => 'Legacy onboarding',
                'setup_fee_snapshot' => 5000,
                'currency_snapshot' => 'PKR',
                'contact_name' => 'Other Contact',
                'business_name' => 'Other Business',
                'email' => 'other-contact@example.test',
                'phone' => '+923009998877',
                'business_type' => 'retail',
                'requirements' => 'Other tenant request',
                'consent_to_contact' => true,
                'status' => 'requested',
                'payment_status' => 'pending',
            ]);
        });

        $invoice->update([
            'tenant_subscription_id' => null,
            'subtotal' => 5000,
            'total' => 5000,
            'line_items' => [[
                'type' => 'onboarding',
                'onboarding_request_id' => $onboardingRequest->id,
                'description' => 'Assisted onboarding',
                'quantity' => 1,
                'unit_price' => 5000,
                'total' => 5000,
            ]],
        ]);
        $payment->update(['amount' => 5000]);

        $this->review($admin, $payment, 'approve')->assertNotFound();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertDatabaseHas('assisted_onboarding_requests', [
            'id' => $onboardingRequest->id,
            'tenant_id' => $otherTenant->id,
            'status' => 'requested',
            'payment_status' => 'pending',
        ]);
    }

    public function test_platform_admin_can_create_onboarding_invoice_without_custom_description(): void
    {
        [$admin, , $existingInvoice] = $this->pendingSubscriptionPayment();
        $tenantId = $existingInvoice->tenant_id;

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post(route('platform.billing.invoices.store'), [
                'tenant_id' => $tenantId,
                'currency' => 'PKR',
                'onboarding_fee' => 5000,
            ])
            ->assertRedirect();

        $invoice = BillingInvoice::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('tenant_subscription_id')
            ->latest('created_at')
            ->firstOrFail();

        $this->assertSame(5000.0, (float) $invoice->total);
        $this->assertSame('Assisted onboarding · one-time', $invoice->line_items[0]['description']);
    }

    public function test_approving_initial_subscription_payment_activates_access_from_the_verified_payment_date(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(12, 0));
        [$admin, $subscription, $invoice, $payment] = $this->pendingSubscriptionPayment();

        $this->review($admin, $payment, 'approve')
            ->assertRedirect();

        $subscription->refresh();
        $invoice->refresh();
        $payment->refresh();

        $this->assertSame('active', $subscription->status);
        $this->assertSame(now()->toIso8601String(), $subscription->starts_at->toIso8601String());
        $this->assertSame('2027-01-31T12:00:00+00:00', $subscription->ends_at->toIso8601String());
        $this->assertSame($subscription->ends_at->toIso8601String(), $subscription->next_billing_at->toIso8601String());
        $this->assertSame(31, $subscription->plan_snapshot['billing_anchor_day']);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame('approved', $payment->status);
        $this->assertSame($admin->id, $payment->reviewed_by);
    }

    public function test_delayed_renewal_payment_preserves_original_monthly_anniversary(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 3)->setTime(12, 0));
        [$admin, $subscription, $invoice, $payment] = $this->pendingSubscriptionPayment(
            status: 'past_due',
            startsAt: now()->setDate(2026, 11, 30)->setTime(12, 0),
            endsAt: now()->setDate(2026, 12, 30)->setTime(12, 0),
            snapshot: ['name' => 'Growth', 'billing_anchor_day' => 30, 'billing_anchor_month' => 11],
            renewal: true,
        );

        $this->review($admin, $payment, 'approve')
            ->assertRedirect();

        $subscription->refresh();
        $invoice->refresh();

        $this->assertSame('active', $subscription->status);
        $this->assertSame('2027-01-30T12:00:00+00:00', $subscription->ends_at->toIso8601String());
        $this->assertSame($subscription->ends_at->toIso8601String(), $subscription->next_billing_at->toIso8601String());
        $this->assertSame('paid', $invoice->status);
    }

    public function test_yearly_renewal_preserves_february_29_anniversary_in_non_leap_year(): void
    {
        $this->travelTo(now()->setDate(2028, 2, 28)->setTime(12, 0));
        $periodEnd = now()->copy()->addDay()->startOfDay();
        [$admin, $subscription, , $payment] = $this->pendingSubscriptionPayment(
            status: 'active',
            startsAt: now()->copy()->subYears(1),
            endsAt: $periodEnd,
            snapshot: ['name' => 'Growth', 'billing_anchor_day' => 29, 'billing_anchor_month' => 2],
            renewal: true,
            billingCycle: 'yearly',
        );

        $this->review($admin, $payment, 'approve')->assertRedirect();

        $this->assertSame('2029-02-28 00:00:00', $subscription->fresh()->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('2029-02-28 00:00:00', $subscription->fresh()->next_billing_at->format('Y-m-d H:i:s'));
        $this->assertSame(29, $subscription->fresh()->plan_snapshot['billing_anchor_day']);
        $this->assertSame(2, $subscription->fresh()->plan_snapshot['billing_anchor_month']);
    }

    public function test_delayed_monthly_renewal_preserves_a_31st_billing_anniversary_after_february(): void
    {
        $this->travelTo(now()->setDate(2027, 2, 28)->setTime(12, 0));
        $periodEnd = now()->copy();
        [$admin, $subscription, , $payment] = $this->pendingSubscriptionPayment(
            status: 'active',
            startsAt: now()->copy()->subMonthsNoOverflow(5),
            endsAt: $periodEnd,
            snapshot: ['name' => 'Growth', 'billing_anchor_day' => 31, 'billing_anchor_month' => 1],
            renewal: true,
        );

        $this->review($admin, $payment, 'approve')->assertRedirect();

        $this->assertSame('2027-03-31 12:00:00', $subscription->fresh()->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-31 12:00:00', $subscription->fresh()->next_billing_at->format('Y-m-d H:i:s'));
        $this->assertSame(31, $subscription->fresh()->plan_snapshot['billing_anchor_day']);
    }

    public function test_a_payment_proof_cannot_be_reviewed_twice(): void
    {
        [$admin, $subscription, $invoice, $payment] = $this->pendingSubscriptionPayment();

        $this->review($admin, $payment, 'approve')->assertRedirect();
        $this->review($admin, $payment, 'reject', 'Conflicting second decision.')
            ->assertStatus(409);

        $this->assertSame('approved', $payment->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertNull($payment->fresh()->review_note);
    }

    public function test_rejecting_payment_proof_does_not_activate_subscription_or_mark_invoice_paid(): void
    {
        [$admin, $subscription, $invoice, $payment] = $this->pendingSubscriptionPayment();

        $this->review($admin, $payment, 'reject', 'Reference could not be verified.')
            ->assertRedirect();

        $subscription->refresh();
        $invoice->refresh();
        $payment->refresh();

        $this->assertSame('pending', $subscription->status);
        $this->assertSame('unpaid', $invoice->status);
        $this->assertSame('rejected', $payment->status);
        $this->assertSame('Reference could not be verified.', $payment->review_note);
        $this->assertNotNull($payment->reviewed_at);
    }

    private function pendingSubscriptionPayment(
        string $status = 'pending',
        ?\Illuminate\Support\Carbon $startsAt = null,
        ?\Illuminate\Support\Carbon $endsAt = null,
        array $snapshot = ['name' => 'Growth'],
        bool $renewal = false,
        string $billingCycle = 'monthly',
    ): array {
        $admin = User::query()->create([
            'name' => 'Billing Platform Admin',
            'email' => 'billing-admin@example.test',
            'password' => 'StrongPassword123',
        ]);
        $admin->forceFill([
            'email_verified_at' => now(),
            'platform_mfa_secret' => app(\App\Support\Security\Totp::class)->generateSecret(),
            'platform_mfa_enabled_at' => now(),
        ])->save();

        $tenant = Tenant::query()->create([
            'name' => 'Payment Review Workspace',
            'slug' => 'payment-review-'.Str::lower(Str::random(8)),
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Growth',
            'slug' => 'growth-payment-'.Str::lower(Str::random(8)),
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'features' => [],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $subscription = TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => $billingCycle,
            'status' => $status,
            'currency' => 'PKR',
            'unit_price' => 2500,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'next_billing_at' => $endsAt,
            'plan_snapshot' => $snapshot,
        ]);

        $invoice = BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_subscription_id' => $subscription->id,
            'invoice_number' => 'JWA-'.now()->format('Ym').'-'.Str::upper(Str::random(6)),
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 2500,
            'discount_total' => 0,
            'total' => 2500,
            'line_items' => [[
                'type' => $renewal ? 'subscription_renewal' : 'subscription',
                'subscription_id' => $subscription->id,
                'description' => 'Growth subscription',
                'billing_cycle' => $billingCycle,
                'period_start' => $endsAt?->toIso8601String(),
                'quantity' => 1,
                'unit_price' => 2500,
                'total' => 2500,
            ]],
            'issued_at' => today(),
            'due_at' => today()->addDays(7),
        ]);

        $payment = BillingPayment::query()->create([
            'tenant_id' => $tenant->id,
            'billing_invoice_id' => $invoice->id,
            'billing_payment_method_id' => null,
            'submitted_by' => $admin->id,
            'amount' => 2500,
            'currency' => 'PKR',
            'transaction_reference' => 'PAYMENT-'.Str::upper(Str::random(12)),
            'receipt_path' => null,
            'status' => 'pending',
        ]);

        return [$admin, $subscription, $invoice, $payment];
    }

    private function review(User $admin, BillingPayment $payment, string $decision, ?string $note = null)
    {
        return $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post(route('platform.billing.payments.review', $payment), [
                'decision' => $decision,
                'review_note' => $note,
            ]);
    }
}
