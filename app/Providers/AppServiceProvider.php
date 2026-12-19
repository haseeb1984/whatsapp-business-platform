<?php

namespace App\Providers;

use App\Contracts\AiProviderInterface;
use App\Services\AI\GroqProvider;
use App\Database\Connectors\NeonPostgresConnector;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AiProviderInterface::class, GroqProvider::class);
    }

    public function boot(): void
    {
        DB::extend('pgsql', function (array $config, string $name) {
            // Preserve tests and explicit aliases that intentionally map a
            // connection named "pgsql" to another driver (for example SQLite).
            if (($config['driver'] ?? null) !== 'pgsql') {
                return $this->app['db.factory']->make($config, $name);
            }

            $connector = new NeonPostgresConnector();

            return new PostgresConnection(
                $connector->connect($config),
                $config['database'],
                $config['prefix'] ?? '',
                $config,
            );
        });

        RateLimiter::for('tenant-admin-write', function (Request $request): Limit {
            $identity = $request->user()?->getAuthIdentifier() ?? $request->ip();
            $tenantId = $request->session()->get('current_tenant_id', 'no-tenant');
            $routeName = $request->route()?->getName() ?? $request->path();

            return Limit::perMinute(30)->by("tenant-admin-write:{$identity}:{$tenantId}:{$routeName}");
        });
    }
}
