<?php

namespace Tests\\Feature;

use App\\Models\\Tenant;
use App\\Models\\WhatsAppConnection;
use App\\Support\\Tenancy\\TenantContext;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Artisan;
use Illuminate\\Support\\Facades\\Http;
use Symfony\\Component\\Console\\Command\\Command;
use Tests\\TestCase;

class MetaTokenRefreshCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_refresh_command_continues_past_a_failed_first_batch_candidate(): void
    {
        config([
            'services.meta.graph_api_version' => 'v24.0',
            'services.meta.app_id' => 'test-meta-app-id',
            'services.meta.app_secret' => 'test-meta-app-secret',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Token Refresh Batch Workspace',
            'slug' => 'token-refresh-batch-workspace',
        ]);

        $connectionIds = TenantContext::runForTenant($tenant->id, function () {
            $ids = [];

            for ($index = 1; $index <= 101; $index++) {
                $connection = WhatsAppConnection::query()->create([
                    'phone_number_id' => '1555000'.str_pad((string) $index, 6, '0', STR_PAD_LEFT),
                    'waba_id' => '166600000000001',
                    'access_token' => 'existing-token-'.$index,
                    'status' => 'active',
                ]);

                $connection->forceFill([
                    'access_token_expires_at' => now()->addDays(2),
                    'token_refresh_failed_at' => null,
                ])->save();

                $ids[] = $connection->id;
            }

            return $ids;
        });

        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            if ($calls === 1) {
                return Http::response(['error' => ['message' => 'Expired or revoked token']], 400);
            }

            return Http::response([
                'access_token' => 'rotated-token-'.$calls,
                'expires_in' => 5184000,
            ], 200);
        });

        $exitCode = Artisan::call('whatsapp:refresh-expiring-tokens');

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertSame(101, $calls);
        Http::assertSentCount(101);

        TenantContext::runForTenant($tenant->id, function () use ($connectionIds): void {
            $connections = WhatsAppConnection::query()->whereIn('id', $connectionIds)->get();

            $this->assertCount(101, $connections);
            $this->assertSame(1, $connections->filter(fn (WhatsAppConnection $connection) => $connection->token_refresh_failed_at !== null)->count());
            $this->assertSame(100, $connections->filter(fn (WhatsAppConnection $connection) => $connection->token_refresh_failed_at === null
                && str_starts_with($connection->access_token, 'rotated-token-'))->count());
        });
    }
}
