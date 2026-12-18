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
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class RegistrationVerificationCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_invoice_survives_email_verification_and_workspace_session_is_preserved(): void
    {
        Notification::fake();

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Verification Plan',
            'slug' => 'verification-plan',
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'yearly_price' => null,
            'features' => ['Inbox'],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $this->post('/register', [
            'name' => 'Verification Owner',
            'email' => 'verification-owner@example.test',
            'business_name' => 'Verification Workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
        ])->assertRedirect(route('verification.notice'));

        $user = User::query()->where('email', 'verification-owner@example.test')->firstOrFail();
        $tenant = Tenant::query()->where('slug', 'verification-workspace')->firstOrFail();
        $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $invoice = BillingInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->assertNull($user->email_verified_at);
        $this->assertSame('pending', $subscription->status);
        $this->assertSame('unpaid', $invoice->status);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        );

        $this->actingAs($user)->get($verificationUrl)->assertRedirect(route('dashboard'));

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame((string) $tenant->id, session('current_tenant_id'));
        $this->assertSame('pending', $subscription->fresh()->status);
        $this->assertSame('unpaid', $invoice->fresh()->status);
    }

    public function test_registration_links_assisted_onboarding_request_to_the_new_tenant(): void
    {
        Notification::fake();
        $package = OnboardingPackage::query()->create([
            'name' => 'Registration Assisted Setup',
            'slug' => 'registration-assisted-setup',
            'description' => 'One-time setup.',
            'price' => 5000,
            'currency' => 'PKR',
            'features' => ['Setup'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->post('/register', [
            'name' => 'Assisted Owner',
            'email' => 'assisted-owner@example.test',
            'business_name' => 'Assisted Registration Workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'onboarding_package_id' => $package->id,
            'phone' => '+923001112233',
            'consent_to_contact' => '1',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ])->assertRedirect(route('verification.notice'));

        $tenant = Tenant::query()->where('slug', 'assisted-registration-workspace')->firstOrFail();
        $request = AssistedOnboardingRequest::query()->where('email', 'assisted-owner@example.test')->firstOrFail();
        $invoice = BillingInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->assertSame($tenant->id, $request->tenant_id);
        $this->assertSame($request->id, $invoice->line_items[0]['onboarding_request_id']);
        $this->assertSame('unpaid', $invoice->status);
    }

    public function test_unverified_customer_cannot_open_dashboard_or_submit_billing_payment(): void
    {
        $user = User::query()->create([
            'name' => 'Unverified Owner',
            'email' => 'unverified-owner@example.test',
            'password' => 'StrongPassword123',
        ]);
        $tenant = Tenant::query()->create([
            'name' => 'Unverified Workspace',
            'slug' => 'unverified-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->get('/dashboard')
            ->assertRedirect(route('verification.notice'));
    }

    public function test_public_registration_rejects_clinic_until_privacy_and_safety_review_is_complete(): void
    {
        $this->post('/register', [
            'name' => 'Clinic Owner',
            'email' => 'clinic-owner@example.test',
            'business_name' => 'Restricted Clinic',
            'business_type' => 'clinic',
            'timezone' => 'Asia/Karachi',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ])->assertSessionHasErrors('business_type');

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('tenants', 0);
    }

}
