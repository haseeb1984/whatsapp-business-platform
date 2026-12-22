<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Privacy\CustomerIdentifierHasher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class ProcessCustomerDeletionRequests extends Command
{
    protected $signature = 'customer-deletions:process';

    protected $description = 'Notify workspace admins and process customer data deletion requests after the grace period';

    public function handle(): int
    {
        $notified = 0;
        $held = 0;
        $completed = 0;

        DB::table('customer_deletion_requests')
            ->where('status', 'scheduled')
            ->whereNull('advance_notified_at')
            ->where('scheduled_for', '>', now())
            ->where('scheduled_for', '<=', now()->addDays(7))
            ->orderBy('id')
            ->chunkById(100, function ($requests) use (&$notified): void {
                foreach ($requests as $request) {
                    $claimed = DB::transaction(function () use ($request): bool {
                        $updated = DB::table('customer_deletion_requests')
                            ->where('id', $request->id)
                            ->where('status', 'scheduled')
                            ->whereNull('advance_notified_at')
                            ->where('scheduled_for', '>', now())
                            ->where('scheduled_for', '<=', now()->addDays(7))
                            ->update(['advance_notified_at' => now(), 'updated_at' => now()]);

                        if ($updated === 1) {
                            $this->notifyAdmins($request->tenant_id, 'Customer data deletion in 7 days', 'A customer data deletion request is scheduled in 7 days. Export required records before the scheduled date.', '/business/data-governance');
                        }

                        return $updated === 1;
                    });

                    if ($claimed) {
                        $notified++;
                    }
                }
            });

        DB::table('customer_deletion_requests')
            ->whereIn('status', ['scheduled', 'on_hold'])
            ->where('scheduled_for', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($requests) use (&$held, &$completed): void {
                foreach ($requests as $candidate) {
                    $outcome = DB::transaction(function () use ($candidate): string {
                        $request = DB::table('customer_deletion_requests')
                            ->where('id', $candidate->id)
                            ->whereIn('status', ['scheduled', 'on_hold'])
                            ->where('scheduled_for', '<=', now())
                            ->lockForUpdate()
                            ->first();

                        if (! $request) {
                            return 'skipped';
                        }

                        // Serialize legal-hold placement and deletion on the same tenant-owned customer row.
                        $customer = DB::table('customers')
                            ->where('tenant_id', $request->tenant_id)
                            ->where('id', $request->customer_id)
                            ->lockForUpdate()
                            ->first();

                        if (! $customer) {
                            return 'skipped';
                        }


                        $conversationIds = DB::table('conversations')
                            ->select('id')
                            ->where('tenant_id', $request->tenant_id)
                            ->where('customer_id', $request->customer_id);
                        $orderIds = DB::table('orders')
                            ->select('id')
                            ->where('tenant_id', $request->tenant_id)
                            ->where('customer_id', $request->customer_id);
                        $appointmentIds = DB::table('appointments')
                            ->select('id')
                            ->where('tenant_id', $request->tenant_id)
                            ->where('customer_id', $request->customer_id);
                        $messageIds = DB::table('messages')
                            ->select('messages.id')
                            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
                            ->where('messages.tenant_id', $request->tenant_id)
                            ->where('conversations.tenant_id', $request->tenant_id)
                            ->where('conversations.customer_id', $request->customer_id);
                        $reservationIds = DB::table('restaurant_reservations')->select('id')->where('tenant_id', $request->tenant_id)->where('customer_id', $request->customer_id);
                        $leadIds = DB::table('professional_service_leads')->select('id')->where('tenant_id', $request->tenant_id)->where('customer_id', $request->customer_id);
                        $proposalIds = DB::table('professional_service_proposals')
                            ->select('professional_service_proposals.id')
                            ->join('professional_service_leads', function ($join) use ($request): void {
                                $join->on('professional_service_leads.id', '=', 'professional_service_proposals.lead_id')
                                    ->where('professional_service_leads.tenant_id', '=', $request->tenant_id);
                            })
                            ->where('professional_service_proposals.tenant_id', $request->tenant_id)
                            ->where('professional_service_leads.customer_id', $request->customer_id);

                        $hasHold = DB::table('data_retention_holds')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereNull('released_at')
                            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                            ->where(function ($query) use ($request, $conversationIds, $orderIds, $appointmentIds, $messageIds, $reservationIds, $leadIds, $proposalIds): void {
                                $query->where(fn ($q) => $q->where('record_type', 'customer')->where('record_id', $request->customer_id))
                                    ->orWhere(fn ($q) => $q->where('record_type', 'conversation')->whereIn('record_id', clone $conversationIds))
                                    ->orWhere(fn ($q) => $q->where('record_type', 'message')->whereIn('record_id', clone $messageIds))
                                    ->orWhere(fn ($q) => $q->where('record_type', 'order')->whereIn('record_id', clone $orderIds))
                                    ->orWhere(fn ($q) => $q->where('record_type', 'appointment')->whereIn('record_id', clone $appointmentIds))
                                    ->orWhere(fn ($q) => $q->where('record_type', 'restaurant_reservation')->whereIn('record_id', clone $reservationIds))
                                    ->orWhere(fn ($q) => $q->where('record_type', 'professional_service_lead')->whereIn('record_id', clone $leadIds))
                                    ->orWhere(fn ($q) => $q->where('record_type', 'professional_service_proposal')->whereIn('record_id', clone $proposalIds));
                            })
                            ->exists();

                        if ($hasHold) {
                            $shouldNotify = $request->hold_notified_at === null;
                            DB::table('customer_deletion_requests')
                                ->where('id', $request->id)
                                ->update(['status' => 'on_hold', 'hold_notified_at' => $request->hold_notified_at ?? now(), 'updated_at' => now()]);

                            if ($shouldNotify) {
                                $this->notifyAdmins($request->tenant_id, 'Customer deletion paused by legal hold', 'A legal hold prevents this scheduled customer data deletion. Release the hold before processing can continue.', '/business/data-governance');
                            }

                            return 'held';
                        }


                        $originalWhatsAppId = (string) $customer->whatsapp_wa_id;

                        WebhookEvent::query()
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('event_type', ['message.received', 'message.status'])
                            ->orderBy('id')
                            ->chunkById(300, function ($events) use ($request, $originalWhatsAppId): void {
                                foreach ($events as $candidateEvent) {
                                    $candidatePayload = $candidateEvent->payload;
                                    if (! is_array($candidatePayload)) {
                                        continue;
                                    }

                                    $candidateRecipient = $candidateEvent->event_type === 'message.received'
                                        ? ($candidatePayload['from'] ?? null)
                                        : ($candidatePayload['recipient_id'] ?? null);
                                    if (! is_string($candidateRecipient) || ! hash_equals($originalWhatsAppId, $candidateRecipient)) {
                                        continue;
                                    }

                                    // Serialize webhook redaction with event processing. A worker that
                                    // already owns the event row finishes first; we then redact its
                                    // payload before collecting the customer's conversations.
                                    $event = WebhookEvent::query()
                                        ->where('tenant_id', $request->tenant_id)
                                        ->whereKey($candidateEvent->id)
                                        ->lockForUpdate()
                                        ->first();
                                    if (! $event || ! is_array($event->payload)) {
                                        continue;
                                    }

                                    $payload = $event->payload;
                                    $recipient = $event->event_type === 'message.received'
                                        ? ($payload['from'] ?? null)
                                        : ($payload['recipient_id'] ?? null);
                                    if (! is_string($recipient) || ! hash_equals($originalWhatsAppId, $recipient)) {
                                        continue;
                                    }

                                    $redactedPayload = ['redacted' => true];
                                    foreach (['id', 'timestamp', 'type', 'status'] as $field) {
                                        if (isset($payload[$field]) && (is_string($payload[$field]) || is_numeric($payload[$field]))) {
                                            $redactedPayload[$field] = $payload[$field];
                                        }
                                    }

                                    $attributes = ['payload' => $redactedPayload];
                                    if ($event->status === 'pending') {
                                        $attributes['status'] = 'failed';
                                        $attributes['error_summary'] = 'Customer data deleted; webhook payload redacted.';
                                    }
                                    $event->forceFill($attributes)->save();
                                }
                            });

                        DB::table('messages')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('conversation_id', clone $conversationIds)
                            ->where('direction', 'outbound')
                            ->whereIn('delivery_status', ['pending', 'sending'])
                            ->update(['delivery_status' => 'failed', 'updated_at' => now()]);
                        DB::table('messages')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('conversation_id', clone $conversationIds)
                            ->update(['body' => null, 'metadata' => null, 'updated_at' => now()]);

                        DB::table('conversation_notes')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('conversation_id', clone $conversationIds)
                            ->update(['body' => Crypt::encryptString(''), 'updated_at' => now()]);

                        $commerceSessionIds = DB::table('commerce_order_sessions')
                            ->select('id')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('conversation_id', clone $conversationIds);
                        DB::table('commerce_order_session_items')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('session_id', clone $commerceSessionIds)
                            ->delete();
                        DB::table('commerce_order_sessions')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('conversation_id', clone $conversationIds)
                            ->update([
                                'state' => 'expired',
                                'product_id' => null,
                                'variant_id' => null,
                                'quantity' => null,
                                'shipping_address' => null,
                                'last_reply' => null,
                                'updated_at' => now(),
                            ]);
                        DB::table('restaurant_reservation_sessions')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('conversation_id', clone $conversationIds)
                            ->update([
                                'state' => 'expired',
                                'reservation_id' => null,
                                'party_size' => null,
                                'local_date' => null,
                                'local_time' => null,
                                'updated_at' => now(),
                            ]);
                        DB::table('conversation_booking_sessions')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('conversation_id', clone $conversationIds)
                            ->update([
                                'state' => 'expired',
                                'service_id' => null,
                                'staff_id' => null,
                                'local_date' => null,
                                'offered_services' => null,
                                'offered_staff' => null,
                                'offered_slots' => null,
                                'appointment_id' => null,
                                'expires_at' => now(),
                                'updated_at' => now(),
                            ]);
                        DB::table('appointment_reminders')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('appointment_id', clone $appointmentIds)
                            ->whereIn('status', ['pending', 'queued', 'processing'])
                            ->update(['status' => 'cancelled', 'queued_at' => null, 'last_error' => 'customer_deleted', 'updated_at' => now()]);
                        DB::table('appointment_reschedules')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('appointment_id', clone $appointmentIds)
                            ->whereIn('status', ['pending', 'unknown'])
                            ->update(['status' => 'cancelled', 'last_error' => 'customer_deleted', 'updated_at' => now()]);
                        DB::table('appointment_events')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('appointment_id', clone $appointmentIds)
                            ->update(['metadata' => Crypt::encryptString('[]'), 'updated_at' => now()]);
                        DB::table('order_status_notifications')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('order_id', clone $orderIds)
                            ->whereIn('status', ['pending', 'processing', 'queued', 'template_required', 'needs_staff_action'])
                            ->update(['status' => 'not_applicable', 'failure_reason' => 'customer_deleted', 'updated_at' => now()]);
                        DB::table('restaurant_reservation_notifications')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('restaurant_reservation_id', clone $reservationIds)
                            ->whereIn('status', ['pending', 'processing', 'queued', 'template_required', 'needs_staff_action'])
                            ->update(['status' => 'not_applicable', 'message_id' => null, 'failure_reason' => 'customer_deleted', 'updated_at' => now()]);
                        DB::table('conversations')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('id', clone $conversationIds)
                            ->update([
                                'status' => 'closed',
                                'automation_state' => 'WAITING_FOR_STAFF',
                                'assigned_user_id' => null,
                                'handover_requested_at' => null,
                                'handover_reason' => null,
                                'last_message_at' => null,
                                'labels' => null,
                                'updated_at' => now(),
                            ]);

                        DB::table('orders')
                            ->where('tenant_id', $request->tenant_id)
                            ->where('customer_id', $request->customer_id)
                            ->update(['customer_name' => null, 'customer_phone' => null, 'shipping_address' => null, 'delivery_zone_name' => null, 'customer_note' => null, 'updated_at' => now()]);

                        DB::table('restaurant_reservations')
                            ->where('tenant_id', $request->tenant_id)
                            ->where('customer_id', $request->customer_id)
                            ->update(['customer_note' => null, 'updated_at' => now()]);

                        DB::table('professional_service_leads')
                            ->where('tenant_id', $request->tenant_id)
                            ->where('customer_id', $request->customer_id)
                            ->update([
                                'conversation_id' => null, 'title' => null, 'service_interest' => null,
                                'scope_summary' => null, 'budget_currency' => null, 'budget_amount' => null,
                                'preferred_timeline' => null, 'qualification_data' => null,
                                'updated_at' => now(),
                            ]);

                        DB::table('professional_service_proposals')
                            ->where('tenant_id', $request->tenant_id)
                            ->whereIn('lead_id', clone $leadIds)
                            ->update([
                                'title' => 'Redacted proposal',
                                'scope_summary' => '',
                                'line_items' => Crypt::encryptString('[]'),
                                'updated_at' => now(),
                            ]);

                        DB::table('customers')
                            ->where('tenant_id', $request->tenant_id)
                            ->where('id', $request->customer_id)
                            ->update([
                                'display_name' => 'Deleted customer',
                                'whatsapp_wa_id' => 'deleted-'.$request->customer_id,
                                'profile_metadata' => null,
                                'updated_at' => now(),
                            ]);

                        DB::table('customer_deletion_requests')
                            ->where('id', $request->id)
                            ->update([
                                'status' => 'completed',
                                'customer_identifier_hash' => app(CustomerIdentifierHasher::class)->hash($originalWhatsAppId),
                                'completed_at' => now(),
                                'updated_at' => now(),
                            ]);

                        AuditEvent::query()->create([
                            'tenant_id' => $request->tenant_id,
                            'event' => 'customer_data.deletion_completed',
                            'subject_type' => 'customer',
                            'subject_id' => $request->customer_id,
                            'metadata' => ['request_id' => $request->id, 'retained_financial_records' => true],
                            'created_at' => now(),
                        ]);

                        $this->notifyAdmins($request->tenant_id, 'Customer data anonymized', 'The scheduled customer data deletion has been completed. Financial, order and appointment records were retained with customer identifiers anonymized.', '/business/data-governance');

                        return 'completed';
                    });

                    if ($outcome === 'held') {
                        $held++;
                    } elseif ($outcome === 'completed') {
                        $completed++;
                    }
                }
            });

        $this->info(sprintf('Customer deletion requests processed: %d notified, %d paused by legal holds, %d completed.', $notified, $held, $completed));

        return self::SUCCESS;
    }

    private function notifyAdmins(string $tenantId, string $title, string $message, string $url): void
    {
        $tenant = Tenant::query()->find($tenantId);

        if (! $tenant) {
            return;
        }

        $admins = $tenant->users()->wherePivot('role', 'business_admin')->wherePivot('status', 'active')->get(['users.id']);

        foreach ($admins as $admin) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'customer_deletion_notice',
                'notifiable_type' => User::class,
                'notifiable_id' => $admin->id,
                'data' => json_encode(['tenant_id' => $tenantId, 'title' => $title, 'message' => $message, 'url' => $url], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
