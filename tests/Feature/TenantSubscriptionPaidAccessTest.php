<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantSubscriptionPaidAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_access_requires_cancelled_subscriptions_to_have_a_future_paid_through_date(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));

        $tenant = Tenant::query()->create([
            'name' => 'Billing Test Workspace',
            'slug' => 'billing-test-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Billing Test Plan',
            'slug' => 'billing-test-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => [],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $activeWithoutEnd = $this->subscription($tenant, $plan, 'active', null);
        $pastDueWithoutEnd = $this->subscription($tenant, $plan, 'past_due', null);
        $pastDueStillPaid = $this->subscription($tenant, $plan, 'past_due', now()->addDay());
        $cancelledWithoutEnd = $this->subscription($tenant, $plan, 'cancelled', null);
        $cancelledStillPaid = $this->subscription($tenant, $plan, 'cancelled', now()->addDay());
        $cancelledExpired = $this->subscription($tenant, $plan, 'cancelled', now()->subSecond());
        $notStarted = $this->subscription($tenant, $plan, 'cancelled', now()->addDay(), now()->addHour());

        $paidIds = TenantSubscription::query()
            ->withPaidAccess()
            ->pluck('id')
            ->all();

        $this->assertContains($activeWithoutEnd->id, $paidIds);
        $this->assertNotContains($pastDueWithoutEnd->id, $paidIds);
        $this->assertContains($pastDueStillPaid->id, $paidIds);
        $this->assertNotContains($cancelledWithoutEnd->id, $paidIds);
        $this->assertContains($cancelledStillPaid->id, $paidIds);
        $this->assertNotContains($cancelledExpired->id, $paidIds);
        $this->assertNotContains($notStarted->id, $paidIds);
    }

    private function subscription(
        Tenant $tenant,
        SubscriptionPlan $plan,
        string $status,
        ?\Illuminate\Support\Carbon $endsAt,
        ?\Illuminate\Support\Carbon $startsAt = null,
    ): TenantSubscription {
        return TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => $status,
            'currency' => 'PKR',
            'unit_price' => 1000,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'plan_snapshot' => ['name' => $plan->name, 'limits' => []],
        ]);
    }
}
