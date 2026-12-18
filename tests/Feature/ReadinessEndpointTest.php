<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReadinessEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_readiness_endpoint_reports_database_and_database_queue_storage(): void
    {
        config(['queue.default' => 'database']);

        $this->getJson('/health/ready')
            ->assertOk()
            ->assertExactJson([
                'status' => 'ready',
                'checks' => [
                    'database' => true,
                    'migrations' => true,
                    'queue_storage' => true,
                ],
            ]);
    }

    public function test_readiness_reports_degraded_when_release_migrations_are_pending(): void
    {
        $migrationNames = array_keys(app('migrator')->getMigrationFiles([database_path('migrations')]));
        $latestMigration = end($migrationNames);

        DB::table('migrations')->where('migration', $latestMigration)->delete();

        $this->getJson('/health/ready')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'degraded',
                'checks' => [
                    'database' => true,
                    'migrations' => false,
                    'queue_storage' => true,
                ],
            ]);
    }

    public function test_readiness_reports_degraded_when_database_queue_table_is_incomplete(): void
    {
        config(['queue.default' => 'database']);
        Schema::dropIfExists('jobs');
        Schema::create('jobs', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
        });

        $this->getJson('/health/ready')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'degraded',
                'checks' => [
                    'database' => true,
                    'migrations' => true,
                    'queue_storage' => false,
                ],
            ]);
    }

    public function test_responses_include_baseline_browser_security_headers(): void
    {
        $this->getJson('/health/ready')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }

    public function test_hsts_is_only_sent_for_secure_production_requests(): void
    {
        config(['app.env' => 'production']);
        $middleware = new \App\Http\Middleware\SecurityHeaders();

        $secureRequest = \Mockery::mock(\Illuminate\Http\Request::class);
        $secureRequest->shouldReceive('isSecure')->once()->andReturn(true);
        $secureResponse = $middleware->handle($secureRequest, fn () => response('ok'));
        $this->assertSame('max-age=31536000', $secureResponse->headers->get('Strict-Transport-Security'));

        $httpRequest = \Mockery::mock(\Illuminate\Http\Request::class);
        $httpRequest->shouldReceive('isSecure')->once()->andReturn(false);
        $httpResponse = $middleware->handle($httpRequest, fn () => response('ok'));
        $this->assertNull($httpResponse->headers->get('Strict-Transport-Security'));
    }

    public function test_readiness_returns_degraded_without_exposing_database_exception_details(): void
    {
        DB::partialMock()->shouldReceive('connection')->once()->andThrow(new \RuntimeException('database credentials must stay private'));

        $this->getJson('/health/ready')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'degraded',
                'checks' => [
                    'database' => false,
                    'migrations' => false,
                    'queue_storage' => false,
                ],
            ]);
    }
}
