<?php
namespace Tests;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
abstract class TestCase extends BaseTestCase
{
    /** Explicitly grant paid access to feature-test workspaces that exercise the paid application. */
    protected function activatePaidWorkspace(\App\Models\Tenant $tenant): void
    {
        $plan = \App\Models\SubscriptionPlan::query()->firstOrCreate(
            ['slug' => 'automated-test-active-plan'],
            [
                'name' => 'Automated Test Active Plan',
                'currency' => 'PKR',
                'monthly_price' => 1000,
                'yearly_price' => null,
                'features' => ['Application access'],
                'limits' => [],
                'is_active' => true,
                'is_public' => true,
                'is_contact_sales' => false,
                'sort_order' => 0,
            ],
        );

        \App\Models\TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 1000,
            'starts_at' => now()->subMinute(),
            'ends_at' => null,
            'plan_snapshot' => [
                'name' => $plan->name,
                'currency' => $plan->currency,
                'monthly_price' => '1000.00',
                'limits' => $plan->limits,
                'features' => $plan->features,
            ],
        ]);
    }

    public function actingAs($user, $guard = null)
    {
        parent::actingAs($user, $guard);
        $guardName = $guard ?? config('auth.defaults.guard');
        $this->withSession([
            'password_hash_'.$guardName => $user->getAuthPassword(),
            'auth_session_version' => (int) \\Illuminate\\Support\\Facades\\DB::table('users')->where('id', $user->getKey())->value('auth_session_version'),
        ]);
        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }
}
