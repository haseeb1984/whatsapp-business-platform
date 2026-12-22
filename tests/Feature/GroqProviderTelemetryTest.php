<?php

namespace Tests\Feature;

use App\Exceptions\AiProviderException;
use App\Services\AI\GroqProvider;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class GroqProviderTelemetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::query()->create([
            'name' => 'Groq Test Workspace',
            'slug' => 'groq-test-workspace',
            'settings' => ['groq_api_key_encrypted' => Crypt::encryptString('test-groq-secret')],
        ]);
        app()->instance(TenantContext::class, new TenantContext($tenant, 'business_admin'));

        config([
            'services.groq.model' => 'test-model',
            'services.groq.base_url' => 'https://api.groq.com/openai/v1',
            'services.groq.timeout' => 5,
            'services.groq.rate_limit_cooldown_seconds' => 60,
            'cache.default' => 'array',
        ]);
        Cache::flush();
    }

    public function test_model_is_auto_selected_from_the_tenant_available_production_models(): void
    {
        config(['services.groq.model' => null]);
        Http::fake([
            'api.groq.com/openai/v1/models' => Http::response([
                'data' => [
                    ['id' => 'minimaxai/minimax-m2.7', 'active' => true],
                    ['id' => 'qwen/qwen3.8-27b', 'active' => true],
                    ['id' => 'meta-llama/retired-model', 'active' => false],
                ],
            ]),
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Auto-selected answer']]],
                'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 8, 'total_tokens' => 28],
            ]),
        ]);

        $this->assertSame('Auto-selected answer', app(GroqProvider::class)->generate([
            ['role' => 'user', 'content' => 'Which model should be used?'],
        ]));

        Http::assertSent(fn (\Illuminate\Http\Client\Request $request): bool =>
            str_ends_with($request->url(), '/chat/completions')
            && $request['model'] === 'qwen/qwen3.8-27b'
        );
        Http::assertSentCount(2);
    }

    public function test_auto_selected_model_is_cached_per_tenant_and_groq_credential(): void
    {
        config(['services.groq.model' => null]);
        Http::fake([
            'api.groq.com/openai/v1/models' => Http::response([
                'data' => [['id' => 'qwen/qwen3.8-27b', 'active' => true]],
            ]),
            'api.groq.com/openai/v1/chat/completions' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => 'First']]], 'usage' => []])
                ->push(['choices' => [['message' => ['content' => 'Second']]], 'usage' => []]),
        ]);

        $provider = app(GroqProvider::class);
        $this->assertSame('First', $provider->generate([['role' => 'user', 'content' => 'one']]));
        $this->assertSame('Second', $provider->generate([['role' => 'user', 'content' => 'two']]));

        Http::assertSentCount(3);
        Http::assertSent(fn (\Illuminate\Http\Client\Request $request): bool =>
            str_ends_with($request->url(), '/models')
        );
    }

    public function test_auto_selection_fails_closed_when_no_supported_chat_model_is_available(): void
    {
        config(['services.groq.model' => null]);
        Http::fake([
            'api.groq.com/openai/v1/models' => Http::response([
                'data' => [
                    ['id' => 'whisper-large-v3', 'active' => true],
                    ['id' => 'qwen/qwen3.8-27b', 'active' => false],
                ],
            ]),
        ]);

        try {
            app(GroqProvider::class)->generate([['role' => 'user', 'content' => 'hello']]);
            $this->fail('Auto-selection must not choose an unsupported or inactive model.');
        } catch (AiProviderException $exception) {
            $this->assertFalse($exception->retryable);
            $this->assertStringContainsString('No supported chat model', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_success_logs_latency_and_token_counts_without_customer_content(): void
    {
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Approved answer']]],
                'usage' => [
                    'prompt_tokens' => 120,
                    'completion_tokens' => 24,
                    'total_tokens' => 144,
                ],
            ]),
        ]);
        Log::spy();

        $answer = app(GroqProvider::class)->generate([
            ['role' => 'user', 'content' => 'private customer question must not be logged'],
        ]);

        $this->assertSame('Approved answer', $answer);
        Log::shouldHaveReceived('info')->once()->with(
            'Groq completion completed.',
            Mockery::on(function (array $context): bool {
                return ($context['provider'] ?? null) === 'groq'
                    && ($context['model'] ?? null) === 'test-model'
                    && ($context['status'] ?? null) === 200
                    && is_int($context['duration_ms'] ?? null)
                    && ($context['prompt_tokens'] ?? null) === 120
                    && ($context['completion_tokens'] ?? null) === 24
                    && ($context['total_tokens'] ?? null) === 144
                    && ! array_key_exists('messages', $context)
                    && ! array_key_exists('prompt', $context)
                    && ! array_key_exists('response', $context)
                    && ! array_key_exists('content', $context);
            }),
        );
    }

    public function test_rate_limit_logs_only_status_and_retryability(): void
    {
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'error' => ['message' => 'provider diagnostic must not be logged'],
            ], 429),
        ]);
        Log::spy();

        try {
            app(GroqProvider::class)->generate([
                ['role' => 'user', 'content' => 'another private customer question'],
            ]);
            $this->fail('A rate-limited provider response must raise an exception.');
        } catch (AiProviderException $exception) {
            $this->assertTrue($exception->retryable);
        }

        Log::shouldHaveReceived('warning')->once()->with(
            'Groq request failed.',
            Mockery::on(function (array $context): bool {
                return ($context['provider'] ?? null) === 'groq'
                    && ($context['model'] ?? null) === 'test-model'
                    && ($context['status'] ?? null) === 429
                    && ($context['retryable'] ?? null) === true
                    && is_int($context['duration_ms'] ?? null)
                    && ! array_key_exists('messages', $context)
                    && ! array_key_exists('error', $context)
                    && ! array_key_exists('response', $context);
            }),
        );
    }
    public function test_retry_after_header_extends_groq_cooldown_beyond_the_configured_default(): void
    {
        $frozen = Carbon::parse('2026-11-25 12:00:00');
        Carbon::setTestNow($frozen);
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'error' => ['message' => 'provider rate limit'],
            ], 429, ['Retry-After' => '120']),
        ]);

        $provider = app(GroqProvider::class);
        try {
            try {
                $provider->generate([['role' => 'user', 'content' => 'private question']]);
                $this->fail('The first request must be rate limited.');
            } catch (AiProviderException $exception) {
                $this->assertTrue($exception->retryable);
            }

            Carbon::setTestNow($frozen->copy()->addSeconds(61));

            try {
                $provider->generate([['role' => 'user', 'content' => 'another private question']]);
                $this->fail('The provider Retry-After header must keep the cooldown active.');
            } catch (AiProviderException $exception) {
                $this->assertTrue($exception->retryable);
            }

            Http::assertSentCount(1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_http_date_retry_after_header_is_respected(): void
    {
        $frozen = Carbon::parse('2026-11-25 12:00:00 UTC');
        Carbon::setTestNow($frozen);
        $retryAt = $frozen->copy()->addSeconds(120)->toRfc7231String();
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'error' => ['message' => 'provider rate limit'],
            ], 429, ['Retry-After' => $retryAt]),
        ]);

        $provider = app(GroqProvider::class);
        try {
            try {
                $provider->generate([['role' => 'user', 'content' => 'private question']]);
                $this->fail('The first request must be rate limited.');
            } catch (AiProviderException $exception) {
                $this->assertTrue($exception->retryable);
            }

            Carbon::setTestNow($frozen->copy()->addSeconds(61));

            try {
                $provider->generate([['role' => 'user', 'content' => 'another private question']]);
                $this->fail('The HTTP-date Retry-After value must keep the cooldown active.');
            } catch (AiProviderException $exception) {
                $this->assertTrue($exception->retryable);
            }

            Http::assertSentCount(1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_rate_limit_cooldown_suppresses_repeated_groq_requests(): void
    {
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'error' => ['message' => 'provider rate limit'],
            ], 429),
        ]);

        $provider = app(GroqProvider::class);
        foreach ([1, 2] as $attempt) {
            try {
                $provider->generate([
                    ['role' => 'user', 'content' => 'customer question '.$attempt],
                ]);
                $this->fail('Groq must report a retryable rate-limit condition.');
            } catch (AiProviderException $exception) {
                $this->assertTrue($exception->retryable);
            }
        }

        Http::assertSentCount(1);
        $this->assertTrue(Cache::get('groq:rate_limit_cooldown:tenant:'.app(TenantContext::class)->id().':'.hash('sha256', 'test-groq-secret')));
    }

    public function test_rotating_tenant_groq_credentials_does_not_inherit_the_previous_key_cooldown(): void
    {
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'rate limited']], 429)
                ->push([
                    'choices' => [['message' => ['content' => 'New credential answer']]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
                ], 200),
        ]);

        $provider = app(GroqProvider::class);
        try {
            $provider->generate([['role' => 'user', 'content' => 'first credential request']]);
            $this->fail('The first credential should be rate limited.');
        } catch (AiProviderException $exception) {
            $this->assertTrue($exception->retryable);
        }

        $tenant = app(TenantContext::class)->tenant();
        $tenant->forceFill([
            'settings' => ['groq_api_key_encrypted' => Crypt::encryptString('rotated-groq-secret')],
        ])->save();

        $this->assertSame('New credential answer', $provider->generate([
            ['role' => 'user', 'content' => 'request using rotated credential'],
        ]));
        Http::assertSentCount(2);
    }

    public function test_one_tenants_rate_limit_cooldown_does_not_block_another_tenant(): void
    {
        Http::fake([
            'api.groq.com/openai/v1/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'rate limited']], 429)
                ->push([
                    'choices' => [['message' => ['content' => 'Tenant B answer']]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
                ], 200),
        ]);

        $provider = app(GroqProvider::class);
        try {
            $provider->generate([['role' => 'user', 'content' => 'tenant A question']]);
            $this->fail('Tenant A should be rate limited.');
        } catch (AiProviderException $exception) {
            $this->assertTrue($exception->retryable);
        }

        $tenantB = Tenant::query()->create([
            'name' => 'Second Groq Workspace',
            'slug' => 'second-groq-workspace',
            'settings' => ['groq_api_key_encrypted' => Crypt::encryptString('tenant-b-groq-secret')],
        ]);
        app()->instance(TenantContext::class, new TenantContext($tenantB, 'business_admin'));

        $this->assertSame('Tenant B answer', $provider->generate([
            ['role' => 'user', 'content' => 'tenant B question'],
        ]));
        Http::assertSentCount(2);
    }

}
