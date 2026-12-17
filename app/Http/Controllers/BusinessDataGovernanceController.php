<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\DataRetentionHold;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BusinessDataGovernanceController extends Controller
{
    private const RECORD_TABLES = [
        'customer' => 'customers',
        'conversation' => 'conversations',
        'message' => 'messages',
        'order' => 'orders',
        'invoice' => 'billing_invoices',
        'appointment' => 'appointments',
        'audit_event' => 'audit_events',
    ];

    public function index(): Response
    {
        $holds = DataRetentionHold::query()->latest()->limit(100)->get()->map(fn (DataRetentionHold $hold): array => [
            'id' => $hold->id,
            'record_type' => $hold->record_type,
            'record_id' => $hold->record_id,
            'reason' => $hold->reason,
            'placed_at' => $hold->created_at?->toIso8601String(),
            'expires_at' => $hold->expires_at?->toIso8601String(),
            'released_at' => $hold->released_at?->toIso8601String(),
            'active' => $hold->released_at === null && ($hold->expires_at === null || $hold->expires_at->isFuture()),
        ])->all();

        return Inertia::render('Business/DataGovernance/Index', [
            'holds' => $holds,
            'recordTypes' => array_keys(self::RECORD_TABLES),
        ]);
    }

    public function storeHold(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'record_type' => ['required', Rule::in(array_keys(self::RECORD_TABLES))],
            'record_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $tenantId = app(TenantContext::class)->id();
        $table = self::RECORD_TABLES[$validated['record_type']];
        $exists = DB::table($table)->where('tenant_id', $tenantId)->where('id', $validated['record_id'])->exists();

        if (! $exists) {
            throw ValidationException::withMessages(['record_id' => 'The selected record was not found in this workspace.']);
        }

        DB::transaction(function () use ($validated, $tenantId, $request): void {
            $hold = DataRetentionHold::query()->create([
                'record_type' => $validated['record_type'],
                'record_id' => $validated['record_id'],
                'reason' => trim($validated['reason']),
                'placed_by_user_id' => $request->user()->id,
                'expires_at' => $validated['expires_at'] ?? null,
            ]);

            AuditEvent::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $request->user()->id,
                'event' => 'data_retention.hold_placed',
                'subject_type' => DataRetentionHold::class,
                'subject_id' => $hold->id,
                'metadata' => ['record_type' => $hold->record_type, 'record_id' => $hold->record_id],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Legal hold placed.');
    }

    public function releaseHold(Request $request, string $holdId): RedirectResponse
    {
        $hold = DataRetentionHold::query()->whereKey($holdId)->firstOrFail();

        if ($hold->released_at !== null) {
            return back()->with('success', 'Legal hold was already released.');
        }

        DB::transaction(function () use ($hold, $request): void {
            $hold->forceFill(['released_at' => now(), 'released_by_user_id' => $request->user()->id])->save();

            AuditEvent::query()->create([
                'tenant_id' => $hold->tenant_id,
                'actor_user_id' => $request->user()->id,
                'event' => 'data_retention.hold_released',
                'subject_type' => DataRetentionHold::class,
                'subject_id' => $hold->id,
                'metadata' => ['record_type' => $hold->record_type, 'record_id' => $hold->record_id],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Legal hold released.');
    }
}