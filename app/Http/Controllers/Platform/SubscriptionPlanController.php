<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\SubscriptionPlan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SubscriptionPlanController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Platform/SubscriptionPlans', [
            'plans' => SubscriptionPlan::query()->orderBy('sort_order')->orderBy('name')->get(),
            'featureCatalogue' => config('subscription_features.catalogue', []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $data['feature_entitlements'] ??= array_fill_keys(array_keys(config('subscription_features.catalogue', [])), false);
        $data['slug'] = \Illuminate\Support\Str::slug($data['name']);
        if (SubscriptionPlan::query()->where('slug', $data['slug'])->exists()) {
            return back()->withErrors(['name' => 'A plan with this name already exists.']);
        }
        $plan = DB::transaction(fn () => SubscriptionPlan::query()->create($data));
        $this->audit($request, 'platform.subscription_plan.created', $plan, ['name' => $plan->name]);
        return back()->with('success', 'Subscription plan created.');
    }

    public function update(Request $request, SubscriptionPlan $plan): RedirectResponse
    {
        $data = $this->validated($request);
        $data['feature_entitlements'] ??= $plan->feature_entitlements;
        $data['slug'] = \Illuminate\Support\Str::slug($data['name']);
        if (SubscriptionPlan::query()->where('slug', $data['slug'])->where('id', '<>', $plan->getKey())->exists()) {
            return back()->withErrors(['name' => 'A plan with this name already exists.']);
        }
        DB::transaction(function () use ($plan, $data): void {
            $locked = SubscriptionPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();
            $locked->update($data);
        });
        $this->audit($request, 'platform.subscription_plan.updated', $plan->fresh(), ['fields_changed' => array_keys($plan->getChanges())]);
        return back()->with('success', 'Plan updated. Existing invoices and subscription prices remain unchanged.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'monthly_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'yearly_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'features' => ['required', 'array', 'max:30'],
            'features.*' => ['required', 'string', 'max:180'],
            'feature_entitlements' => ['sometimes', 'array:workspace_configuration,whatsapp,shared_inbox,team_collaboration,ai_assistant,faq_management,services,appointments,staff_scheduling,google_calendar,email_notifications,restaurant_operations,commerce,professional_leads,business_analytics,data_governance,notifications'],
            'feature_entitlements.*' => ['required', 'boolean'],
            'limits' => ['required', 'array'],
            'limits.ai_requests_per_day' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'limits.ai_tokens_per_day' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000'],
            'limits.whatsapp_connections' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'limits.whatsapp_messages_per_month' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'limits.team_members' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'limits.appointments_per_month' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'is_active' => ['required', 'boolean'],
            'is_public' => ['required', 'boolean'],
            'is_contact_sales' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);
        $data['currency'] = strtoupper($data['currency']);
        if (! $data['is_contact_sales'] && $data['monthly_price'] === null && $data['yearly_price'] === null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['monthly_price' => 'Set at least one billing price or enable Contact Sales.']);
        }
        return $data;
    }

    private function audit(Request $request, string $event, SubscriptionPlan $plan, array $metadata): void
    {
        AuditEvent::query()->create([
            'tenant_id' => null, 'actor_user_id' => $request->user()?->getAuthIdentifier(),
            'event' => $event, 'subject_type' => 'subscription_plan', 'subject_id' => (string) $plan->getKey(),
            'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'metadata' => $metadata, 'created_at' => now(),
        ]);
    }
}
