<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\WhatsAppConnection;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_admin_can_save_a_connection_with_an_encrypted_token(): void
    {
        [$user, $tenant] = $this->workspace('wa-admin@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/whatsapp', [
            'phone_number_id' => '123456789012345',
            'waba_id' => '987654321098765',
            'display_phone_number' => '+1 555 0100',
            'verified_name' => 'Example Business',
            'access_token' => 'super-secret-meta-access-token',
        ])->assertRedirect();

        $connection = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->firstOrFail());
        $this->assertSame('super-secret-meta-access-token', $connection->access_token);
        $this->assertNotSame('super-secret-meta-access-token', $connection->getRawOriginal('access_token'));
        $this->assertSame('pending', $connection->status);

        $this->get('/business/whatsapp')
            ->assertOk()
            ->assertDontSee('super-secret-meta-access-token')
            ->assertSee('123456789012345');
    }

    public function test_replacing_an_embedded_signup_token_clears_stale_expiry_and_refresh_failure(): void
    {
        [$user, $tenant] = $this->workspace('wa-token-replacement@example.test');
        $connection = TenantContext::runForTenant($tenant->id, function () use ($tenant): WhatsAppConnection {
            $connection = WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012390',
                'waba_id' => '987654321098790',
                'access_token' => 'old-embedded-signup-token',
                'status' => 'active',
            ]);
            $connection->forceFill([
                'access_token_expires_at' => now()->addDays(2),
                'token_refresh_failed_at' => now()->subHour(),
            ])->save();

            return $connection;
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->put('/business/whatsapp/'.$connection->id, [
            'phone_number_id' => '123456789012390',
            'waba_id' => '987654321098790',
            'access_token' => 'new-manual-access-token',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $updated = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->findOrFail($connection->id));
        $this->assertSame('new-manual-access-token', $updated->access_token);
        $this->assertNull($updated->access_token_expires_at);
        $this->assertNull($updated->token_refresh_failed_at);
        $this->assertSame('pending', $updated->status);
        $this->assertNull($updated->verified_at);
    }

    public function test_embedded_signup_exchanges_code_subscribes_and_registers_phone_before_activation(): void
    {
        config([
            'services.meta.app_id' => '123456789',
            'services.meta.app_secret' => 'meta-app-secret-for-tests',
            'services.meta.graph_api_version' => 'v24.0',
            'services.meta.embedded_signup_config_id' => '987654321',
        ]);
        Http::fake([
            'https://graph.facebook.com/v24.0/oauth/access_token*' => Http::response([
                'access_token' => 'embedded-signup-business-token',
                'token_type' => 'bearer',
                'expires_in' => 5183944,
            ], 200),
            'https://graph.facebook.com/v24.0/123456789012399/register' => Http::response(['success' => true], 200),
            'https://graph.facebook.com/v24.0/123456789012399*' => Http::response([
                'id' => '123456789012399',
                'display_phone_number' => '+1 555 0199',
                'verified_name' => 'Embedded Signup Business',
            ], 200),
            'https://graph.facebook.com/v24.0/987654321098799/phone_numbers*' => Http::response([
                'data' => [['id' => '123456789012399']],
            ], 200),
            'https://graph.facebook.com/v24.0/987654321098799/subscribed_apps' => Http::response(['success' => true], 200),
        ]);

        [$user, $tenant] = $this->workspace('wa-embedded-signup@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/whatsapp/embedded-signup', [
            'code' => 'temporary-meta-exchange-code-123456789',
            'phone_number_id' => '123456789012399',
            'waba_id' => '987654321098799',
            'pin' => '604219',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $connection = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->firstOrFail());
        $this->assertSame('active', $connection->status);
        $this->assertSame('embedded-signup-business-token', $connection->access_token);
        $this->assertNotSame('embedded-signup-business-token', $connection->getRawOriginal('access_token'));
        $this->assertSame('Embedded Signup Business', $connection->verified_name);
        $this->assertTrue($connection->access_token_expires_at->greaterThan(now()->addDays(59)));

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/123456789012399/register')
            && $request['messaging_product'] === 'whatsapp'
            && $request['pin'] === '604219');
    }

    public function test_embedded_signup_uses_configured_expiry_when_meta_omits_expires_in(): void
    {
        config([
            'services.meta.app_id' => '123456789',
            'services.meta.app_secret' => 'meta-app-secret-for-tests',
            'services.meta.graph_api_version' => 'v24.0',
            'services.meta.embedded_signup_config_id' => '987654321',
            'services.meta.embedded_signup_token_lifetime_days' => 60,
        ]);
        Http::fake([
            'https://graph.facebook.com/v24.0/oauth/access_token*' => Http::response([
                'access_token' => 'token-with-configured-lifetime',
                'token_type' => 'bearer',
            ], 200),
            'https://graph.facebook.com/v24.0/123456789012397/register' => Http::response(['success' => true], 200),
            'https://graph.facebook.com/v24.0/123456789012397*' => Http::response([
                'id' => '123456789012397',
                'display_phone_number' => '+1 555 0197',
                'verified_name' => 'Configured Lifetime Business',
            ], 200),
            'https://graph.facebook.com/v24.0/987654321098797/phone_numbers*' => Http::response([
                'data' => [['id' => '123456789012397']],
            ], 200),
            'https://graph.facebook.com/v24.0/987654321098797/subscribed_apps' => Http::response(['success' => true], 200),
        ]);

        [$user, $tenant] = $this->workspace('wa-expiry-configured@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/whatsapp/embedded-signup', [
            'code' => 'temporary-meta-exchange-code-123456789',
            'phone_number_id' => '123456789012397',
            'waba_id' => '987654321098797',
            'pin' => '604219',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $connection = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->firstOrFail());
        $this->assertSame('active', $connection->status);
        $this->assertSame('token-with-configured-lifetime', $connection->access_token);
        $this->assertTrue($connection->access_token_expires_at->greaterThan(now()->addDays(59)));
    }

    public function test_embedded_signup_reserves_subscription_capacity_before_meta_side_effects(): void
    {
        config([
            'services.meta.app_id' => '123456789',
            'services.meta.app_secret' => 'meta-app-secret-for-tests',
            'services.meta.graph_api_version' => 'v24.0',
            'services.meta.embedded_signup_config_id' => '987654321',
        ]);
        Http::fake([
            'https://graph.facebook.com/v24.0/oauth/access_token*' => Http::response([
                'access_token' => 'embedded-signup-business-token',
                'token_type' => 'bearer',
                'expires_in' => 5183944,
            ], 200),
            'https://graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unexpected Meta side effect']], 500),
        ]);

        [$user, $tenant] = $this->workspace('wa-embedded-capacity@example.test');
        TenantContext::runForTenant($tenant->id, function () use ($tenant): void {
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012398',
                'waba_id' => '987654321098798',
                'access_token' => 'existing-business-token',
                'status' => 'pending',
            ]);
        });
        $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $snapshot = $subscription->plan_snapshot;
        $snapshot['limits']['whatsapp_connections'] = 1;
        $subscription->forceFill(['plan_snapshot' => $snapshot])->save();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->post('/business/whatsapp/embedded-signup', [
            'code' => 'temporary-meta-exchange-code-capacity-123',
            'phone_number_id' => '123456789012399',
            'waba_id' => '987654321098799',
            'pin' => '604219',
        ])->assertSessionHasErrors('connection');

        $this->assertDatabaseCount('whatsapp_connections', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/access_token'));
    }

    public function test_whatsapp_connection_limit_is_scoped_to_the_current_tenant(): void
    {
        [, $tenantA] = $this->workspace('wa-capacity-tenant-a@example.test');
        TenantContext::runForTenant($tenantA->id, function (): void {
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123450000000071',
                'waba_id' => '987650000000071',
                'access_token' => 'tenant-a-business-token',
                'status' => 'pending',
            ]);
        });

        [$userB, $tenantB] = $this->workspace('wa-capacity-tenant-b@example.test');
        $subscription = TenantSubscription::query()->where('tenant_id', $tenantB->id)->firstOrFail();
        $snapshot = $subscription->plan_snapshot;
        $snapshot['limits']['whatsapp_connections'] = 1;
        $subscription->forceFill(['plan_snapshot' => $snapshot])->save();

        $this->actingAs($userB)->withSession(['current_tenant_id' => $tenantB->id]);
        $this->post('/business/whatsapp', [
            'phone_number_id' => '123450000000072',
            'waba_id' => '987650000000072',
            'access_token' => 'tenant-b-business-token',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('whatsapp_connections', [
            'tenant_id' => $tenantB->id,
            'phone_number_id' => '123450000000072',
        ]);
        $this->assertDatabaseCount('whatsapp_connections', 2);
    }

    public function test_meta_verification_activates_a_connection_only_after_matching_phone_id(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Http::fake([
            'https://graph.facebook.com/v24.0/123456789012345*' => Http::response([
                'id' => '123456789012345',
                'display_phone_number' => '+1 555 0100',
                'verified_name' => 'Example Verified Business',
                'status' => 'CONNECTED',
            ], 200),
            'https://graph.facebook.com/v24.0/987654321098765/phone_numbers*' => Http::response([
                'data' => [['id' => '123456789012345']],
            ], 200),
            'https://graph.facebook.com/v24.0/987654321098765/subscribed_apps' => Http::response([
                'success' => true,
            ], 200),
        ]);

        [$user, $tenant] = $this->workspace('wa-verify@example.test');
        $connection = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->create([
            'phone_number_id' => '123456789012345',
            'waba_id' => '987654321098765',
            'access_token' => 'verified-long-lived-access-token',
            'status' => 'pending',
        ]));
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/whatsapp/'.$connection->id.'/verify')->assertRedirect();
        $verified = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->findOrFail($connection->id));
        $this->assertSame('active', $verified->status);
        $this->assertSame('Example Verified Business', $verified->verified_name);
        $this->assertNotNull($verified->verified_at);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer verified-long-lived-access-token'));
    }

    public function test_meta_verification_does_not_activate_a_phone_number_until_cloud_api_registration_is_connected(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Http::fake([
            'https://graph.facebook.com/v24.0/123456789012347*' => Http::response([
                'id' => '123456789012347',
                'display_phone_number' => '+1 555 0101',
                'verified_name' => 'Not Yet Registered Business',
                'status' => 'PENDING',
            ], 200),
            'https://graph.facebook.com/v24.0/987654321098767/phone_numbers*' => Http::response([
                'data' => [['id' => '123456789012347']],
            ], 200),
            'https://graph.facebook.com/v24.0/987654321098767/subscribed_apps' => Http::response([
                'success' => true,
            ], 200),
        ]);

        [$user, $tenant] = $this->workspace('wa-verify-not-registered@example.test');
        $connection = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->create([
            'phone_number_id' => '123456789012347',
            'waba_id' => '987654321098767',
            'access_token' => 'pending-registration-access-token',
            'status' => 'pending',
        ]));
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/whatsapp/'.$connection->id.'/verify')
            ->assertSessionHasErrors('connection');

        $pending = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->findOrFail($connection->id));
        $this->assertSame('pending', $pending->status);
        $this->assertNull($pending->verified_at);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/messages'));
    }

    public function test_meta_verification_failure_keeps_the_connection_pending(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid token']], 401)]);

        [$user, $tenant] = $this->workspace('wa-verify-fail@example.test');
        $connection = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->create([
            'phone_number_id' => '123456789012346',
            'waba_id' => '987654321098766',
            'access_token' => 'invalid-long-lived-access-token',
            'status' => 'pending',
        ]));
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/whatsapp/'.$connection->id.'/verify')->assertSessionHasErrors('connection');
        $this->assertDatabaseHas('whatsapp_connections', ['id' => $connection->id, 'status' => 'pending']);
    }

    public function test_phone_number_id_cannot_be_claimed_by_another_tenant(): void
    {
        [, $tenantA] = $this->workspace('wa-owner-a@example.test');
        [$userB, $tenantB] = $this->workspace('wa-owner-b@example.test');

        TenantContext::runForTenant($tenantA->id, function (): void {
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123450000000001',
                'waba_id' => '987650000000001',
                'access_token' => 'first-long-lived-access-token',
                'status' => 'pending',
            ]);
        });

        $this->actingAs($userB)->withSession(['current_tenant_id' => $tenantB->id]);
        $this->post('/business/whatsapp', [
            'phone_number_id' => '123450000000001',
            'waba_id' => '987650000000002',
            'access_token' => 'second-long-lived-access-token',
        ])->assertSessionHasErrors('phone_number_id');

        $this->assertDatabaseCount('whatsapp_connections', 1);
    }

    public function test_user_cannot_verify_another_tenants_whatsapp_connection(): void
    {
        Http::fake();

        [$userA, $tenantA] = $this->workspace('wa-foreign-a@example.test');
        [, $tenantB] = $this->workspace('wa-foreign-b@example.test');
        $foreignConnection = TenantContext::runForTenant($tenantB->id, fn () => WhatsAppConnection::query()->create([
            'phone_number_id' => '123450000000099',
            'waba_id' => '987650000000099',
            'access_token' => 'tenant-b-secret-access-token',
            'status' => 'pending',
        ]));

        TenantContext::runForTenant($tenantB->id, fn () => \App\Models\WhatsAppTemplate::query()->create([
            'whatsapp_connection_id' => $foreignConnection->id,
            'provider_template_id' => 'foreign-provider-template-987',
            'name' => 'tenant_b_private_template',
            'language' => 'en_US',
            'category' => 'UTILITY',
            'status' => 'APPROVED',
            'components' => [],
            'synced_at' => now(),
        ]));

        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);

        $this->get('/business/whatsapp')
            ->assertOk()
            ->assertDontSee('123450000000099')
            ->assertDontSee('foreign-provider-template-987')
            ->assertDontSee('tenant_b_private_template');
        $this->put('/business/whatsapp/'.$foreignConnection->id, [])->assertNotFound();
        $this->post('/business/whatsapp/'.$foreignConnection->id.'/verify')->assertNotFound();
        $this->post('/business/whatsapp/'.$foreignConnection->id.'/templates/sync')->assertNotFound();
        $this->delete('/business/whatsapp/'.$foreignConnection->id)->assertNotFound();

        Http::assertNothingSent();
        $this->assertDatabaseHas('whatsapp_connections', [
            'id' => $foreignConnection->id,
            'tenant_id' => $tenantB->id,
            'status' => 'pending',
        ]);
    }

    public function test_staff_cannot_view_or_create_whatsapp_connections(): void
    {
        [$user, $tenant] = $this->workspace('wa-staff@example.test', 'staff');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->get('/business/whatsapp')->assertForbidden();
        $this->post('/business/whatsapp', [])->assertForbidden();
    }

    private function workspace(string $email, string $role = 'business_admin'): array
    {
        $user = User::query()->create([
            'name' => 'WhatsApp User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'WhatsApp Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
        ]);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        return [$user, $tenant];
    }
}
