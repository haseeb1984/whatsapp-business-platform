<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;


    public function test_register_page_preselects_a_valid_public_plan_from_pricing_cta(): void
    {
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Pricing CTA Plan',
            'slug' => 'pricing-cta-plan',
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'yearly_price' => 25000,
            'features' => ['Shared inbox'],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $this->get('/register?plan='.$plan->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/Register')
                ->where('selectedPlanId', $plan->id));
    }

    public function test_registration_creates_a_user_and_an_isolated_business_workspace(): void
    {
        $response = $this->post('/register', [
            'name' => 'Business Owner',
            'email' => 'owner@example.test',
            'business_name' => 'Example Studio',
            'business_type' => 'salon_beauty',
            'timezone' => 'Asia/Karachi',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ]);

        $user = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $tenant = Tenant::query()->where('slug', 'example-studio')->firstOrFail();

        $response->assertRedirect(route('verification.notice'));
        $response->assertSessionHas('auth_session_version', 1);
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($tenant->users()->whereKey($user->id)->wherePivot('role', 'business_admin')->exists());
        $this->assertSame('Asia/Karachi', $tenant->timezone);
        $this->assertSame('salon_beauty', $tenant->business_type);
    }

    #[DataProvider('supportedBusinessTypes')]
    public function test_registration_creates_the_selected_business_vertical(string $businessType): void
    {
        $this->post('/register', [
            'name' => 'Vertical Owner',
            'email' => $businessType.'-owner@example.test',
            'business_name' => ucfirst(str_replace('_', ' ', $businessType)).' Workspace',
            'business_type' => $businessType,
            'timezone' => 'Asia/Karachi',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ])->assertRedirect(route('verification.notice'));

        $this->assertDatabaseHas('tenants', ['business_type' => $businessType]);
    }

    public static function supportedBusinessTypes(): array
    {
        return [
            'retail' => ['retail'],
            'salon and beauty' => ['salon_beauty'],
            'restaurant and food' => ['restaurant'],
            'professional services' => ['professional_services'],
        ];
    }

    public function test_registration_rejects_unknown_business_types(): void
    {
        $this->from('/register')->post('/register', [
            'name' => 'Retail Owner',
            'email' => 'retail-owner@example.test',
            'business_name' => 'Retail Shop',
            'business_type' => 'unknown_vertical',
            'timezone' => 'Asia/Karachi',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ])->assertSessionHasErrors('business_type');

        $this->assertDatabaseCount('tenants', 0);
    }

    public function test_registration_rejects_weak_passwords_and_duplicate_email_addresses(): void
    {
        User::query()->create([
            'name' => 'Existing User',
            'email' => 'existing@example.test',
            'password' => 'ExistingPassword123',
        ]);

        $this->from('/register')->post('/register', [
            'name' => 'Another User',
            'email' => 'existing@example.test',
            'business_name' => 'Another Studio',
            'timezone' => 'Asia/Karachi',
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])->assertSessionHasErrors(['email', 'password']);

        $this->assertGuest();
        $this->assertDatabaseCount('tenants', 0);
    }

    public function test_login_regenerates_session_and_logout_invalidates_it(): void
    {
        $user = User::query()->create([
            'name' => 'Business Owner',
            'email' => 'owner@example.test',
            'password' => 'StrongPassword123',
        ]);
        $tenant = Tenant::query()->create(['name' => 'Example Studio', 'slug' => 'example-studio']);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        $user->forceFill(['email_verified_at' => now()])->save();

        $this->post('/login', [
            'email' => 'owner@example.test',
            'password' => 'StrongPassword123',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_stale_authenticated_session_version_is_revoked(): void
    {
        $user = User::query()->create([
            'name' => 'Session Owner',
            'email' => 'session-owner@example.test',
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['auth_session_version' => 3, 'email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create(['name' => 'Session Workspace', 'slug' => 'session-workspace']);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        $this->actingAs($user)->withSession([
            'current_tenant_id' => $tenant->id,
            'auth_session_version' => 2,
        ])->get('/dashboard')->assertRedirect(route('login'));

        $this->assertGuest();
    }

}
