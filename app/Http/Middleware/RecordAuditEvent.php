<?php

namespace App\Http\Middleware;

use App\Models\AuditEvent;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RecordAuditEvent
{
    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();
        $sensitiveReadRoutes = [
            'business.data-export',
            'business.data-governance.index',
            'conversations.show',
            'platform.dashboard',
            'platform.internal-workspace.index',
            'platform.onboarding-packages.index',
            'platform.subscription-plans.index',
            'platform.billing.index',
            'platform.billing.payments.receipt',
            'platform.assisted-onboarding.index',
            'platform.support-access.index',
            'platform.support-access.diagnostics',
            'platform.tenants.export',
        ];
        $isMutation = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || $routeName === 'business.calendar.callback';
        $isSensitiveRead = $request->isMethod('GET') && in_array($routeName, $sensitiveReadRoutes, true);
        if (! $isMutation && ! $isSensitiveRead) {
            return $next($request);
        }

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->record($request, 500);
            throw $exception;
        }

        $recorded = $this->record($request, $response->getStatusCode());
        if (! $recorded && $isSensitiveRead) {
            abort(503, 'The security audit record could not be written. Retry this sensitive read later.');
        }

        return $response;
    }

    private function record(Request $request, int $statusCode): bool
    {
        try {
            $route = $request->route();
            $parameters = $route?->parameters() ?? [];
            $subjectType = null;
            $subjectId = null;

            foreach ($parameters as $key => $value) {
                if (is_object($value) && method_exists($value, 'getKey')) {
                    $subjectType = (string) $key;
                    $subjectId = (string) $value->getKey();
                    break;
                }
                if (is_string($value) || is_int($value)) {
                    $subjectType = (string) $key;
                    $subjectId = (string) $value;
                    break;
                }
            }

            $tenantContext = $request->attributes->get(TenantContext::class);
            AuditEvent::query()->create([
                'tenant_id' => $tenantContext instanceof TenantContext ? $tenantContext->id() : null,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => $route?->getName() ?: $request->method().' '.$request->path(),
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => [
                    'method' => $request->method(),
                    'status_code' => $statusCode,
                ],
                'created_at' => now(),
            ]);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Admin audit event could not be recorded.', [
                'route' => $request->route()?->getName(),
                'exception' => $exception::class,
            ]);

            return false;
        }
    }
}
