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
        $neonConnection = function (array $config, string $name) {
            $driver = $config['driver'] ?? null;

            // A connection named "pgsql" is PostgreSQL even when a test or
            // runtime override supplies a partial config without its driver.
            // Preserve explicit non-PostgreSQL aliases such as SQLite.
            if ($driver !== null && ! in_array($driver, ['pgsql', 'neon'], true)) {
                return $this->app['db.factory']->make($config, $name);
            }

            $config['driver'] = 'neon';
            $connector = new NeonPostgresConnector();

            return new NeonPostgresConnection(
                $connector->connect($config),
                $config['database'],
                $config['prefix'] ?? '',
                $config,
            );
        };

        // Register by driver for the configured "neon" driver and by
        // connection name for legacy/partial "pgsql" connection overrides.
        DB::extend('neon', $neonConnection);
        DB::extend('pgsql', $neonConnection);

        RateLimiter::for('tenant-admin-write', function (Request $request): Limit {
            $identity = $request->user()?->getAuthIdentifier() ?? $request->ip();
            $tenantId = $request->session()->get('current_tenant_id', 'no-tenant');
            $routeName = $request->route()?->getName() ?? $request->path();

            return Limit::perMinute(30)->by("tenant-admin-write:{$identity}:{$tenantId}:{$routeName}");
        });
    }
}
