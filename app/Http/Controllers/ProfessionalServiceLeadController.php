<?php

namespace App\\Http\\Controllers;

use App\\Models\\AuditEvent;
use App\\Models\\ProfessionalServiceLead;
use App\\Support\\Tenancy\\TenantContext;
use Illuminate\\Http\\RedirectResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Validation\\Rule;
use Inertia\\Inertia;
use Inertia\\Response;

class ProfessionalServiceLeadController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'in:all,new,qualified,proposal_pending,converted,lost'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $tenant = app(TenantContext::class)->tenant();
        $leads = ProfessionalServiceLead::query()
            ->with(['customer', 'assignedUser', 'conversation', 'proposals' => fn ($query) => $query->orderByDesc('revision')])
            ->when(($filters['status'] ?? 'all') !== 'all', fn ($query) => $query->where('status', $filters['status']))
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($lead) use ($search): void {
                    $lead->where('title', 'like', '%'.$search.'%')
                        ->orWhere('service_interest', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', fn ($customer) => $customer
                            ->where('display_name', 'like', '%'.$search.'%')
                            ->orWhere('whatsapp_wa_id', 'like', '%'.$search.'%'));
                });
            })
            ->orderByDesc('updated_at')
            ->limit(100)
            ->get();

        return Inertia::render('Business/Leads/Index', [
            'leads' => $leads->map(fn (ProfessionalServiceLead $lead): array => [
                'id' => $lead->id,
                'title' => $lead->title,
                'service_interest' => $lead->service_interest,
                'scope_summary' => $lead->scope_summary,
                'budget' => $lead->budget_amount !== null ? $lead->budget_amount.' '.($lead->budget_currency ?? '') : null,
                'preferred_timeline' => $lead->preferred_timeline,
                'status' => $lead->status,
                'customer_name' => $lead->customer?->display_name,
                'whatsapp_wa_id' => $lead->customer?->whatsapp_wa_id,
                'assigned_user_id' => $lead->assigned_user_id,
                'assigned_user' => $lead->assignedUser?->name,
                'conversation_id' => $lead->conversation_id,
                'proposal_count' => $lead->proposals->count(),
                'latest_proposal_status' => $lead->proposals->first()?->status,
                'updated_at' => $lead->updated_at?->toIso8601String(),
            ])->all(),
            'team_members' => $tenant->users()
                ->wherePivot('status', 'active')
                ->wherePivotIn('role', ['business_admin', 'manager', 'staff'])
                ->orderBy('users.name')
                ->get(['users.id', 'users.name'])
                ->map(fn ($user): array => ['id' => $user->id, 'name' => $user->name])
                ->all(),
            'can_manage' => in_array(app(TenantContext::class)->role(), ['business_admin', 'manager'], true),
            'filters' => [
                'status' => $filters['status'] ?? 'all',
                'search' => $filters['search'] ?? '',
            ],
        ]);
    }

    public function assign(Request $request, string $leadId): RedirectResponse
    {
        $this->authorizeLeadManagement();
        $tenantId = app(TenantContext::class)->id();
        $validated = $request->validate([
            'assigned_user_id' => [
                'present',
                'nullable',
                'integer',
                Rule::exists('tenant_user', 'user_id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->whereIn('role', ['business_admin', 'manager', 'staff'])),
            ],
        ]);

        DB::transaction(function () use ($leadId, $validated, $tenantId, $request): void {
            $lead = ProfessionalServiceLead::query()->lockForUpdate()->findOrFail($leadId);
            $previous = $lead->assigned_user_id;
            $next = $validated['assigned_user_id'] ?? null;
            if ((string) $previous === (string) $next) {
                return;
            }

            $lead->forceFill(['assigned_user_id' => $next])->save();
            AuditEvent::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $request->user()->id,
                'event' => 'professional_service_lead.assigned',
                'subject_type' => ProfessionalServiceLead::class,
                'subject_id' => $lead->id,
                'metadata' => ['previous_assigned_user_id' => $previous, 'assigned_user_id' => $next],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Lead assignment updated.');
    }

    public function updateStatus(Request $request, string $leadId): RedirectResponse
    {
        $this->authorizeLeadManagement();
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(['qualified', 'lost'])],
        ]);
        $tenantId = app(TenantContext::class)->id();

        DB::transaction(function () use ($leadId, $validated, $tenantId, $request): void {
            $lead = ProfessionalServiceLead::query()->lockForUpdate()->findOrFail($leadId);
            $from = $lead->status;
            $to = $validated['status'];

            abort_unless(in_array($from, ['new', 'qualified'], true), 409, 'This lead can no longer be changed manually.');
            abort_unless($from !== $to, 409, 'The lead already has this status.');

            $lead->forceFill([
                'status' => $to,
                'qualified_at' => $to === 'qualified' ? ($lead->qualified_at ?? now()) : $lead->qualified_at,
                'closed_at' => $to === 'lost' ? now() : null,
            ])->save();

            AuditEvent::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $request->user()->id,
                'event' => 'professional_service_lead.status_changed',
                'subject_type' => ProfessionalServiceLead::class,
                'subject_id' => $lead->id,
                'metadata' => ['from' => $from, 'to' => $to],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Lead status updated.');
    }

    private function authorizeLeadManagement(): void
    {
        abort_unless(in_array(app(TenantContext::class)->role(), ['business_admin', 'manager'], true), 403);
    }
}
