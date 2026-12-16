<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionAccessPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_without_subscription_is_restricted_to_billing(): void
    {
        [$user, $tenant] = $this->customer();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/dashboard')
            ->assertRedirect(route('business.billing.index'));

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/billing')
            ->assertOk();
    }

    public function test_pending_subscription_does_not_unlock_application_before_payment_approval(): void
    {
        [$user, $tenant] = $this->customer();
        $this->subscription($tenant, 'pending', now()->addMonth());

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/dashboard')
            ->assertRedirect(route('business.billing.index'));

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/billing')
            ->assertOk();
    }

    public function test_active_subscription_grants_application_access_until_paid_period_end(): void
    {
        [$user, $tenant] = $this->customer();
        $this->subscription($tenant, 'active', now()->addMonth());

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/dashboard')
            ->assertOk();
    }

    public function test_expired_paid_period_restricts_access_but_future_cancelled_period_remains_available(): void
    {
        [$user, $tenant] = $this->customer();
        $subscription = $this->subscription($tenant, 'active', now()->subSecond());

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/dashboard')
            ->assertRedirect(route('business.billing.index'));

        $subscription->update(['status' => 'cancelled', 'ends_at' => now()->addDays(5)]);

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/dashboard')
            ->assertOk();
    }

    private function customer(): array
    {
        $user = User::query()->create([
            'name' => 'Subscription Customer',
            'email' => 'subscription-customer@example.test',
            'password' => 'StrongPassword123',
            'email_verified_at' => now(),
        ]);
        $tenant = Tenant::query()->create([
            'name' => 'Subscription Workspace',
            'slug' => 'subscription-workspace',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        return [$user, $tenant];
    }

    private function subscription(Tenant $tenant, string $status, $endsAt): TenantSubscription
    {
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Access Test Plan',
            'slug' => 'access-test-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'yearly_price' => 10000,
            'features' => ['Shared inbox'],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        return TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => $status,
            'currency' => 'PKR',
            'unit_price' => 1000,
            'starts_at' => $status === 'active' ? now()->subDay() : null,
            'ends_at' => $endsAt,
            'plan_snapshot' => ['name' => $plan->name],
        ]);
    }
}
