<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\WhatsAppConnection;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaBusinessTokenRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduler_command_refreshes_expiring_tenant_token_and_encrypts_replacement(): void
    {
        config([
            'services.meta.app_id' => '123456789',
            'services.meta.app_secret' => 'meta-app-secret-for-tests',
            'services.meta.graph_api_version' => 'v24.0',
            'services.meta.embedded_signup_token_lifetime_days' => 60,
        ]);
        Http::fake([
            'https://graph.facebook.com/v24.0/oauth/access_token*' => Http::response([
                'access_token' => 'rotated-business-system-user-token',
                'token_type' => 'bearer',
                'expires_in' => 5183944,
            ], 200),
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Token Refresh Workspace',
            'slug' => 'token-refresh-workspace',
        ]);
        $connection = TenantContext::runForTenant($tenant->id, function (): WhatsAppConnection {
            $connection = WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012399',
                'waba_id' => '987654321098799',
                'access_token' => 'old-business-system-user-token',
                'status' => 'active',
            ]);
            $connection->forceFill(['access_token_expires_at' => now()->addDays(3)])->save();
            return $connection;
        });

        $this->artisan('whatsapp:refresh-expiring-tokens')->assertExitCode(0);

        $refreshed = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->findOrFail($connection->id));
        $this->assertSame('rotated-business-system-user-token', $refreshed->access_token);
        $this->assertNotSame('rotated-business-system-user-token', $refreshed->getRawOriginal('access_token'));
        $this->assertTrue($refreshed->access_token_expires_at->greaterThan(now()->addDays(59)));
        $this->assertNull($refreshed->token_refresh_failed_at);

        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/oauth/access_token')
                && ($query['grant_type'] ?? null) === 'fb_exchange_token'
                && ($query['client_id'] ?? null) === '123456789'
                && ($query['set_token_expires_in_60_days'] ?? null) === 'true'
                && ($query['fb_exchange_token'] ?? null) === 'old-business-system-user-token';
        });
    }

    public function test_failed_refresh_records_warning_without_replacing_existing_secret(): void
    {
        config([
            'services.meta.app_id' => '123456789',
            'services.meta.app_secret' => 'meta-app-secret-for-tests',
            'services.meta.graph_api_version' => 'v24.0',
        ]);
        Http::fake([
            'https://graph.facebook.com/v24.0/oauth/access_token*' => Http::response([
                'error' => ['message' => 'Invalid OAuth access token'],
            ], 400),
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Failed Token Refresh Workspace',
            'slug' => 'failed-token-refresh-workspace',
        ]);
        $connection = TenantContext::runForTenant($tenant->id, function (): WhatsAppConnection {
            $connection = WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012398',
                'waba_id' => '987654321098798',
                'access_token' => 'still-current-token',
                'status' => 'active',
            ]);
            $connection->forceFill(['access_token_expires_at' => now()->addDays(2)])->save();
            return $connection;
        });

        $this->artisan('whatsapp:refresh-expiring-tokens')->assertExitCode(1);

        $refreshed = TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->findOrFail($connection->id));
        $this->assertSame('still-current-token', $refreshed->access_token);
        $this->assertNotNull($refreshed->token_refresh_failed_at);
        $this->assertSame('active', $refreshed->status);
    }
}
