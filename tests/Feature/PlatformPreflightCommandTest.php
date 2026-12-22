<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlatformPreflightCommandTest extends TestCase
{
    public function test_strict_preflight_passes_when_production_runtime_configuration_is_complete(): void
    {
        $this->prepareMigrationReadinessDatabase();

        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:preflight-test-key',
            'app.url' => 'https://platform.example.test',
            'database.default' => 'pgsql',
            'database.connections.pgsql.sslmode' => 'require',
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => true,
            'queue.connections.database.retry_after' => 90,
            'queue.failed.driver' => 'database-uuids',
            'session.driver' => 'file',
            'cache.default' => 'file',
            'session.secure' => true,
            'services.meta.graph_api_version' => 'v24.0',
            'services.meta.app_id' => 'meta-app-id',
            'services.meta.app_secret' => 'meta-app-secret',
            'services.meta.webhook_verify_token' => 'meta-webhook-token',
            'services.meta.embedded_signup_config_id' => 'meta-embedded-signup-config',
            'services.meta.embedded_signup_token_lifetime_days' => 60,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.from.address' => 'no-reply@example.test',
            'services.groq.base_url' => 'https://api.groq.com/openai/v1',
            'services.google.client_id' => 'google-client-id',
            'services.google.client_secret' => 'google-client-secret',
            'services.google.redirect_uri' => 'https://platform.example.test/google/callback',
        ]);

        $exitCode = Artisan::call('platform:preflight', ['--strict' => true]);
        $this->assertSame(0, $exitCode, Artisan::output());
    }

    public function test_strict_preflight_fails_and_lists_pending_release_migrations(): void
    {
        $this->prepareMigrationReadinessDatabase();

        $pendingMigration = '2026_12_18_030000_add_conversation_labels';
        DB::connection('pgsql')->table('migrations')->where('migration', $pendingMigration)->delete();

        $this->artisan('platform:preflight', ['--strict' => true])
            ->expectsOutputToContain($pendingMigration)
            ->expectsOutputToContain('No schema changes were applied')
            ->assertExitCode(1);
    }

    public function test_strict_preflight_fails_when_production_integrations_are_missing(): void
    {
        $this->prepareMigrationReadinessDatabase();

        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:preflight-test-key',
            'app.url' => 'https://platform.example.test',
            'database.default' => 'pgsql',
            'database.connections.pgsql.sslmode' => 'require',
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => true,
            'session.secure' => true,
            'services.meta.graph_api_version' => 'v24.0',
            'services.groq.base_url' => 'https://api.groq.com/openai/v1',
            'services.google.client_id' => null,
            'services.google.client_secret' => null,
            'services.google.redirect_uri' => null,
        ]);

        $this->artisan('platform:preflight', ['--strict' => true])->assertExitCode(1);
    }

    private function prepareMigrationReadinessDatabase(): void
    {
        $sqliteConnection = config('database.connections.sqlite');
        $sqliteConnection['database'] = ':memory:';
        config(['database.connections.pgsql' => $sqliteConnection]);
        DB::purge('pgsql');

        Schema::connection('pgsql')->create('migrations', function ($table): void {
            $table->id();
            $table->string('migration');
            $table->integer('batch');
        });

        $migrationNames = array_keys(app('migrator')->getMigrationFiles([database_path('migrations')]));
        $rows = array_map(
            fn (string $migration): array => ['migration' => $migration, 'batch' => 1],
            $migrationNames,
        );

        if ($rows !== []) {
            DB::connection('pgsql')->table('migrations')->insert($rows);
        }
    }
}
