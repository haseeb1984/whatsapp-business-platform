<?php

namespace Tests\Feature;

use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduling_cancellation_voids_unpaid_renewal_invoice(): void
    {
        [$user, $tenant, $subscription, $invoice] = $this->customerWithRenewalInvoice();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/billing/subscriptions/cancel')
            ->assertRedirect(route('business.billing.index'));

        $subscription->refresh();
        $invoice->refresh();

        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertSame('active', $subscription->status);
        $this->assertSame('voided', $invoice->status);
        $this->assertNotNull($invoice->voided_at);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'event' => 'tenant.subscription.cancellation_scheduled',
            'subject_id' => $subscription->id,
        ]);
    }

    public function test_past_due_subscription_can_be_cancelled_immediately(): void
    {
        [$user, $tenant, $subscription, $invoice] = $this->customerWithRenewalInvoice();
        $subscription->forceFill([
            'status' => 'past_due',
            'ends_at' => now()->subMinute(),
            'next_billing_at' => now()->subMinute(),
        ])->save();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/billing/subscriptions/cancel')
            ->assertRedirect(route('business.billing.index'));

        $subscription->refresh();
        $invoice->refresh();

        $this->assertSame('cancelled', $subscription->status);
        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertNotNull($subscription->cancelled_at);
        $this->assertSame('voided', $invoice->status);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'event' => 'tenant.subscription.cancelled',
            'subject_id' => $subscription->id,
        ]);
    }

    public function test_active_subscription_without_end_date_can_be_cancelled_immediately(): void
    {
        [$user, $tenant, $subscription, $invoice] = $this->customerWithRenewalInvoice();
        $subscription->update([
            'ends_at' => null,
            'next_billing_at' => null,
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/billing/subscriptions/cancel')
            ->assertRedirect(route('business.billing.index'));

        $subscription->refresh();
        $invoice->refresh();

        $this->assertSame('cancelled', $subscription->status);
        $this->assertNotNull($subscription->cancelled_at);
        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertSame('voided', $invoice->status);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'event' => 'tenant.subscription.cancelled',
            'subject_id' => $subscription->id,
        ]);
    }

    public function test_cancellation_is_blocked_while_renewal_payment_proof_is_awaiting_review(): void
    {
        [$user, $tenant, $subscription, $invoice] = $this->customerWithRenewalInvoice();

        BillingPayment::query()->create([
            'tenant_id' => $tenant->id,
            'billing_invoice_id' => $invoice->id,
            'billing_payment_method_id' => null,
            'submitted_by' => $user->id,
            'reviewed_by' => null,
            'amount' => $invoice->total,
            'currency' => $invoice->currency,
            'transaction_reference' => 'CANCEL-PENDING-'.Str::upper(Str::random(8)),
            'receipt_path' => null,
            'status' => 'pending',
            'customer_note' => null,
            'review_note' => null,
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/billing/subscriptions/cancel')
            ->assertStatus(409);

        $subscription->refresh();
        $invoice->refresh();

        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertSame('active', $subscription->status);
        $this->assertSame('unpaid', $invoice->status);
        $this->assertNull($invoice->voided_at);
    }

    public function test_pending_subscription_can_be_cancelled_and_its_initial_invoice_is_voided(): void
    {
        [$user, $tenant, $subscription, $invoice] = $this->customerWithRenewalInvoice();
        $subscription->update([
            'status' => 'pending',
            'starts_at' => null,
            'ends_at' => null,
            'next_billing_at' => null,
        ]);
        $invoice->update([
            'line_items' => [[
                'type' => 'subscription',
                'description' => 'Growth subscription (monthly)',
                'quantity' => 1,
                'unit_price' => 2500,
                'total' => 2500,
            ]],
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/billing/subscriptions/cancel')
            ->assertRedirect(route('business.billing.index'));

        $this->assertSame('cancelled', $subscription->fresh()->status);
        $this->assertNotNull($subscription->fresh()->cancelled_at);
        $this->assertSame('voided', $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->voided_at);
    }

    public function test_pending_subscription_cannot_be_cancelled_while_initial_payment_proof_is_under_review(): void
    {
        [$user, $tenant, $subscription, $invoice] = $this->customerWithRenewalInvoice();
        $subscription->update([
            'status' => 'pending',
            'starts_at' => null,
            'ends_at' => null,
            'next_billing_at' => null,
        ]);
        $invoice->update([
            'line_items' => [[
                'type' => 'subscription',
                'description' => 'Growth subscription (monthly)',
                'quantity' => 1,
                'unit_price' => 2500,
                'total' => 2500,
            ]],
        ]);
        BillingPayment::query()->create([
            'tenant_id' => $tenant->id,
            'billing_invoice_id' => $invoice->id,
            'billing_payment_method_id' => null,
            'submitted_by' => $user->id,
            'reviewed_by' => null,
            'amount' => $invoice->total,
            'currency' => $invoice->currency,
            'transaction_reference' => 'PENDING-CANCEL-'.Str::upper(Str::random(8)),
            'receipt_path' => null,
            'status' => 'pending',
            'customer_note' => null,
            'review_note' => null,
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/billing/subscriptions/cancel')
            ->assertStatus(409);

        $this->assertSame('pending', $subscription->fresh()->status);
        $this->assertSame('unpaid', $invoice->fresh()->status);
    }

    private function customerWithRenewalInvoice(): array
    {
        $user = User::query()->create([
            'name' => 'Subscription Owner',
            'email' => 'subscription-owner-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $tenant = Tenant::query()->create([
            'name' => 'Subscription Cancellation Workspace',
            'slug' => 'subscription-cancel-'.Str::lower(Str::random(8)),
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Growth',
            'slug' => 'growth-cancel-'.Str::lower(Str::random(8)),
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'features' => [],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $endsAt = now()->addDays(5);
        $subscription = TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 2500,
            'starts_at' => now()->subMonthNoOverflow(),
            'ends_at' => $endsAt,
            'next_billing_at' => $endsAt,
            'plan_snapshot' => ['name' => 'Growth', 'billing_anchor_day' => now()->day, 'billing_anchor_month' => now()->month],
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
                'type' => 'subscription_renewal',
                'subscription_id' => $subscription->id,
                'description' => 'Growth subscription renewal (monthly)',
                'billing_cycle' => 'monthly',
                'period_start' => $endsAt->toIso8601String(),
                'quantity' => 1,
                'unit_price' => 2500,
                'total' => 2500,
            ]],
            'issued_at' => today(),
            'due_at' => $endsAt->toDateString(),
        ]);

        return [$user, $tenant, $subscription, $invoice];
    }
}
