<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBusinessType
{
    public function handle(Request $request, Closure $next, string ...$allowedTypes): Response
    {
        $businessType = app(TenantContext::class)->tenant()->business_type;
        abort_unless(in_array($businessType, $allowedTypes, true), 404);

        return $next($request);
    }
}
