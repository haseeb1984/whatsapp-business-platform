<?php

namespace App\Http\Controllers;

use App\Enums\MessageActor;
use App\Models\AuditEvent;
use App\Models\ProfessionalServiceLead;
use App\Models\ProfessionalServiceProposal;
use App\Models\WhatsAppTemplate;
use App\Models\Message;
use App\Services\Messaging\WhatsAppMessageService;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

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

        $conversationIds = $leads->pluck('conversation_id')->filter()->unique()->values()->all();
        $latestInboundByConversation = Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('direction', 'inbound')
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')
            ->orderByDesc('id')
            ->get()
            ->groupBy('conversation_id')
            ->map(fn ($messages) => $messages->first());

        $proposalIds = $leads->flatMap(fn (ProfessionalServiceLead $lead) => $lead->proposals->pluck('id'))->all();
        $deliveryStatuses = AuditEvent::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('event', [
                'professional_service_proposal.delivery_status_changed',
                'professional_service_proposal.delivery_reconciled',
            ])
            ->whereIn('subject_id', $proposalIds)
            ->orderByDesc('created_at')
            ->get()
            ->unique('subject_id')
            ->mapWithKeys(fn (AuditEvent $event): array => [
                $event->subject_id => $event->event === 'professional_service_proposal.delivery_reconciled'
                    ? (($event->metadata['outcome'] ?? null) === 'sent' ? 'confirmed sent' : 'confirmed not sent')
                    : ($event->metadata['delivery_status'] ?? null),
            ]);

        $approvedTemplates = WhatsAppTemplate::query()
            ->where('status', 'APPROVED')
            ->whereHas('connection', fn ($query) => $query->where('status', 'active'))
            ->orderBy('name')
            ->get(['id', 'name', 'language', 'components'])
            ->map(fn (WhatsAppTemplate $template): array => [
                'id' => $template->id,
                'name' => $template->name,
                'language' => $template->language,
                'components' => $template->components,
            ])->all();

        return Inertia::render('Business/Leads/Index', [
            'approved_templates' => $approvedTemplates,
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
                'service_window_open' => (($latestInboundByConversation[$lead->conversation_id] ?? null)?->sent_at
                    ?? ($latestInboundByConversation[$lead->conversation_id] ?? null)?->created_at)?->gte(now()->subHours(24)) ?? false,
                'proposal_count' => $lead->proposals->count(),
                'latest_proposal_status' => $lead->proposals->first()?->status,
                'proposals' => $lead->proposals->map(fn ($proposal): array => [
                    'id' => $proposal->id,
                    'revision' => $proposal->revision,
                    'title' => $proposal->title,
                    'scope_summary' => $proposal->scope_summary,
                    'line_items' => $proposal->line_items,
                    'subtotal_amount' => $proposal->subtotal_amount,
                    'tax_amount' => $proposal->tax_amount,
                    'total_amount' => $proposal->total_amount,
                    'currency' => $proposal->currency,
                    'status' => $proposal->status,
                    'delivery_status' => $deliveryStatuses[$proposal->id] ?? null,
                    'valid_until' => $proposal->valid_until?->toDateString(),
                ])->values()->all(),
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

    public function createProposal(Request $request, string $leadId, ProposalWorkflowService $workflow): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'scope_summary' => ['required', 'string', 'max:10000'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'line_items' => ['required', 'array', 'min:1', 'max:50'],
            'line_items.*.description' => ['required', 'string', 'max:500'],
            'line_items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'line_items.*.unit_amount' => ['required', 'numeric', 'min:0', 'regex:/^\\d+(?:\\.\\d{1,2})?$/'],
            'tax_amount' => ['nullable', 'numeric', 'min:0', 'regex:/^\\d+(?:\\.\\d{1,2})?$/'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
        ]);

        $lead = ProfessionalServiceLead::query()->findOrFail($leadId);
        $proposal = $workflow->createDraft($lead, (int) $request->user()->id, $validated);
        AuditEvent::query()->create([
            'tenant_id' => app(TenantContext::class)->id(),
            'actor_user_id' => $request->user()->id,
            'event' => 'professional_service_proposal.drafted',
            'subject_type' => ProfessionalServiceProposal::class,
            'subject_id' => $proposal->id,
            'metadata' => ['lead_id' => $lead->id, 'revision' => $proposal->revision],
            'created_at' => now(),
        ]);

        return back()->with('success', 'Proposal draft created. It must be approved before sending.');
    }

    public function approveProposal(Request $request, string $proposalId, ProposalWorkflowService $workflow): RedirectResponse
    {
        $this->authorizeLeadManagement();
        $proposal = ProfessionalServiceProposal::query()->findOrFail($proposalId);
        $approved = $workflow->approve($proposal, (int) $request->user()->id);
        AuditEvent::query()->create([
            'tenant_id' => app(TenantContext::class)->id(),
            'actor_user_id' => $request->user()->id,
            'event' => 'professional_service_proposal.approved',
            'subject_type' => ProfessionalServiceProposal::class,
            'subject_id' => $approved->id,
            'metadata' => ['lead_id' => $approved->lead_id, 'revision' => $approved->revision],
            'created_at' => now(),
        ]);

        return back()->with('success', 'Proposal approved.');
    }

    public function sendProposal(
        Request $request,
        string $proposalId,
        ProposalWorkflowService $workflow,
        WhatsAppMessageService $messenger,
    ): RedirectResponse {
        $this->authorizeLeadManagement();
        $tenantId = app(TenantContext::class)->id();
        $validated = $request->validate([
            'template_id' => ['nullable', 'uuid'],
            'template_parameters' => ['nullable', 'array', 'max:20'],
            'template_parameters.*' => ['required', 'string', 'max:1024'],
        ]);

        DB::transaction(function () use ($proposalId, $workflow, $messenger, $request, $tenantId, $validated): void {
            $proposal = ProfessionalServiceProposal::query()->lockForUpdate()->findOrFail($proposalId);
            abort_unless($proposal->status === 'approved', 409, 'Only an approved proposal can be sent.');
            $lead = $proposal->lead()->lockForUpdate()->firstOrFail();
            $conversation = $lead->conversation()->firstOrFail();

            $lines = collect($proposal->line_items)->map(
                fn (array $item): string => '- '.$item['description'].' × '.$item['quantity'].': '.$item['line_total'].' '.$proposal->currency,
            )->implode("\n");
            $body = implode("\n", array_filter([
                'Project proposal: '.$proposal->title.' (Revision '.$proposal->revision.')',
                '',
                'Scope:',
                $proposal->scope_summary,
                '',
                'Pricing:',
                $lines,
                'Subtotal: '.$proposal->subtotal_amount.' '.$proposal->currency,
                'Tax: '.$proposal->tax_amount.' '.$proposal->currency,
                'Total: '.$proposal->total_amount.' '.$proposal->currency,
                $proposal->valid_until ? 'Valid until: '.$proposal->valid_until->toDateString() : null,
                '',
                'Please reply with “I accept this proposal” or “I decline this proposal”. Our team will record your decision.',
            ]));

            $latestInbound = \App\Models\Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'inbound')
                ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                ->first();
            $lastInboundAt = $latestInbound?->sent_at ?? $latestInbound?->created_at;
            $serviceWindowOpen = $lastInboundAt !== null && $lastInboundAt->gte(now()->subHours(24));

            if ($validated['template_id'] ?? null) {
                $template = WhatsAppTemplate::query()
                    ->whereKey($validated['template_id'])
                    ->where('status', 'APPROVED')
                    ->whereHas('connection', fn ($query) => $query->where('status', 'active'))
                    ->firstOrFail();
                $outbound = $messenger->sendTemplate($conversation, $template, $validated['template_parameters'] ?? [], null, MessageActor::Staff);
            } else {
                abort_unless($serviceWindowOpen, 422, 'The 24-hour WhatsApp service window is closed. Select an approved template and provide its required parameters.');
                abort_if(mb_strlen($body) > 4096, 422, 'This proposal is too long for a WhatsApp text message. Shorten its scope or line items.');
                $outbound = $messenger->sendText($conversation, $body, MessageActor::Staff);
            }
            $outbound->forceFill(['metadata' => array_merge($outbound->metadata ?? [], [
                'professional_service_proposal_id' => $proposal->id,
            ])])->save();
            $queued = $workflow->markQueued($proposal);

            AuditEvent::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $request->user()->id,
                'event' => 'professional_service_proposal.queued',
                'subject_type' => ProfessionalServiceProposal::class,
                'subject_id' => $queued->id,
                'metadata' => [
                    'lead_id' => $queued->lead_id,
                    'revision' => $queued->revision,
                    'outbound_message_id' => $outbound->id,
                ],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Proposal queued for WhatsApp delivery. It will be marked sent only after Meta accepts it.');
    }

    public function reconcileProposalDelivery(Request $request, string $proposalId, ProposalWorkflowService $workflow): RedirectResponse
    {
        $this->authorizeLeadManagement();
        $validated = $request->validate(['outcome' => ['required', 'in:sent,not_sent']]);
        $tenantId = app(TenantContext::class)->id();

        DB::transaction(function () use ($proposalId, $workflow, $request, $validated, $tenantId): void {
            $proposal = ProfessionalServiceProposal::query()->lockForUpdate()->findOrFail($proposalId);
            abort_unless($proposal->status === 'delivery_unknown', 409, 'Only a proposal with an unknown delivery outcome can be reconciled.');

            $resolved = $validated['outcome'] === 'sent'
                ? $workflow->markSent($proposal)
                : $workflow->markDeliveryFailed($proposal, false);

            AuditEvent::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $request->user()->id,
                'event' => 'professional_service_proposal.delivery_reconciled',
                'subject_type' => ProfessionalServiceProposal::class,
                'subject_id' => $resolved->id,
                'metadata' => [
                    'lead_id' => $resolved->lead_id,
                    'revision' => $resolved->revision,
                    'outcome' => $validated['outcome'],
                ],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Proposal delivery outcome reconciled.');
    }

    private function authorizeLeadManagement(): void
    {
        abort_unless(in_array(app(TenantContext::class)->role(), ['business_admin', 'manager'], true), 403);
    }
}
