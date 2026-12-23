<?php

namespace Tests\Feature;

use App\Exceptions\AiProviderException;
use App\Models\Tenant;
use App\Models\SubscriptionPlan;
use App\Models\TenantSubscription;
use App\Services\AI\GroqProvider;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiUsageMeteringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.groq.api_key' => 'test-groq-secret',
            'services.groq.model' => 'test-model',
            'services.groq.base_url' => 'https://api.groq.com/openai/v1',
            'services.groq.timeout' => 5,
            'services.groq.rate_limit_cooldown_seconds' => 60,
            'services.groq.daily_request_limit' => 0,
            'services.groq.daily_token_limit' => 0,
            'cache.default' => 'array',
        ]);
        Cache::flush();
    }

    public function test_successful_provider_usage_is_attributed_to_the_active_tenant_without_storing_content(): void
    {
        $tenant = $this->tenant('ai-meter-success');
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Approved answer']]],
                'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 20],
            ]),
        ]);

        TenantContext::runForTenant($tenant->id, fn () => app(GroqProvider::class)->generate([
            ['role' => 'user', 'content' => 'private customer message must never be stored'],
        ]));

        $this->assertDatabaseHas('ai_usage_events', [
            'tenant_id' => $tenant->id,
            'provider' => 'groq',
            'model' => 'test-model',
            'outcome' => 'succeeded',
            'http_status' => 200,
            'prompt_tokens' => 80,
            'completion_tokens' => 20,
        ]);

        $columns = \Illuminate\Support\Facades\Schema::getColumnListing('ai_usage_events');
        $this->assertNotContains('prompt', $columns);
        $this->assertNotContains('completion', $columns);
        $this->assertNotContains('customer_message', $columns);
        $this->assertDatabaseHas('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => now()->toDateString(),
            'requests' => 1,
            'tokens' => 100,
        ]);
    }

    public function test_rate_limited_provider_attempt_is_metered_and_cooldown_attempts_are_counted(): void
    {
        $tenant = $this->tenant('ai-meter-rate-limit');
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response(['error' => ['message' => 'private provider body']], 429),
        ]);

        TenantContext::runForTenant($tenant->id, function (): void {
            foreach ([1, 2] as $attempt) {
                try {
                    app(GroqProvider::class)->generate([
                        ['role' => 'user', 'content' => 'private question '.$attempt],
                    ]);
                    $this->fail('The rate-limited provider must not return a completion.');
                } catch (AiProviderException $exception) {
                    $this->assertTrue($exception->retryable);
                }
            }
        });

        $this->assertDatabaseHas('ai_usage_events', [
            'tenant_id' => $tenant->id,
            'outcome' => 'rate_limited',
            'http_status' => 429,
        ]);
        $this->assertDatabaseHas('ai_usage_events', [
            'tenant_id' => $tenant->id,
            'outcome' => 'rate_limited_cooldown',
        ]);
        $this->assertDatabaseHas('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'requests' => 1,
            'tokens' => 0,
        ]);
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('ai_usage_events')->where('tenant_id', $tenant->id)->count());
        Http::assertSentCount(1);
    }

    public function test_usage_events_are_isolated_between_tenants(): void
    {
        config(['services.groq.daily_request_limit' => 1]);
        $tenantA = $this->tenant('ai-meter-tenant-a');
        $tenantB = $this->tenant('ai-meter-tenant-b');
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Answer']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ]),
        ]);

        foreach ([$tenantA, $tenantB] as $tenant) {
            TenantContext::runForTenant($tenant->id, fn () => app(GroqProvider::class)->generate([
                ['role' => 'user', 'content' => 'hello'],
            ]));
        }

        $this->assertDatabaseCount('ai_usage_events', 2);
        $this->assertDatabaseHas('ai_usage_events', ['tenant_id' => $tenantA->id, 'prompt_tokens' => 10]);
        $this->assertDatabaseHas('ai_usage_events', ['tenant_id' => $tenantB->id, 'prompt_tokens' => 10]);
        $this->assertDatabaseHas('ai_usage_daily', ['tenant_id' => $tenantA->id, 'requests' => 1, 'tokens' => 15]);
        $this->assertDatabaseHas('ai_usage_daily', ['tenant_id' => $tenantB->id, 'requests' => 1, 'tokens' => 15]);
    }

    public function test_configured_daily_quota_blocks_provider_calls_after_the_tenant_limit(): void
    {
        config(['services.groq.daily_request_limit' => 2]);
        $tenant = $this->tenant('ai-meter-quota');
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Approved answer']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ]),
        ]);

        TenantContext::runForTenant($tenant->id, function (): void {
            app(GroqProvider::class)->generate([['role' => 'user', 'content' => 'first']]);
            app(GroqProvider::class)->generate([['role' => 'user', 'content' => 'second']]);

            try {
                app(GroqProvider::class)->generate([['role' => 'user', 'content' => 'third']]);
                $this->fail('The third request must be blocked by the daily tenant quota.');
            } catch (AiProviderException $exception) {
                $this->assertFalse($exception->retryable);
                $this->assertStringContainsString('daily request limit', $exception->getMessage());
            }
        });

        $this->assertDatabaseHas('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => now()->toDateString(),
            'requests' => 2,
            'tokens' => 30,
        ]);
        $this->assertDatabaseHas('ai_usage_events', [
            'tenant_id' => $tenant->id,
            'outcome' => 'quota_exceeded',
        ]);
        Http::assertSentCount(2);
    }

    public function test_daily_token_budget_blocks_requests_before_they_exceed_the_workspace_allowance(): void
    {
        config(['services.groq.daily_token_limit' => 120]);
        $tenant = $this->tenant('ai-meter-token-budget');
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Approved answer']]],
                'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 10],
            ]),
        ]);

        TenantContext::runForTenant($tenant->id, function (): void {
            app(GroqProvider::class)->generate([['role' => 'user', 'content' => 'short prompt']], ['max_tokens' => 50]);

            try {
                app(GroqProvider::class)->generate([['role' => 'user', 'content' => 'another prompt']], ['max_tokens' => 50]);
                $this->fail('The next request must be blocked by the daily token budget.');
            } catch (AiProviderException $exception) {
                $this->assertFalse($exception->retryable);
                $this->assertStringContainsString('token budget', $exception->getMessage());
            }
        });

        $this->assertDatabaseHas('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'requests' => 1,
            'tokens' => 90,
            'reserved_tokens' => 0,
        ]);
        $this->assertDatabaseHas('ai_usage_events', [
            'tenant_id' => $tenant->id,
            'outcome' => 'quota_exceeded',
        ]);
        Http::assertSentCount(1);
    }

    public function test_failed_provider_attempt_releases_its_token_reservation(): void
    {
        config(['services.groq.daily_token_limit' => 1000]);
        $tenant = $this->tenant('ai-meter-token-release');
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response(['error' => ['message' => 'provider failure']], 500),
        ]);

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(GroqProvider::class)->generate(
                [['role' => 'user', 'content' => 'retry later']],
                ['max_tokens' => 100],
            ));
            $this->fail('The provider error must be surfaced.');
        } catch (AiProviderException $exception) {
            $this->assertTrue($exception->retryable);
        }

        $usage = \Illuminate\Support\Facades\DB::table('ai_usage_daily')->where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($usage);
        $this->assertSame(0, (int) $usage->reserved_tokens);
        $this->assertSame(0, (int) $usage->tokens);
        $this->assertSame(1, (int) $usage->requests);
    }

    public function test_success_without_provider_usage_metadata_charges_the_reserved_estimate(): void
    {
        $tenant = $this->tenant('ai-meter-token-fallback');
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Approved answer']]],
            ]),
        ]);

        TenantContext::runForTenant($tenant->id, fn () => app(GroqProvider::class)->generate(
            [['role' => 'user', 'content' => 'small prompt']],
            ['max_tokens' => 40],
        ));

        $usage = \Illuminate\Support\Facades\DB::table('ai_usage_daily')->where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($usage);
        $this->assertSame(0, (int) $usage->reserved_tokens);
        $this->assertGreaterThan(40, (int) $usage->tokens);
    }

    public function test_provider_completion_after_midnight_finalizes_the_original_daily_reservation(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(23, 59, 30));
        $tenant = $this->tenant('ai-meter-midnight-boundary');
        $reservationDate = now()->toDateString();

        Http::fake(function () {
            $this->travel(2)->minutes();

            return Http::response([
                'choices' => [['message' => ['content' => 'Completed after midnight']]],
                'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 10],
            ]);
        });

        TenantContext::runForTenant($tenant->id, fn () => app(GroqProvider::class)->generate(
            [['role' => 'user', 'content' => 'crossing midnight']],
            ['max_tokens' => 40],
        ));

        $this->assertSame('2027-01-01', now()->toDateString());
        $this->assertDatabaseHas('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => $reservationDate,
            'requests' => 1,
            'tokens' => 40,
            'reserved_tokens' => 0,
        ]);
        $this->assertDatabaseMissing('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => now()->toDateString(),
        ]);
    }

    public function test_cancelled_subscription_without_paid_through_date_does_not_supply_ai_plan_limits(): void
    {
        $tenant = $this->tenant('ai-meter-cancelled-plan');
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Cancelled AI Plan',
            'slug' => 'cancelled-ai-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => [],
            'limits' => ['ai_requests_per_day' => 1],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'cancelled',
            'currency' => 'PKR',
            'unit_price' => 1000,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
            'plan_snapshot' => ['name' => 'Cancelled AI Plan', 'limits' => ['ai_requests_per_day' => 1]],
        ]);

        $reserved = TenantContext::runForTenant($tenant->id, function (): array {
            $quota = app(\App\Services\AI\AiUsageQuota::class);

            return [$quota->reserveRequest(10), $quota->reserveRequest(10)];
        });

        $this->assertSame([true, true], $reserved);
        $this->assertDatabaseHas('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => now()->toDateString(),
            'requests' => 2,
        ]);
    }

    public function test_quota_service_defaults_to_the_business_timezone_when_no_date_is_supplied(): void
    {
        $this->travelTo(\\Carbon\\Carbon::parse('2026-12-22 19:30:00 UTC'));
        $tenant = $this->tenant('ai-meter-service-local-date');
        $tenant->forceFill(['timezone' => 'Asia/Karachi'])->save();

        TenantContext::runForTenant($tenant->id, function (): void {
            $quota = app(\\App\\Services\\AI\\AiUsageQuota::class);
            $this->assertTrue($quota->reserveRequest(10));
            $quota->finalizeTokenReservation(10, 7);
        });

        $this->assertDatabaseHas('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => '2026-12-23',
            'requests' => 1,
            'tokens' => 7,
            'reserved_tokens' => 0,
        ]);
        $this->assertDatabaseMissing('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => '2026-12-22',
        ]);
    }

    public function test_daily_ai_quota_uses_the_business_timezone_date(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-22 19:30:00 UTC'));
        $tenant = $this->tenant('ai-meter-karachi-day-boundary');
        $tenant->forceFill(['timezone' => 'Asia/Karachi'])->save();

        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Local date answer']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ]),
        ]);

        TenantContext::runForTenant($tenant->id, fn () => app(GroqProvider::class)->generate([
            ['role' => 'user', 'content' => 'quota date boundary'],
        ]));

        $this->assertSame('2026-12-22', now()->toDateString());
        $this->assertDatabaseHas('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => '2026-12-23',
            'requests' => 1,
            'tokens' => 15,
        ]);
        $this->assertDatabaseMissing('ai_usage_daily', [
            'tenant_id' => $tenant->id,
            'usage_date' => '2026-12-22',
        ]);
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create([
            'name' => 'AI Usage Workspace',
            'slug' => $slug,
            'settings' => ['groq_api_key_encrypted' => Crypt::encryptString('test-groq-secret')],
        ]);
    }
}
