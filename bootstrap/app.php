<?php
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\EnsurePlatformMfa;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureBusinessType;
use App\Http\Middleware\EnsureSubscriptionAccess;
use App\Http\Middleware\RecordAuditEvent;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\RequireTenantRole;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\EnforceSessionVersion;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Console\Scheduling\Schedule;
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('restaurant-reservations:reconcile-stale-processing')->everyMinute()->withoutOverlapping();
        $schedule->command('data-retention:apply')->dailyAt('03:10')->withoutOverlapping();
        $schedule->command('customer-deletions:process')->dailyAt('03:25')->withoutOverlapping();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [HandleInertiaRequests::class, EnforceSessionVersion::class]);
        $middleware->alias(['tenant' => ResolveTenant::class, 'tenant.role' => RequireTenantRole::class, 'platform.admin' => EnsurePlatformAdmin::class, 'business.type' => EnsureBusinessType::class, 'subscription.access' => EnsureSubscriptionAccess::class, 'audit' => RecordAuditEvent::class]);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, ResolveTenant::class);
        $middleware->prependToPriorityList(ResolveTenant::class, EnsurePlatformMfa::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
