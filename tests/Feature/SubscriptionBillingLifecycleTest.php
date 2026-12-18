<?php

namespace Tests\Feature;

use App\Models\BillingInvoice;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class SubscriptionBillingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_subscription_creates_one_manual_renewal_invoice_and_remains_past_due_until_payment(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18)->setTime(0, 30));

        [$tenant, $subscription] = $this->makeSubscription(
            endsAt: now()->subMinute(),
            snapshot: ['name' => 'Growth', 'billing_anchor_day' => 18, 'billing_anchor_month' => 12],
        );

        Artisan::call('billing:process-subscriptions');

        $subscription->refresh();
        $this->assertSame('past_due', $subscription->status);
        $this->assertDatabaseCount('billing_invoices', 1);

        $invoice = BillingInvoice::query()->firstOrFail();
        $this->assertSame($tenant->id, $invoice->tenant_id);
        $this->assertSame($subscription->id, $invoice->tenant_subscription_id);
        $this->assertSame('overdue', $invoice->status);
        $this->assertSame('PKR', $invoice->currency);
        $this->assertSame('2500.00', $invoice->total);
        $this->assertSame('subscription_renewal', $invoice->line_items[0]['type']);
        $this->assertSame('Growth subscription renewal (monthly)', $invoice->line_items[0]['description']);
        $this->assertSame(now()->subMinute()->toIso8601String(), $invoice->line_items[0]['period_start']);

        // A repeated scheduler run must not create another invoice while one is open.
        Artisan::call('billing:process-subscriptions');
        $this->assertDatabaseCount('billing_invoices', 1);
    }

    public function test_active_subscription_receives_renewal_invoice_before_anniversary_without_losing_paid_access(): void
    {
        $endsAt = now()->addDays(7)->setTime(12, 0);
        [$tenant, $subscription] = $this->makeSubscription(endsAt: $endsAt);

        Artisan::call('billing:process-subscriptions');

        $subscription->refresh();
        $invoice = BillingInvoice::query()->firstOrFail();

        $this->assertSame('active', $subscription->status);
        $this->assertSame('unpaid', $invoice->status);
        $this->assertSame($tenant->id, $invoice->tenant_id);
        $this->assertSame($endsAt->toDateString(), $invoice->due_at->toDateString());
        $this->assertSame($endsAt->toIso8601String(), $invoice->line_items[0]['period_start']);
    }

    public function test_cancel_scheduled_before_anniversary_suppresses_renewal_invoice_until_period_end(): void
    {
        $endsAt = now()->addDays(3);
        [, $subscription] = $this->makeSubscription(endsAt: $endsAt, cancelAtPeriodEnd: true);

        Artisan::call('billing:process-subscriptions');

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertDatabaseCount('billing_invoices', 0);

        $this->travelTo($endsAt->copy()->addMinute());
        Artisan::call('billing:process-subscriptions');

        $subscription->refresh();
        $this->assertSame('cancelled', $subscription->status);
        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertDatabaseCount('billing_invoices', 0);
    }

    public function test_cancel_at_period_end_cancels_expired_subscription_without_issuing_renewal_invoice(): void
    {
        [, $subscription] = $this->makeSubscription(
            endsAt: now()->subMinute(),
            cancelAtPeriodEnd: true,
        );

        Artisan::call('billing:process-subscriptions');

        $subscription->refresh();
        $this->assertSame('cancelled', $subscription->status);
        $this->assertNotNull($subscription->cancelled_at);
        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertDatabaseCount('billing_invoices', 0);
    }

    public function test_scheduler_marks_unpaid_invoices_overdue_after_their_due_date(): void
    {
        [$tenant, $subscription] = $this->makeSubscription(endsAt: now()->addMonth());
        BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_subscription_id' => $subscription->id,
            'invoice_number' => 'JWA-202612-OVERDUE',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 2500,
            'discount_total' => 0,
            'total' => 2500,
            'line_items' => [['type' => 'subscription', 'description' => 'Growth', 'quantity' => 1, 'unit_price' => 2500, 'total' => 2500]],
            'issued_at' => today()->subDays(10),
            'due_at' => today()->subDay(),
        ]);

        Artisan::call('billing:process-subscriptions');

        $this->assertDatabaseHas('billing_invoices', [
            'invoice_number' => 'JWA-202612-OVERDUE',
            'status' => 'overdue',
        ]);
    }

    private function makeSubscription(
        ?\Illuminate\Support\Carbon $endsAt = null,
        array $snapshot = ['name' => 'Growth'],
        bool $cancelAtPeriodEnd = false,
    ): array {
        $tenant = Tenant::query()->create([
            'name' => 'Billing Lifecycle Workspace',
            'slug' => 'billing-lifecycle-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8)),
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Growth',
            'slug' => 'growth-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8)),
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
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 2500,
            'starts_at' => now()->subMonthNoOverflow(),
            'ends_at' => $endsAt ?? now()->subMinute(),
            'next_billing_at' => $endsAt ?? now()->subMinute(),
            'cancel_at_period_end' => $cancelAtPeriodEnd,
            'plan_snapshot' => $snapshot,
        ]);

        return [$tenant, $subscription];
    }
}
