<?php

namespace App\\Http\\Controllers;

use App\\Models\\ProfessionalServiceLead;
use Illuminate\\Http\\Request;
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
                'assigned_user' => $lead->assignedUser?->name,
                'conversation_id' => $lead->conversation_id,
                'proposal_count' => $lead->proposals->count(),
                'latest_proposal_status' => $lead->proposals->first()?->status,
                'updated_at' => $lead->updated_at?->toIso8601String(),
            ])->all(),
            'filters' => [
                'status' => $filters['status'] ?? 'all',
                'search' => $filters['search'] ?? '',
            ],
        ]);
    }
}
