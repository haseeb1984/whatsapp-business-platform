<?php

namespace Tests\Feature;

use App\Models\AssistedOnboardingRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistedOnboardingAdminPaymentAuthorityTest extends TestCase
{
    use RefreshDatabase;

    public function test_onboarding_operations_screen_cannot_mark_a_fee_paid_or_waived(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $request = AssistedOnboardingRequest::query()->create([
            'package_name_snapshot' => 'Guided Setup',
            'setup_fee_snapshot' => '5000.00',
            'currency_snapshot' => 'PKR',
            'contact_name' => 'Business Owner',
            'business_name' => 'Example Business',
            'email' => 'owner@example.test',
            'phone' => '+923001234567',
            'business_type' => 'retail',
            'consent_to_contact' => true,
            'status' => 'requested',
            'payment_status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->put('/platform/assisted-onboarding/'.$request->id, [
                'status' => 'reviewing',
                'payment_status' => 'paid',
            ])
            ->assertSessionHasErrors('payment_status');

        $this->assertSame('requested', $request->fresh()->status);
        $this->assertSame('pending', $request->fresh()->payment_status);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->put('/platform/assisted-onboarding/'.$request->id, [
                'status' => 'reviewing',
                'payment_status' => 'waived',
            ])
            ->assertSessionHasErrors('payment_status');

        $this->assertSame('pending', $request->fresh()->payment_status);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->put('/platform/assisted-onboarding/'.$request->id, [
                'status' => 'reviewing',
                'internal_notes' => 'Waiting for the customer to submit invoice payment proof.',
            ])
            ->assertRedirect();

        $this->assertSame('reviewing', $request->fresh()->status);
        $this->assertSame('pending', $request->fresh()->payment_status);
    }

    private function user(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Platform User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill([
            'email_verified_at' => now(),
            'platform_mfa_secret' => app(\App\Support\Security\Totp::class)->generateSecret(),
            'platform_mfa_enabled_at' => now(),
        ])->save();

        return $user;
    }
}
