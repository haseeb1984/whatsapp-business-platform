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
            $driver = $config['driver'] ?? null;

            // Tests and legacy aliases may intentionally map a connection
            // named "pgsql" to SQLite. Keep those on Laravel's normal factory.
            if ($driver !== null && ! in_array($driver, ['pgsql', 'neon'], true)) {
                return $this->app['db.factory']->make($config, $name);
            }

            $config['driver'] = 'pgsql';
            $connector = new NeonPostgresConnector();

            return new NeonPostgresConnection(
                $connector->connect($config),
                $config['database'],
                $config['prefix'] ?? '',
                $config,
            );
        };

        // Keep DB_CONNECTION=pgsql compatible while allowing an explicit
        // DB_CONNECTION=neon alias for new deployments.
        DB::extend('pgsql', $makeNeonConnection);
        DB::extend('neon', $makeNeonConnection);

        // Preserve the native pgsql connection unless an endpoint fallback
        // was explicitly configured. This also normalizes partial legacy
        // pgsql configs before Laravel's connection factory reads the driver.
        DB::extend('pgsql', function (array $config, string $name) {
            if (! isset($config['driver'])) {
                $config['driver'] = 'pgsql';
            }

            if ($config['driver'] !== 'pgsql' || empty($config['neon_endpoint'])) {
                return $this->app['db.factory']->make($config, $name);
            }

            $connector = new NeonPostgresConnector();

            return new NeonPostgresConnection(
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
