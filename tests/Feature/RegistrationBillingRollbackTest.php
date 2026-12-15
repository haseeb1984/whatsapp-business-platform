<?php

namespace Tests\Feature;

use App\Models\AssistedOnboardingRequest;
use App\Models\BillingInvoice;
use App\Models\OnboardingPackage;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RegistrationBillingRollbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_currency_mismatch_rolls_back_entire_registration_and_creates_no_partial_billing_records(): void
    {
        Notification::fake();

        $plan = SubscriptionPlan::query()->create([
            'name' => 'USD Plan',
            'slug' => 'usd-plan',
            'currency' => 'USD',
            'monthly_price' => 20,
            'yearly_price' => null,
            'features' => [],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $package = OnboardingPackage::query()->create([
            'name' => 'PKR Setup',
            'slug' => 'pkr-setup',
            'description' => 'Assisted onboarding',
            'price' => 3500,
            'currency' => 'PKR',
            'features' => ['Setup'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->post('/register', [
            'name' => 'Rollback Owner',
            'email' => 'rollback-owner@example.test',
            'business_name' => 'Rollback Business',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'onboarding_package_id' => $package->id,
            'phone' => '+923001234567',
            'consent_to_contact' => true,
        ])->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'rollback-owner@example.test']);
        $this->assertDatabaseMissing('tenants', ['slug' => 'rollback-business']);
        $this->assertDatabaseCount('tenant_subscriptions', 0);
        $this->assertDatabaseCount('billing_invoices', 0);
        $this->assertDatabaseCount('assisted_onboarding_requests', 0);
    }
}
