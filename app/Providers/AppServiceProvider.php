<?php

namespace App\Providers;

use App\Contracts\AiProviderInterface;
use App\Services\AI\GroqProvider;
use App\Database\Connectors\NeonPostgresConnector;
use App\Database\Connections\NeonPostgresConnection;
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
        $makeNeonConnection = function (array $config, string $name) {
            $config['driver'] = 'pgsql';
            $connector = new NeonPostgresConnector();

            return new NeonPostgresConnection(
                $connector->connect($config),
                $config['database'],
                $config['prefix'] ?? '',
                $config,
            );
        };

        DB::extend('neon', $makeNeonConnection);

        // Legacy tests/deployments may address the connection by the name
        // "pgsql" while supplying a partial config without a driver. Handle
        // that exact connection name without replacing Laravel's native
        // PostgreSQL driver for other named connections.
        DB::extend('pgsql', function (array $config, string $name) use ($makeNeonConnection) {
            if ($name !== 'pgsql' || (isset($config['driver']) && $config['driver'] !== 'pgsql')) {
                return $this->app['db.factory']->make($config, $name);
            }

            return $makeNeonConnection($config, $name);
        });

        RateLimiter::for('tenant-admin-write', function (Request $request): Limit {
            $identity = $request->user()?->getAuthIdentifier() ?? $request->ip();
            $tenantId = $request->session()->get('current_tenant_id', 'no-tenant');
            $routeName = $request->route()?->getName() ?? $request->path();

            return Limit::perMinute(30)->by("tenant-admin-write:{$identity}:{$tenantId}:{$routeName}");
        });
    }
}
