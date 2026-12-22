<?php

namespace Tests\Feature;

use App\Http\Middleware\RecordAuditEvent;
use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class AdminAuditEventTest extends TestCase
{
    use RefreshDatabase;

    public function test_mutation_audit_records_actor_tenant_subject_and_response_without_payload(): void
    {
        $tenant = Tenant::query()->create(['name' => 'Audit Workspace', 'slug' => 'audit-workspace']);
        $user = $this->user();
        $request = Request::create('/business/services/service-123', 'PUT', [
            'name' => 'Private service name',
            'access_token' => 'must-not-be-recorded',
        ]);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set(TenantContext::class, new TenantContext($tenant, 'business_admin'));

        $response = app(RecordAuditEvent::class)->handle($request, fn () => response('ok', 200));

        $this->assertSame(200, $response->getStatusCode());
        $event = AuditEvent::query()->firstOrFail();
        $this->assertSame($tenant->id, $event->tenant_id);
        $this->assertSame($user->id, $event->actor_user_id);
        $this->assertSame('PUT business/services/service-123', $event->event);
        $this->assertNull($event->subject_id);
        $this->assertSame(['method' => 'PUT', 'status_code' => 200], $event->metadata);
        $this->assertStringNotContainsString('must-not-be-recorded', json_encode($event->metadata));
    }

    public function test_read_only_requests_are_not_written_to_audit_log(): void
    {
        $request = Request::create('/platform', 'GET');

        app(RecordAuditEvent::class)->handle($request, fn () => response('ok', 200));

        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_privileged_platform_cross_tenant_reads_are_audited_without_payload_data(): void
    {
        $user = $this->user();
        $routeNames = [
            'platform.dashboard',
            'platform.internal-workspace.index',
            'platform.onboarding-packages.index',
            'platform.subscription-plans.index',
            'platform.billing.index',
            'platform.assisted-onboarding.index',
            'platform.support-access.index',
        ];

        foreach ($routeNames as $routeName) {
            $request = Request::create('/platform', 'GET');
            $request->setUserResolver(fn () => $user);
            $route = \Illuminate\Support\Facades\Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, 'Expected registered route '.$routeName);
            $route->bind($request);
            $request->setRouteResolver(fn () => $route);

            $response = app(RecordAuditEvent::class)->handle($request, fn () => response('sensitive platform data', 200));

            $this->assertSame(200, $response->getStatusCode());
            $event = AuditEvent::query()->where('event', $routeName)->firstOrFail();
            $this->assertNull($event->tenant_id, 'Platform-wide reads must remain platform-level audit events.');
            $this->assertSame($user->id, $event->actor_user_id);
            $this->assertSame(['method' => 'GET', 'status_code' => 200], $event->metadata);
            $this->assertStringNotContainsString('sensitive platform data', json_encode($event->toArray()));
        }
    }

    public function test_sensitive_export_reads_are_audited_without_recording_query_values(): void
    {
        $tenant = Tenant::query()->create(['name' => 'Export Audit Workspace', 'slug' => 'export-audit-workspace']);
        $user = $this->user();
        $request = Request::create('/business/data-export?format=csv', 'GET');
        $request->setUserResolver(fn () => $user);
        $route = \Illuminate\Support\Facades\Route::getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);
        $request->attributes->set(TenantContext::class, new TenantContext($tenant, 'business_admin'));
        app(RecordAuditEvent::class)->handle($request, fn () => response('stream', 200));
        $event = AuditEvent::query()->where('event', 'business.data-export')->firstOrFail();
        $this->assertSame($tenant->id, $event->tenant_id);
        $this->assertSame($user->id, $event->actor_user_id);
        $this->assertSame(['method' => 'GET', 'status_code' => 200], $event->metadata);
        $this->assertStringNotContainsString('csv', json_encode($event->metadata));
    }

    private function user(): User
    {
        return User::query()->create([
            'name' => 'Audit Admin',
            'email' => 'audit-admin@example.test',
            'password' => 'StrongPassword123',
        ]);
    }
}
