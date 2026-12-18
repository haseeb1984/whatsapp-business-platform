<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
class HealthEndpointTest extends TestCase
{
    public function test_framework_health_endpoint_is_available(): void {
        $this->get('/up')->assertOk();
    }
    public function test_api_health_endpoint_returns_json(): void {
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('status', 'ok');
    }

    public function test_readiness_fails_when_release_migrations_are_pending(): void
    {
        config(['queue.default' => 'sync']);

        Schema::create('migrations', function ($table): void {
            $table->id();
            $table->string('migration');
            $table->integer('batch');
        });

        $this->getJson('/health/ready')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.database', true)
            ->assertJsonPath('checks.migrations', false);
    }

    public function test_readiness_passes_when_database_queue_and_release_migrations_are_ready(): void
    {
        config(['queue.default' => 'sync']);

        Schema::create('migrations', function ($table): void {
            $table->id();
            $table->string('migration');
            $table->integer('batch');
        });

        $migrationNames = array_keys(app('migrator')->getMigrationFiles([database_path('migrations')]));
        $rows = array_map(
            fn (string $migration): array => ['migration' => $migration, 'batch' => 1],
            $migrationNames,
        );

        DB::table('migrations')->insert($rows);

        $this->getJson('/health/ready')
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('checks.database', true)
            ->assertJsonPath('checks.migrations', true)
            ->assertJsonPath('checks.queue_storage', true);
    }
}
