<?php

namespace Tests\Feature;

use App\Models\AssistedOnboardingRequest;
use App\Models\AuditEvent;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BillingPaymentMethod;
use App\Models\Tenant;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use App\Models\OnboardingPackage;
use App\Models\SubscriptionPlan;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistedOnboardingFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_request_captures_one_time_package_snapshot_without_collecting_payment(): void
    {
        $package = $this->package();
        $this->get('/onboarding-pricing')->assertOk();
        $this->get('/assisted-onboarding')->assertOk();

        $this->from('/assisted-onboarding')->post('/assisted-onboarding', [
            'package_id' => $package->id,
            'contact_name' => 'Business Contact',
            'business_name' => 'Example Retail',
            'email' => 'contact@example.test',
            'phone' => '+923001234567',
            'business_type' => 'retail',
            'requirements' => 'Catalog and order automation',
            'consent_to_contact' => true,
        ])->assertRedirect('/assisted-onboarding')->assertSessionHas('success');

        $request = AssistedOnboardingRequest::query()->firstOrFail();
        $audit = AuditEvent::query()->where('event', 'public.assisted_onboarding.requested')->firstOrFail();
        $this->assertSame($request->id, $audit->subject_id);
        $this->assertSame('assisted_onboarding_request', $audit->subject_type);
        $this->assertNull($audit->tenant_id);
        $this->assertSame([
            'package_id' => $package->id,
            'business_type' => 'retail',
            'status' => 'requested',
            'payment_status' => 'pending',
        ], $audit->metadata);
        $this->assertArrayNotHasKey('email', $audit->metadata);
        $this->assertArrayNotHasKey('phone', $audit->metadata);
        $this->assertSame($package->id, $request->onboarding_package_id);
        $this->assertSame('Standard', $request->package_name_snapshot);
        $this->assertSame('3500.00', $request->setup_fee_snapshot);
        $this->assertSame('PKR', $request->currency_snapshot);
        $this->assertSame(['whatsapp' => true], $request->feature_entitlements_snapshot);
        $this->assertSame('requested', $request->status);
        $this->assertSame('pending', $request->payment_status);
        $this->assertTrue($request->consent_to_contact);

        $package->update(['name' => 'Renamed package', 'price' => 9000, 'currency' => 'USD']);
        $request->refresh();
        $this->assertSame('Standard', $request->package_name_snapshot);
        $this->assertSame('3500.00', $request->setup_fee_snapshot);
        $this->assertSame('PKR', $request->currency_snapshot);
        $this->assertSame(['whatsapp' => true], $request->feature_entitlements_snapshot);
    }

    public function test_existing_tenant_assisted_onboarding_purchase_is_linked_to_its_tenant(): void
    {
        $user = $this->user('tenant-onboarding-purchase@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Existing Onboarding Workspace',
            'slug' => 'existing-onboarding-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $package = $this->package('tenant-purchase');

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/assisted-onboarding', [
                'package_id' => $package->id,
                'phone' => '+923001234567',
                'consent_to_contact' => true,
            ])
            ->assertRedirect('/business/billing');

        $request = AssistedOnboardingRequest::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $invoice = BillingInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->assertSame($tenant->id, $request->tenant_id);
        $this->assertSame($request->id, $invoice->line_items[0]['onboarding_request_id']);
        $this->assertSame('pending', $request->payment_status);
        $this->assertSame(['whatsapp' => true], $request->feature_entitlements_snapshot);
        $this->assertEqualsCanonicalizing(['whatsapp' => true], $invoice->line_items[0]['feature_entitlements_snapshot']);

        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->put('/platform/assisted-onboarding/'.$request->id, ['status' => 'cancelled'])
            ->assertRedirect();

        $invoice->refresh();
        $this->assertSame('voided', $invoice->status);
        $this->assertNotNull($invoice->voided_at);
        $this->assertSame([], $invoice->line_items);
        $this->assertSame(0.0, (float) $invoice->total);
    }

    public function test_existing_tenant_cannot_order_the_same_assisted_onboarding_package_twice(): void
    {
        $user = $this->user('tenant-onboarding-duplicate@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Duplicate Onboarding Workspace',
            'slug' => 'duplicate-onboarding-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $package = $this->package('duplicate-purchase');

        $payload = [
            'package_id' => $package->id,
            'phone' => '+923001234567',
            'consent_to_contact' => true,
        ];

        // Keep this regression independent from the shared per-IP route throttle
        // used by other feature tests in the same test process.
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.108']);
        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/assisted-onboarding', $payload)
            ->assertRedirect('/business/billing');

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->withHeader('Accept', 'application/json')
            ->post('/business/billing/assisted-onboarding', $payload)
            ->assertStatus(409);

        $this->assertSame(1, BillingInvoice::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, AssistedOnboardingRequest::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_public_assisted_onboarding_is_rate_limited_and_audits_only_accepted_requests(): void
    {
        $package = $this->package();
        $payload = [
            'package_id' => $package->id,
            'contact_name' => 'Business Contact',
            'business_name' => 'Example Retail',
            'email' => 'contact@example.test',
            'phone' => '+923001234567',
            'business_type' => 'retail',
            'consent_to_contact' => true,
        ];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from('/assisted-onboarding')->post('/assisted-onboarding', $payload)->assertRedirect('/assisted-onboarding');
        }

        $this->post('/assisted-onboarding', $payload)->assertTooManyRequests();
        $this->assertDatabaseCount('assisted_onboarding_requests', 5);
        $this->assertDatabaseCount('audit_events', 5);
        $this->assertSame(5, AuditEvent::query()->where('event', 'public.assisted_onboarding.requested')->count());
    }

    public function test_inactive_package_and_missing_contact_consent_are_rejected(): void
    {
        $package = $this->package();
        $package->update(['is_active' => false]);
        $payload = [
            'package_id' => $package->id,
            'contact_name' => 'Business Contact',
            'business_name' => 'Example Retail',
            'email' => 'contact@example.test',
            'phone' => '+923001234567',
            'business_type' => 'retail',
            'consent_to_contact' => true,
        ];
        $this->post('/assisted-onboarding', $payload)->assertSessionHasErrors('package_id');
        $this->assertDatabaseCount('assisted_onboarding_requests', 0);

        $active = $this->package('complete');
        unset($payload['consent_to_contact']);
        $payload['package_id'] = $active->id;
        $this->post('/assisted-onboarding', $payload)->assertSessionHasErrors('consent_to_contact');
        $this->assertDatabaseCount('assisted_onboarding_requests', 0);
    }

    public function test_only_platform_owner_can_manage_assisted_request_status_without_changing_payment_record(): void
    {
        $package = $this->package();
        $request = AssistedOnboardingRequest::query()->create([
            'onboarding_package_id' => $package->id,
            'package_name_snapshot' => $package->name,
            'setup_fee_snapshot' => $package->price,
            'currency_snapshot' => $package->currency,
            'contact_name' => 'Business Contact',
            'business_name' => 'Example Retail',
            'email' => 'contact@example.test',
            'phone' => '+923001234567',
            'business_type' => 'retail',
            'consent_to_contact' => true,
            'status' => 'requested',
            'payment_status' => 'pending',
        ]);

        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->put('/platform/assisted-onboarding/'.$request->id, [
            'status' => 'reviewing',
            'internal_notes' => 'Awaiting invoice payment review.',
            'scheduled_at' => null,
        ])->assertRedirect();

        $request->refresh();
        $this->assertSame('reviewing', $request->status);
        $this->assertSame('pending', $request->payment_status);
        $this->assertSame('Awaiting invoice payment review.', $request->internal_notes);
        $this->assertNull($request->completed_at);

        $audit = AuditEvent::query()->where('event', 'platform.assisted_onboarding.updated')->firstOrFail();
        $this->assertSame($request->id, $audit->subject_id);
        $this->assertSame($admin->id, $audit->actor_user_id);
        $this->assertSame('requested', $audit->metadata['previous_status']);
        $this->assertSame('reviewing', $audit->metadata['new_status']);
        $this->assertSame('pending', $audit->metadata['previous_payment_status']);
        $this->assertSame('pending', $audit->metadata['new_payment_status']);
        $this->assertTrue($audit->metadata['internal_notes_changed']);
        $this->assertArrayNotHasKey('email', $audit->metadata);
        $this->assertArrayNotHasKey('phone', $audit->metadata);
        $this->assertArrayNotHasKey('internal_notes', $audit->metadata);

        $ordinary = $this->user('ordinary@example.test');
        $this->actingAs($ordinary)->put('/platform/assisted-onboarding/'.$request->id, [
            'status' => 'completed',
            'payment_status' => 'waived',
            'internal_notes' => null,
            'scheduled_at' => null,
        ])->assertForbidden();
        $this->assertSame(1, AuditEvent::query()->where('event', 'platform.assisted_onboarding.updated')->count());
    }

    public function test_platform_owner_can_create_onboarding_package_with_independent_feature_toggles(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->post('/platform/onboarding-packages', [
            'name' => 'Growth Setup',
            'description' => 'Configured assisted setup tier',
            'price' => 7500,
            'currency' => 'PKR',
            'features' => ['Business profile', 'Commerce setup'],
            'feature_scope' => [
                'business_profile' => true,
                'faq_knowledge' => false,
            ],
            'feature_entitlements' => [
                'whatsapp' => true,
                'commerce' => true,
                'appointments' => false,
            ],
            'is_active' => true,
            'sort_order' => 40,
        ])->assertRedirect();

        $package = OnboardingPackage::query()->where('slug', 'growth-setup')->firstOrFail();
        $this->assertSame('7500.00', $package->price);
        $this->assertEqualsCanonicalizing(['business_profile' => true, 'faq_knowledge' => false], $package->feature_scope);
        $this->assertEqualsCanonicalizing(['whatsapp' => true, 'commerce' => true, 'appointments' => false], $package->feature_entitlements);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'platform.onboarding_package.created',
            'subject_id' => $package->id,
            'actor_user_id' => $admin->id,
        ]);
    }

    public function test_platform_owner_can_edit_package_catalog_and_public_pricing_hides_inactive_packages(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $package = $this->package('basic');

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->put('/platform/onboarding-packages/'.$package->id, [
            'name' => 'Basic Plus',
            'description' => 'Updated assisted setup scope',
            'price' => 2500,
            'currency' => 'PKR',
            'features' => ['Business profile', 'FAQ setup'],
            'feature_scope' => [
                'business_profile' => true,
                'faq_knowledge' => true,
                'groq_ai_configuration' => false,
                'basic_automation' => false,
                'smtp_setup' => true,
                'google_calendar_setup' => false,
                'whatsapp_connection_setup' => true,
                'catalog_configuration' => false,
                'workflow_configuration' => false,
                'staff_setup' => false,
                'end_to_end_testing' => true,
            ],
            'feature_entitlements' => [
                'whatsapp' => true,
                'shared_inbox' => true,
                'commerce' => false,
            ],
            'is_active' => false,
            'sort_order' => 5,
        ])->assertRedirect();

        $this->assertDatabaseHas('onboarding_packages', [
            'id' => $package->id,
            'name' => 'Basic Plus',
            'price' => '2500.00',
            'is_active' => false,
            'sort_order' => 5,
        ]);
        $this->assertEqualsCanonicalizing([
            'business_profile' => true,
            'faq_knowledge' => true,
            'groq_ai_configuration' => false,
            'basic_automation' => false,
            'smtp_setup' => true,
            'google_calendar_setup' => false,
            'whatsapp_connection_setup' => true,
            'catalog_configuration' => false,
            'workflow_configuration' => false,
            'staff_setup' => false,
            'end_to_end_testing' => true,
        ], $package->fresh()->feature_scope);
        $this->assertEqualsCanonicalizing(['whatsapp' => true, 'shared_inbox' => true, 'commerce' => false], $package->fresh()->feature_entitlements);

        $audit = AuditEvent::query()->where('event', 'platform.onboarding_package.updated')->firstOrFail();
        $this->assertSame($package->id, $audit->subject_id);
        $this->assertSame($admin->id, $audit->actor_user_id);
        $this->assertSame('2500.00', $audit->metadata['new_price']);
        $this->assertSame('PKR', $audit->metadata['new_currency']);
        $this->assertFalse($audit->metadata['new_active']);
        $this->assertContains('price', $audit->metadata['fields_changed']);

        $this->get('/onboarding-pricing')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Public/OnboardingPricing')
            ->has('packages', 3)
            ->where('packages', fn ($packages) => collect($packages)->pluck('id')->doesntContain($package->id)));

        $ordinary = $this->user('ordinary-package-user@example.test');
        $this->actingAs($ordinary)->put('/platform/onboarding-packages/'.$package->id, [
            'name' => 'Tampered',
            'description' => null,
            'price' => 1,
            'currency' => 'PKR',
            'features' => ['Tampered'],
            'is_active' => true,
            'sort_order' => 0,
        ])->assertForbidden();
        $this->assertSame(1, AuditEvent::query()->where('event', 'platform.onboarding_package.updated')->count());
    }


    public function test_registration_can_create_a_separate_one_time_onboarding_invoice(): void
    {
        Notification::fake();
        $package = $this->package('standard');

        $this->get('/register')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Auth/Register')
            ->has('onboardingPackages'));

        $this->post('/register', [
            'name' => 'New Business Owner',
            'email' => 'new-owner@example.test',
            'business_name' => 'New Example Business',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
            'onboarding_package_id' => $package->id,
            'phone' => '+923001234567',
            'consent_to_contact' => true,
        ])->assertRedirect(route('verification.notice'));

        $tenant = Tenant::query()->where('slug', 'new-example-business')->firstOrFail();
        $invoice = BillingInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->assertNull($invoice->tenant_subscription_id);
        $this->assertSame('unpaid', $invoice->status);
        $this->assertSame('3500.00', $invoice->total);
        $this->assertSame('onboarding', $invoice->line_items[0]['type']);
        $this->assertSame($package->id, $invoice->line_items[0]['package_id']);
        $this->assertSame('Standard', $invoice->line_items[0]['package_name_snapshot']);
        $this->assertSame(['whatsapp' => true], $invoice->line_items[0]['feature_entitlements_snapshot']);
        $onboardingRequest = AssistedOnboardingRequest::query()->where('email', 'new-owner@example.test')->firstOrFail();
        $this->assertSame($onboardingRequest->id, $invoice->line_items[0]['onboarding_request_id']);
        $this->assertSame($tenant->id, $onboardingRequest->tenant_id);
        $this->assertSame('pending', $onboardingRequest->payment_status);
        $this->assertEqualsCanonicalizing(['whatsapp' => true], $onboardingRequest->feature_entitlements_snapshot);
        $this->assertSame('+923001234567', $onboardingRequest->phone);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'event' => 'tenant.assisted_onboarding.invoice_created',
            'subject_id' => $invoice->id,
        ]);
    }

    public function test_registration_creates_one_invoice_for_subscription_and_optional_one_time_onboarding_addon(): void
    {
        Notification::fake();
        $package = $this->package('standard');
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Growth',
            'slug' => 'test-growth',
            'description' => 'Growth plan',
            'currency' => 'PKR',
            'monthly_price' => 6000,
            'yearly_price' => 30000,
            'features' => ['WhatsApp automation', 'Calendar'],
            'feature_entitlements' => ['whatsapp' => true, 'commerce' => false],
            'limits' => ['messages' => 10000],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $this->get('/register')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Auth/Register')
            ->has('subscriptionPlans')
            ->has('onboardingPackages'));

        $this->post('/register', [
            'name' => 'Subscription Owner',
            'email' => 'subscription-owner@example.test',
            'business_name' => 'Subscription Business',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'yearly',
            'onboarding_package_id' => $package->id,
            'phone' => '+923001234567',
            'consent_to_contact' => true,
        ])->assertRedirect(route('verification.notice'));

        $tenant = Tenant::query()->where('slug', 'subscription-business')->firstOrFail();
        $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $invoice = BillingInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->assertSame('pending', $subscription->status);
        $this->assertSame('yearly', $subscription->billing_cycle);
        $this->assertSame('30000.00', $subscription->unit_price);
        $this->assertSame('Growth', $subscription->plan_snapshot['name']);
        $this->assertTrue($subscription->plan_snapshot['feature_entitlements_enforced']);
        $this->assertEqualsCanonicalizing(['whatsapp' => true, 'commerce' => false], $subscription->plan_snapshot['feature_entitlements']);
        $this->assertSame($subscription->id, $invoice->tenant_subscription_id);
        $this->assertSame('33500.00', $invoice->total);
        $this->assertCount(2, $invoice->line_items);
        $this->assertSame('subscription', $invoice->line_items[0]['type']);
        $this->assertSame('onboarding', $invoice->line_items[1]['type']);
        $this->assertSame('3500', (string) $invoice->line_items[1]['unit_price']);
        $this->assertSame('unpaid', $invoice->status);
        $this->assertDatabaseHas('assisted_onboarding_requests', [
            'email' => 'subscription-owner@example.test',
            'payment_status' => 'pending',
        ]);
    }

    public function test_customer_can_purchase_a_subscription_later_from_billing_and_duplicate_active_or_pending_purchase_is_blocked(): void
    {
        $user = $this->user('billing-owner@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Billing Workspace',
            'slug' => 'billing-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Starter',
            'slug' => 'test-starter',
            'description' => 'Starter plan',
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'yearly_price' => null,
            'features' => ['Core inbox'],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->get('/business/billing')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Billing/Index')->has('subscriptionPlans'));

        $payload = ['plan_id' => $plan->id, 'billing_cycle' => 'monthly'];
        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/subscriptions', $payload)
            ->assertRedirect(route('business.billing.index'));

        $this->assertDatabaseCount('tenant_subscriptions', 1);
        $this->assertDatabaseCount('billing_invoices', 1);
        $this->assertDatabaseHas('tenant_subscriptions', [
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'status' => 'pending',
            'billing_cycle' => 'monthly',
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/subscriptions', $payload)
            ->assertStatus(409);
        $this->assertDatabaseCount('tenant_subscriptions', 1);
        $this->assertDatabaseCount('billing_invoices', 1);
    }

    public function test_subscription_billing_command_creates_only_one_manual_renewal_invoice_after_period_end(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Renewal Workspace',
            'slug' => 'renewal-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Renewal Plan',
            'slug' => 'renewal-plan',
            'currency' => 'PKR',
            'monthly_price' => 4200,
            'yearly_price' => 42000,
            'features' => ['Core'],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);
        $endedAt = now()->subDay();
        $subscription = TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 4200,
            'starts_at' => now()->subMonth(),
            'ends_at' => $endedAt,
            'next_billing_at' => $endedAt,
            'plan_snapshot' => ['name' => 'Renewal Plan'],
        ]);

        BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_subscription_id' => null,
            'invoice_number' => 'JWA-'.now()->format('Ym').'-ONBOARD1',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 1500,
            'discount_total' => 0,
            'total' => 1500,
            'line_items' => [['type' => 'onboarding', 'description' => 'One-time onboarding', 'quantity' => 1, 'unit_price' => 1500, 'total' => 1500]],
            'issued_at' => today()->subDays(8),
            'due_at' => today()->subDay(),
        ]);

        $this->artisan('billing:process-subscriptions')->assertExitCode(0);
        $this->assertDatabaseHas('billing_invoices', [
            'invoice_number' => 'JWA-'.now()->format('Ym').'-ONBOARD1',
            'status' => 'overdue',
        ]);
        $subscription->refresh();
        $this->assertSame('past_due', $subscription->status);
        $this->assertSame(1, BillingInvoice::query()->where('tenant_subscription_id', $subscription->id)->count());
        $invoice = BillingInvoice::query()->where('tenant_subscription_id', $subscription->id)->firstOrFail();
        $this->assertSame('overdue', $invoice->status);
        $this->assertSame('4200.00', $invoice->total);
        $this->assertSame('subscription_renewal', $invoice->line_items[0]['type']);
        $this->assertSame($subscription->id, $invoice->line_items[0]['subscription_id']);

        $this->artisan('billing:process-subscriptions')->assertExitCode(0);
        $this->assertSame(1, BillingInvoice::query()->where('tenant_subscription_id', $subscription->id)->count());

        // An overdue renewal invoice is still open and must not be duplicated.
        $invoice->update(['status' => 'overdue']);
        $this->artisan('billing:process-subscriptions')->assertExitCode(0);
        $this->assertSame(1, BillingInvoice::query()->where('tenant_subscription_id', $subscription->id)->count());
    }

    public function test_customer_can_schedule_subscription_cancellation_without_losing_paid_period_access(): void
    {
        $user = $this->user('cancel-owner@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Cancellation Workspace',
            'slug' => 'cancellation-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Cancel Plan',
            'slug' => 'cancel-plan',
            'currency' => 'PKR',
            'monthly_price' => 2000,
            'yearly_price' => null,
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
            'unit_price' => 2000,
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->addDays(20),
            'next_billing_at' => now()->addDays(20),
            'plan_snapshot' => ['name' => 'Cancel Plan'],
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/subscriptions/cancel')
            ->assertRedirect(route('business.billing.index'));

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertNull($subscription->cancelled_at);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'event' => 'tenant.subscription.cancellation_scheduled',
            'subject_id' => $subscription->id,
        ]);
    }

    public function test_scheduled_cancellation_finalizes_at_period_end_without_creating_a_renewal_invoice(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Cancelled Workspace',
            'slug' => 'cancelled-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Ending Plan',
            'slug' => 'ending-plan',
            'currency' => 'PKR',
            'monthly_price' => 2000,
            'yearly_price' => null,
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
            'unit_price' => 2000,
            'starts_at' => now()->subMonth(),
            'ends_at' => now()->subMinute(),
            'next_billing_at' => now()->subMinute(),
            'cancel_at_period_end' => true,
            'plan_snapshot' => ['name' => 'Ending Plan'],
        ]);

        $this->artisan('billing:process-subscriptions')->assertExitCode(0);
        $subscription->refresh();
        $this->assertSame('cancelled', $subscription->status);
        $this->assertNotNull($subscription->cancelled_at);
        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertDatabaseCount('billing_invoices', 0);
    }

    public function test_platform_admin_cannot_issue_a_second_subscription_for_active_tenant(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Existing Subscription Workspace',
            'slug' => 'existing-subscription-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Admin Issued Plan',
            'slug' => 'admin-issued-plan',
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'yearly_price' => null,
            'features' => [],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);
        TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 2500,
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->addDays(25),
            'next_billing_at' => now()->addDays(25),
            'plan_snapshot' => ['name' => 'Admin Issued Plan'],
        ]);

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/billing/invoices', [
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'billing_cycle' => 'monthly',
                'currency' => 'PKR',
                'onboarding_fee' => 0,
            ])->assertStatus(409);

        $this->assertSame(1, TenantSubscription::query()->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseCount('billing_invoices', 0);
    }

    public function test_customer_cannot_submit_a_second_pending_payment_proof_for_same_invoice(): void
    {
        $customer = $this->user('duplicate-proof@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Duplicate Proof Workspace',
            'slug' => 'duplicate-proof-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($customer->id, ['role' => 'business_admin', 'status' => 'active']);
        $invoice = BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_subscription_id' => null,
            'invoice_number' => 'JWA-'.now()->format('Ym').'-DUPLICATE1',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 1000,
            'discount_total' => 0,
            'total' => 1000,
            'line_items' => [['type' => 'onboarding', 'description' => 'One-time onboarding', 'quantity' => 1, 'unit_price' => 1000, 'total' => 1000]],
            'issued_at' => today(),
            'due_at' => today()->addDays(7),
        ]);
        $method = BillingPaymentMethod::query()->create([
            'name' => 'Bank Transfer',
            'type' => 'bank_transfer',
            'currency' => 'PKR',
            'is_active' => true,
            'is_public' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($customer)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/invoices/'.$invoice->id.'/payments', [
                'billing_payment_method_id' => $method->id,
                'transaction_reference' => 'DUPLICATE-PROOF-001',
            ])->assertRedirect();

        $this->actingAs($customer)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/invoices/'.$invoice->id.'/payments', [
                'billing_payment_method_id' => $method->id,
                'transaction_reference' => 'DUPLICATE-PROOF-002',
            ])->assertStatus(409);

        $this->assertSame(1, BillingPayment::query()->where('billing_invoice_id', $invoice->id)->count());
        $this->assertSame('pending', BillingPayment::query()->where('billing_invoice_id', $invoice->id)->firstOrFail()->status);
    }

    public function test_customer_cannot_submit_payment_using_an_inactive_method(): void
    {
        $customer = $this->user('inactive-method@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Inactive Method Workspace',
            'slug' => 'inactive-method-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($customer->id, ['role' => 'business_admin', 'status' => 'active']);
        $invoice = BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_subscription_id' => null,
            'invoice_number' => 'JWA-'.now()->format('Ym').'-INACTIVE1',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 1000,
            'discount_total' => 0,
            'total' => 1000,
            'line_items' => [['type' => 'onboarding', 'description' => 'One-time onboarding', 'quantity' => 1, 'unit_price' => 1000, 'total' => 1000]],
            'issued_at' => today(),
            'due_at' => today()->addDays(7),
        ]);
        $method = BillingPaymentMethod::query()->create([
            'name' => 'Disabled Bank Transfer',
            'type' => 'bank_transfer',
            'currency' => 'PKR',
            'is_active' => false,
            'is_public' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($customer)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/invoices/'.$invoice->id.'/payments', [
                'billing_payment_method_id' => $method->id,
                'transaction_reference' => 'INACTIVE-METHOD-001',
            ])->assertNotFound();

        $this->assertDatabaseCount('billing_payments', 0);
        $this->assertSame('unpaid', $invoice->fresh()->status);
    }

    public function test_rejected_payment_keeps_invoice_unpaid_and_allows_customer_to_retry(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $customer = $this->user('billing-customer@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Payment Retry Workspace',
            'slug' => 'payment-retry-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($customer->id, ['role' => 'business_admin', 'status' => 'active']);

        $invoice = BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_subscription_id' => null,
            'invoice_number' => 'JWA-'.now()->format('Ym').'-RETRY01',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 2500,
            'discount_total' => 0,
            'total' => 2500,
            'line_items' => [['type' => 'onboarding', 'description' => 'One-time onboarding', 'quantity' => 1, 'unit_price' => 2500, 'total' => 2500]],
            'issued_at' => today(),
            'due_at' => today()->addDays(7),
        ]);
        $method = BillingPaymentMethod::query()->create([
            'name' => 'Bank Transfer',
            'type' => 'bank_transfer',
            'currency' => 'PKR',
            'is_active' => true,
            'is_public' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($customer)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/invoices/'.$invoice->id.'/payments', [
                'billing_payment_method_id' => $method->id,
                'transaction_reference' => 'RETRY-REFERENCE-001',
                'customer_note' => 'First proof',
            ])->assertRedirect();

        $firstPayment = BillingPayment::query()->where('transaction_reference', 'RETRY-REFERENCE-001')->firstOrFail();

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/billing/payments/'.$firstPayment->id.'/review', [
                'decision' => 'reject',
                'review_note' => 'Receipt details are not readable.',
            ])->assertRedirect();

        $this->assertSame('rejected', $firstPayment->fresh()->status);
        $this->assertSame('unpaid', $invoice->fresh()->status);

        $this->actingAs($customer)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/invoices/'.$invoice->id.'/payments', [
                'billing_payment_method_id' => $method->id,
                'transaction_reference' => 'RETRY-REFERENCE-002',
                'customer_note' => 'Corrected proof',
            ])->assertRedirect();

        $secondPayment = BillingPayment::query()->where('transaction_reference', 'RETRY-REFERENCE-002')->firstOrFail();
        $this->assertSame('pending', $secondPayment->status);
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertSame(2, BillingPayment::query()->where('billing_invoice_id', $invoice->id)->count());
    }

    public function test_platform_owner_payment_approval_activates_subscription_once_and_records_billing_anchor(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Payment Approval Workspace',
            'slug' => 'payment-approval-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Approval Plan',
            'slug' => 'approval-plan',
            'currency' => 'PKR',
            'monthly_price' => 3000,
            'yearly_price' => null,
            'features' => ['Inbox'],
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
            'status' => 'pending',
            'currency' => 'PKR',
            'unit_price' => 3000,
            'plan_snapshot' => ['name' => 'Approval Plan'],
        ]);
        $invoice = BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_subscription_id' => $subscription->id,
            'invoice_number' => 'JWA-'.now()->format('Ym').'-APPROVE1',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 3000,
            'discount_total' => 0,
            'total' => 3000,
            'line_items' => [['type' => 'subscription', 'billing_cycle' => 'monthly', 'total' => 3000]],
            'issued_at' => today(),
            'due_at' => today()->addDays(7),
        ]);
        $method = BillingPaymentMethod::query()->create([
            'name' => 'Bank Transfer',
            'type' => 'bank_transfer',
            'currency' => 'PKR',
            'is_active' => true,
            'is_public' => true,
            'sort_order' => 1,
        ]);
        $payment = BillingPayment::query()->create([
            'tenant_id' => $tenant->id,
            'billing_invoice_id' => $invoice->id,
            'billing_payment_method_id' => $method->id,
            'submitted_by' => $admin->id,
            'amount' => 3000,
            'currency' => 'PKR',
            'transaction_reference' => 'BANK-APPROVAL-001',
            'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/billing/payments/'.$payment->id.'/review', [
                'decision' => 'approve',
                'review_note' => 'Transfer verified.',
            ])->assertRedirect();

        $invoice->refresh();
        $payment->refresh();
        $subscription->refresh();

        $this->assertSame('paid', $invoice->status);
        $this->assertSame('approved', $payment->status);
        $this->assertSame('active', $subscription->status);
        $this->assertNotNull($subscription->starts_at);
        $this->assertNotNull($subscription->ends_at);
        $this->assertSame((int) $subscription->starts_at->day, (int) $subscription->plan_snapshot['billing_anchor_day']);
        $this->assertSame((int) $subscription->starts_at->month, (int) $subscription->plan_snapshot['billing_anchor_month']);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/billing/payments/'.$payment->id.'/review', [
                'decision' => 'approve',
            ])->assertStatus(409);

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_database_rejects_invoice_linked_to_another_tenants_subscription(): void
    {
        $invoiceTenant = Tenant::query()->create([
            'name' => 'Invoice Owner Workspace',
            'slug' => 'invoice-owner-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $subscriptionTenant = Tenant::query()->create([
            'name' => 'Different Subscription Workspace',
            'slug' => 'different-subscription-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Tenant Isolation Plan',
            'slug' => 'tenant-isolation-plan',
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'yearly_price' => null,
            'features' => [],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);
        $subscription = TenantSubscription::query()->create([
            'tenant_id' => $subscriptionTenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'pending',
            'currency' => 'PKR',
            'unit_price' => 2500,
            'plan_snapshot' => ['name' => 'Tenant Isolation Plan'],
        ]);

        try {
            DB::transaction(function () use ($invoiceTenant, $subscription): void {
                BillingInvoice::query()->create([
                'tenant_id' => $invoiceTenant->id,
                'tenant_subscription_id' => $subscription->id,
                'invoice_number' => 'JWA-'.now()->format('Ym').'-TENANT1',
                'status' => 'unpaid',
                'currency' => 'PKR',
                'subtotal' => 2500,
                'discount_total' => 0,
                'total' => 2500,
                'line_items' => [['type' => 'subscription', 'billing_cycle' => 'monthly', 'total' => 2500]],
                'issued_at' => today(),
                'due_at' => today()->addDays(7),
                ]);
                $this->fail('Database must reject an invoice linked to another tenant subscription.');
            });
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseMissing('billing_invoices', ['invoice_number' => 'JWA-'.now()->format('Ym').'-TENANT1']);
        }
    }

    public function test_approved_early_renewal_extends_from_paid_period_end_and_keeps_anchor(): void
    {
        \Carbon\Carbon::setTestNow('2027-02-10 10:00:00');
        try {
            config(['platform.admin_emails' => ['platform-admin@example.test']]);
            $admin = $this->user('platform-admin@example.test');
            $tenant = Tenant::query()->create([
                'name' => 'Early Renewal Workspace',
                'slug' => 'early-renewal-workspace',
                'business_type' => 'retail',
                'timezone' => 'Asia/Karachi',
                'status' => 'active',
            ]);
            $plan = SubscriptionPlan::query()->create([
                'name' => 'Anniversary Plan',
                'slug' => 'anniversary-plan',
                'currency' => 'PKR',
                'monthly_price' => 3000,
                'yearly_price' => null,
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
                'unit_price' => 3000,
                'starts_at' => \Carbon\Carbon::parse('2027-01-31 10:00:00'),
                'ends_at' => \Carbon\Carbon::parse('2027-02-28 10:00:00'),
                'next_billing_at' => \Carbon\Carbon::parse('2027-02-28 10:00:00'),
                'plan_snapshot' => ['name' => 'Anniversary Plan', 'billing_anchor_day' => 31, 'billing_anchor_month' => 1],
            ]);
            $invoice = BillingInvoice::query()->create([
                'tenant_id' => $tenant->id,
                'tenant_subscription_id' => $subscription->id,
                'invoice_number' => 'JWA-202702-EARLY01',
                'status' => 'unpaid',
                'currency' => 'PKR',
                'subtotal' => 3000,
                'discount_total' => 0,
                'total' => 3000,
                'line_items' => [['type' => 'subscription_renewal', 'subscription_id' => $subscription->id, 'billing_cycle' => 'monthly', 'total' => 3000]],
                'issued_at' => today(),
                'due_at' => today()->addDays(7),
            ]);
            $method = BillingPaymentMethod::query()->create([
                'name' => 'Bank Transfer',
                'type' => 'bank_transfer',
                'currency' => 'PKR',
                'is_active' => true,
                'is_public' => true,
                'sort_order' => 1,
            ]);
            $payment = BillingPayment::query()->create([
                'tenant_id' => $tenant->id,
                'billing_invoice_id' => $invoice->id,
                'billing_payment_method_id' => $method->id,
                'submitted_by' => $admin->id,
                'amount' => 3000,
                'currency' => 'PKR',
                'transaction_reference' => 'EARLY-RENEWAL-001',
                'status' => 'pending',
            ]);

            $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
                ->post('/platform/billing/payments/'.$payment->id.'/review', [
                    'decision' => 'approve',
                    'review_note' => 'Renewal verified.',
                ])->assertRedirect();

            $this->assertSame('paid', $invoice->fresh()->status);
            $this->assertSame('active', $subscription->fresh()->status);
            $this->assertSame('2027-03-31 10:00:00', $subscription->fresh()->ends_at->format('Y-m-d H:i:s'));
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_late_manual_renewal_payment_reactivates_subscription_to_next_original_anniversary(): void
    {
        \Carbon\Carbon::setTestNow('2027-03-05 10:00:00');
        try {
            config(['platform.admin_emails' => ['platform-admin@example.test']]);
            $admin = $this->user('platform-admin@example.test');
            $tenant = Tenant::query()->create([
                'name' => 'Late Renewal Workspace',
                'slug' => 'late-renewal-workspace',
                'business_type' => 'retail',
                'timezone' => 'Asia/Karachi',
                'status' => 'active',
            ]);
            $plan = SubscriptionPlan::query()->create([
                'name' => 'Late Renewal Plan',
                'slug' => 'late-renewal-plan',
                'currency' => 'PKR',
                'monthly_price' => 3000,
                'yearly_price' => null,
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
                'status' => 'past_due',
                'currency' => 'PKR',
                'unit_price' => 3000,
                'starts_at' => \Carbon\Carbon::parse('2027-01-31 10:00:00'),
                'ends_at' => \Carbon\Carbon::parse('2027-02-28 10:00:00'),
                'next_billing_at' => \Carbon\Carbon::parse('2027-02-28 10:00:00'),
                'plan_snapshot' => ['name' => 'Late Renewal Plan', 'billing_anchor_day' => 31, 'billing_anchor_month' => 1],
            ]);
            $invoice = BillingInvoice::query()->create([
                'tenant_id' => $tenant->id,
                'tenant_subscription_id' => $subscription->id,
                'invoice_number' => 'JWA-202703-LATE001',
                'status' => 'unpaid',
                'currency' => 'PKR',
                'subtotal' => 3000,
                'discount_total' => 0,
                'total' => 3000,
                'line_items' => [['type' => 'subscription_renewal', 'subscription_id' => $subscription->id, 'billing_cycle' => 'monthly', 'total' => 3000]],
                'issued_at' => today(),
                'due_at' => today()->addDays(7),
            ]);
            $method = BillingPaymentMethod::query()->create([
                'name' => 'Bank Transfer',
                'type' => 'bank_transfer',
                'currency' => 'PKR',
                'is_active' => true,
                'is_public' => true,
                'sort_order' => 1,
            ]);
            $payment = BillingPayment::query()->create([
                'tenant_id' => $tenant->id,
                'billing_invoice_id' => $invoice->id,
                'billing_payment_method_id' => $method->id,
                'submitted_by' => $admin->id,
                'amount' => 3000,
                'currency' => 'PKR',
                'transaction_reference' => 'LATE-RENEWAL-001',
                'status' => 'pending',
            ]);

            $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
                ->post('/platform/billing/payments/'.$payment->id.'/review', [
                    'decision' => 'approve',
                    'review_note' => 'Late renewal verified.',
                ])->assertRedirect();

            $this->assertSame('paid', $invoice->fresh()->status);
            $this->assertSame('approved', $payment->fresh()->status);
            $this->assertSame('active', $subscription->fresh()->status);
            $this->assertSame('2027-03-31 10:00:00', $subscription->fresh()->ends_at->format('Y-m-d H:i:s'));
            $this->assertSame(31, (int) $subscription->fresh()->plan_snapshot['billing_anchor_day']);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_subscription_billing_period_keeps_original_monthly_and_yearly_anniversary(): void
    {
        $controller = app(\App\Http\Controllers\Platform\BillingController::class);
        $method = new \ReflectionMethod($controller, 'nextBillingPeriodEnd');
        $monthlyAnchor = ['billing_anchor_day' => 31, 'billing_anchor_month' => 1];

        $february = $method->invoke($controller, \Carbon\Carbon::parse('2027-01-31 10:00:00'), 'monthly', $monthlyAnchor);
        $march = $method->invoke($controller, $february, 'monthly', $monthlyAnchor);

        $this->assertSame('2027-02-28 10:00:00', $february->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-31 10:00:00', $march->format('Y-m-d H:i:s'));

        // A delayed payment after the February period ended should still renew
        // to the next original anniversary rather than adding a full month.
        $lateMonthlyRenewal = $method->invoke($controller, \Carbon\Carbon::parse('2027-03-05 10:00:00'), 'monthly', $monthlyAnchor);
        $this->assertSame('2027-03-31 10:00:00', $lateMonthlyRenewal->format('Y-m-d H:i:s'));

        $leapAnchor = ['billing_anchor_day' => 29, 'billing_anchor_month' => 2];
        $nonLeapYear = $method->invoke($controller, \Carbon\Carbon::parse('2024-02-29 10:00:00'), 'yearly', $leapAnchor);
        $nextNonLeapYear = $method->invoke($controller, $nonLeapYear, 'yearly', $leapAnchor);

        $this->assertSame('2025-02-28 10:00:00', $nonLeapYear->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-28 10:00:00', $nextNonLeapYear->format('Y-m-d H:i:s'));
    }


    public function test_assisted_onboarding_rejects_clinic_until_privacy_and_safety_review_is_complete(): void
    {
        $package = $this->package();

        $this->post('/assisted-onboarding', [
            'package_id' => $package->id,
            'contact_name' => 'Clinic Contact',
            'business_name' => 'Restricted Clinic',
            'email' => 'clinic-contact@example.test',
            'phone' => '+923001234567',
            'business_type' => 'clinic',
            'consent_to_contact' => true,
        ])->assertSessionHasErrors('business_type');

        $this->assertDatabaseCount('assisted_onboarding_requests', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_cancelling_assisted_onboarding_removes_only_its_item_from_a_combined_invoice(): void
    {
        Notification::fake();
        $package = $this->package('combined-cancellation');
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Combined Cancellation Plan',
            'slug' => 'combined-cancellation-plan',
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
            'name' => 'Combined Owner',
            'email' => 'combined-owner@example.test',
            'business_name' => 'Combined Cancellation Workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'onboarding_package_id' => $package->id,
            'phone' => '+923001234567',
            'consent_to_contact' => true,
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ])->assertRedirect(route('verification.notice'));

        $tenant = Tenant::query()->where('slug', 'combined-cancellation-workspace')->firstOrFail();
        $invoice = BillingInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $onboardingRequest = AssistedOnboardingRequest::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertCount(2, $invoice->line_items);
        $invoice->update(['discount_total' => 600, 'total' => (float) $invoice->subtotal - 600]);

        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->put('/platform/assisted-onboarding/'.$onboardingRequest->id, ['status' => 'cancelled'])
            ->assertRedirect();

        $invoice->refresh();
        $this->assertSame('unpaid', $invoice->status);
        $this->assertCount(1, $invoice->line_items);
        $this->assertSame('subscription', $invoice->line_items[0]['type']);
        $this->assertArrayNotHasKey('onboarding_request_id', $invoice->line_items[0]);
        $this->assertSame(2500.0, (float) $invoice->subtotal);
        $this->assertSame(200.0, (float) $invoice->discount_total);
        $this->assertSame(2300.0, (float) $invoice->total);
        $this->assertSame('cancelled', $onboardingRequest->fresh()->status);
    }

    public function test_cancelling_assisted_onboarding_is_blocked_while_payment_proof_is_pending(): void
    {
        $user = $this->user('pending-onboarding-proof@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Pending Onboarding Proof Workspace',
            'slug' => 'pending-onboarding-proof-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $package = $this->package('pending-proof');

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/billing/assisted-onboarding', [
                'package_id' => $package->id,
                'phone' => '+923001234567',
                'consent_to_contact' => true,
            ])->assertRedirect('/business/billing');

        $request = AssistedOnboardingRequest::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $invoice = BillingInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();
        BillingPayment::query()->create([
            'tenant_id' => $tenant->id,
            'billing_invoice_id' => $invoice->id,
            'submitted_by' => $user->id,
            'amount' => $invoice->total,
            'currency' => $invoice->currency,
            'transaction_reference' => 'PENDING-ONBOARDING-CANCEL-001',
            'status' => 'pending',
        ]);

        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->put('/platform/assisted-onboarding/'.$request->id, ['status' => 'cancelled'])
            ->assertSessionHasErrors('status');

        $this->assertSame('requested', $request->fresh()->status);
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertDatabaseHas('billing_payments', ['billing_invoice_id' => $invoice->id, 'status' => 'pending']);
    }

    public function test_paid_assisted_onboarding_cannot_be_cancelled_without_a_refund_workflow(): void
    {
        $customer = $this->user('paid-onboarding-customer@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Paid Onboarding Workspace',
            'slug' => 'paid-onboarding-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $package = $this->package('paid-onboarding');
        $request = AssistedOnboardingRequest::query()->create([
            'tenant_id' => $tenant->id,
            'onboarding_package_id' => $package->id,
            'package_name_snapshot' => $package->name,
            'setup_fee_snapshot' => $package->price,
            'currency_snapshot' => 'PKR',
            'contact_name' => 'Paid Customer',
            'business_name' => $tenant->name,
            'email' => $customer->email,
            'phone' => '+923001234567',
            'business_type' => 'retail',
            'consent_to_contact' => true,
            'status' => 'reviewing',
            'payment_status' => 'pending',
        ]);
        $invoice = BillingInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'invoice_number' => 'JWA-'.now()->format('Ym').'-PAID01',
            'status' => 'unpaid',
            'currency' => 'PKR',
            'subtotal' => 5000,
            'discount_total' => 0,
            'total' => 5000,
            'line_items' => [[
                'type' => 'onboarding',
                'onboarding_request_id' => $request->id,
                'description' => 'Assisted onboarding',
                'quantity' => 1,
                'unit_price' => 5000,
                'total' => 5000,
            ]],
            'issued_at' => today(),
            'due_at' => today()->addDays(7),
        ]);
        $method = BillingPaymentMethod::query()->create([
            'name' => 'Paid Onboarding Bank',
            'type' => 'bank_transfer',
            'currency' => 'PKR',
            'is_active' => true,
            'is_public' => true,
            'sort_order' => 1,
        ]);
        $payment = BillingPayment::query()->create([
            'tenant_id' => $tenant->id,
            'billing_invoice_id' => $invoice->id,
            'billing_payment_method_id' => $method->id,
            'submitted_by' => $customer->id,
            'amount' => 5000,
            'currency' => 'PKR',
            'transaction_reference' => 'PAID-ONBOARDING-REF-001',
            'status' => 'pending',
        ]);

        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/billing/payments/'.$payment->id.'/review', [
                'decision' => 'approve',
            ])->assertRedirect();

        $this->assertSame('approved', $payment->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('paid', $request->fresh()->payment_status);

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->put('/platform/assisted-onboarding/'.$request->id, ['status' => 'cancelled'])
            ->assertSessionHasErrors('status');

        $this->assertSame('reviewing', $request->fresh()->status);
        $this->assertSame('paid', $request->fresh()->payment_status);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('approved', $payment->fresh()->status);
    }

    private function package(string $slug = 'standard'): OnboardingPackage
    {
        return OnboardingPackage::query()->create([
            'name' => $slug === 'standard' ? 'Standard' : ucfirst($slug),
            'slug' => 'test-'.$slug,
            'description' => 'Assisted setup package',
            'price' => $slug === 'standard' ? 3500 : 5000,
            'currency' => 'PKR',
            'features' => ['Setup'],
            'feature_entitlements' => ['whatsapp' => true],
            'is_active' => true,
            'sort_order' => 10,
        ]);
    }

    private function user(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Platform User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        if (in_array(mb_strtolower($email), config('platform.admin_emails', []), true)) {
            $user->forceFill([
                'platform_mfa_secret' => app(\App\Support\Security\Totp::class)->generateSecret(),
                'platform_mfa_enabled_at' => now(),
            ])->save();
        }
        return $user;
    }
}
