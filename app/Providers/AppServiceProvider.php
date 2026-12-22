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
        DB::extend('neon', function (array $config, string $name) {
            // Keep the internal connector selector separate from Laravel's
            // PostgreSQL dialect so schema and migration behavior stay native.
            $config['driver'] = 'pgsql';
            $connector = new NeonPostgresConnector();

            return new NeonPostgresConnection(
                $connector->connect($config),
                $config['database'],
                $config['prefix'] ?? '',
                $config,
            );
        });

        // The legacy pgsql connection uses the Neon connector only when an
        // endpoint fallback is explicitly configured. Otherwise Laravel's
        // native PostgreSQL factory remains in use.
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
