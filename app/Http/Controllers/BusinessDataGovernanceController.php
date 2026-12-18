<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\CustomerDeletionRequest;
use App\Models\DataRetentionHold;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BusinessDataGovernanceController extends Controller
{
    private const RECORD_TABLES = [
        'customer' => 'customers', 'conversation' => 'conversations', 'message' => 'messages',
        'order' => 'orders', 'invoice' => 'billing_invoices', 'appointment' => 'appointments',
        'audit_event' => 'audit_events', 'restaurant_reservation' => 'restaurant_reservations',
        'professional_service_lead' => 'professional_service_leads', 'professional_service_proposal' => 'professional_service_proposals',
    ];

    public function index(): Response
    {
        $holds = DataRetentionHold::query()->latest()->limit(100)->get()->map(fn (DataRetentionHold $hold): array => [
            'id' => $hold->id, 'record_type' => $hold->record_type, 'record_id' => $hold->record_id,
            'reason' => $hold->reason, 'placed_at' => $hold->created_at?->toIso8601String(),
            'expires_at' => $hold->expires_at?->toIso8601String(), 'released_at' => $hold->released_at?->toIso8601String(),
            'active' => $hold->released_at === null && ($hold->expires_at === null || $hold->expires_at->isFuture()),
        ])->all();

        $deletionRequests = CustomerDeletionRequest::query()->latest()->limit(50)->get()->map(fn (CustomerDeletionRequest $deletion): array => [
            'id' => $deletion->id, 'customer_id' => $deletion->customer_id, 'reason' => $deletion->reason,
            'status' => $deletion->status, 'requested_at' => $deletion->requested_at?->toIso8601String(),
            'scheduled_for' => $deletion->scheduled_for?->toIso8601String(), 'completed_at' => $deletion->completed_at?->toIso8601String(),
        ])->all();

        return Inertia::render('Business/DataGovernance/Index', [
            'holds' => $holds, 'recordTypes' => array_keys(self::RECORD_TABLES), 'deletionRequests' => $deletionRequests,
        ]);
    }

    public function storeHold(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'record_type' => ['required', Rule::in(array_keys(self::RECORD_TABLES))],
            'record_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $tenantId = app(TenantContext::class)->id();
        $table = self::RECORD_TABLES[$validated['record_type']];

        DB::transaction(function () use ($validated, $tenantId, $request, $table): void {
            // Read the parent relation first, then acquire locks in the same customer-first order as retention/deletion workers.
            $record = DB::table($table)
                ->where('tenant_id', $tenantId)
                ->where('id', $validated['record_id'])
                ->first();

            if (! $record) {
                throw ValidationException::withMessages(['record_id' => 'The selected record was not found in this workspace.']);
            }

            $customerId = match ($validated['record_type']) {
                'customer' => $record->id,
                'conversation' => $record->customer_id,
                'message' => DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $record->conversation_id)->value('customer_id'),
                'order', 'appointment', 'restaurant_reservation', 'professional_service_lead' => $record->customer_id,
                'professional_service_proposal' => DB::table('professional_service_leads')->where('tenant_id', $tenantId)->where('id', $record->lead_id)->value('customer_id'),
                default => null,
            };

            if ($customerId !== null) {
                $customer = DB::table('customers')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $customerId)
                    ->lockForUpdate()
                    ->first();

                if (! $customer || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')) {
                    throw ValidationException::withMessages(['record_id' => 'A legal hold cannot be added to customer data that has already been anonymized.']);
                }
            }

            $lockedRecord = DB::table($table)
                ->where('tenant_id', $tenantId)
                ->where('id', $validated['record_id'])
                ->lockForUpdate()
                ->first();

            if (! $lockedRecord) {
                throw ValidationException::withMessages(['record_id' => 'The selected record is no longer available in this workspace.']);
            }

            $lockedCustomerId = match ($validated['record_type']) {
                'customer' => $lockedRecord->id,
                'conversation' => $lockedRecord->customer_id,
                'message' => DB::table('conversations')->where('tenant_id', $tenantId)->where('id', $lockedRecord->conversation_id)->value('customer_id'),
                'order', 'appointment', 'restaurant_reservation', 'professional_service_lead' => $lockedRecord->customer_id,
                'professional_service_proposal' => DB::table('professional_service_leads')->where('tenant_id', $tenantId)->where('id', $lockedRecord->lead_id)->value('customer_id'),
                default => null,
            };

            if ($lockedCustomerId !== $customerId) {
                throw ValidationException::withMessages(['record_id' => 'The selected record changed while the legal hold was being placed. Please retry.']);
            }

            if ($validated['record_type'] === 'message' && $lockedRecord->body === null && $lockedRecord->metadata === null) {
                throw ValidationException::withMessages(['record_id' => 'This message has already been redacted and cannot be restored by a legal hold.']);
            }

            $hold = DataRetentionHold::query()->create([
                'record_type' => $validated['record_type'], 'record_id' => $validated['record_id'],
                'reason' => trim($validated['reason']), 'placed_by_user_id' => $request->user()->id,
                'expires_at' => $validated['expires_at'] ?? null,
            ]);
            AuditEvent::query()->create([
                'tenant_id' => $tenantId, 'actor_user_id' => $request->user()->id,
                'event' => 'data_retention.hold_placed', 'subject_type' => DataRetentionHold::class,
                'subject_id' => $hold->id, 'metadata' => ['record_type' => $hold->record_type, 'record_id' => $hold->record_id],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Legal hold placed.');
    }

    public function releaseHold(Request $request, string $holdId): RedirectResponse
    {
        $released = DB::transaction(function () use ($holdId, $request): bool {
            $hold = DataRetentionHold::query()->whereKey($holdId)->lockForUpdate()->firstOrFail();
            if ($hold->released_at !== null) {
                return false;
            }

            $hold->forceFill(['released_at' => now(), 'released_by_user_id' => $request->user()->id])->save();
            AuditEvent::query()->create([
                'tenant_id' => $hold->tenant_id, 'actor_user_id' => $request->user()->id,
                'event' => 'data_retention.hold_released', 'subject_type' => DataRetentionHold::class,
                'subject_id' => $hold->id, 'metadata' => ['record_type' => $hold->record_type, 'record_id' => $hold->record_id],
                'created_at' => now(),
            ]);

            return true;
        });

        return back()->with('success', $released ? 'Legal hold released.' : 'Legal hold was already released.');
    }

    public function storeDeletionRequest(Request $request): RedirectResponse
    {
        $validated = $request->validate(['customer_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $tenantId = app(TenantContext::class)->id();

        DB::transaction(function () use ($validated, $tenantId, $request): void {
            $customer = DB::table('customers')->where('tenant_id', $tenantId)->where('id', $validated['customer_id'])->lockForUpdate()->first();
            if (! $customer || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')) {
                throw ValidationException::withMessages(['customer_id' => 'The customer was not found or has already been anonymized.']);
            }
            $exists = DB::table('customer_deletion_requests')->where('tenant_id', $tenantId)->where('customer_id', $customer->id)->whereIn('status', ['scheduled', 'on_hold'])->exists();
            if ($exists) throw ValidationException::withMessages(['customer_id' => 'An active deletion request already exists for this customer.']);

            $deletion = CustomerDeletionRequest::query()->create([
                'customer_id' => $customer->id, 'requested_by_user_id' => $request->user()->id,
                'reason' => trim($validated['reason']), 'status' => 'scheduled',
                'requested_at' => now(), 'scheduled_for' => now()->addDays(30),
            ]);
            AuditEvent::query()->create([
                'tenant_id' => $tenantId, 'actor_user_id' => $request->user()->id,
                'event' => 'customer_data.deletion_requested', 'subject_type' => 'customer', 'subject_id' => $customer->id,
                'metadata' => ['request_id' => $deletion->id, 'grace_period_days' => 30], 'created_at' => now(),
            ]);
        });

        $this->notifyAdmins($tenantId, 'Customer deletion scheduled', 'A customer deletion request has a 30-day grace period. Export relevant records before the scheduled date.', '/business/data-governance');
        return back()->with('success', 'Deletion scheduled with a 30-day grace period.');
    }

    public function cancelDeletionRequest(Request $request, string $requestId): RedirectResponse
    {
        $cancelled = DB::transaction(function () use ($requestId, $request): bool {
            $deletion = CustomerDeletionRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

            if (! in_array($deletion->status, ['scheduled', 'on_hold'], true)) {
                return false;
            }

            $deletion->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
            AuditEvent::query()->create([
                'tenant_id' => $deletion->tenant_id, 'actor_user_id' => $request->user()->id,
                'event' => 'customer_data.deletion_cancelled', 'subject_type' => 'customer', 'subject_id' => $deletion->customer_id,
                'metadata' => ['request_id' => $deletion->id], 'created_at' => now(),
            ]);

            return true;
        });

        return back()->with('success', $cancelled ? 'Customer deletion request cancelled.' : 'This deletion request can no longer be cancelled.');
    }

    private function notifyAdmins(string $tenantId, string $title, string $message, string $url): void
    {
        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) return;

        $admins = $tenant->users()->wherePivot('role', 'business_admin')->wherePivot('status', 'active')->get(['users.id']);
        foreach ($admins as $admin) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(), 'type' => 'customer_deletion_notice',
                'notifiable_type' => User::class, 'notifiable_id' => $admin->id,
                'data' => json_encode(['tenant_id' => $tenantId, 'title' => $title, 'message' => $message, 'url' => $url], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}