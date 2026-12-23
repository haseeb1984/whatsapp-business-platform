<?php

namespace App\Jobs;

use App\Exceptions\MetaWhatsAppApiException;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\AuditEvent;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\Billing\FeatureEntitlement;
use App\Services\Billing\SubscriptionEntitlement;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppTemplate;
use App\Services\Meta\MetaWhatsAppGraphApi;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeliverWhatsAppMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * A provider request is never automatically repeated. If the worker dies
     * after Meta accepted a request but before the response was persisted, the
     * stale "sending" record is reconciled to "unknown", not resent.
     */
    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $messageId,
    ) {
    }

    public function handle(MetaWhatsAppGraphApi $graphApi): void
    {
        // A tenant can be suspended after this job was queued. Do not attempt
        // to establish a tenant context for suspended workspaces.
        if (! Tenant::query()->whereKey($this->tenantId)->where('status', 'active')->exists()) {
            $this->skipForInactiveTenant();
            return;
        }

        TenantContext::runForTenant($this->tenantId, function () use ($graphApi): void {
            $context = DB::transaction(function (): ?array {
                // Appointment lifecycle operations always lock appointment, then
                // reminder. Follow that order before locking the outbox message
                // and conversation to avoid reintroducing a cancellation deadlock.
                $messageSnapshot = Message::query()->find($this->messageId);
                if (! $messageSnapshot || $messageSnapshot->direction !== 'outbound') {
                    return null;
                }

                $reminder = null;
                $appointment = null;
                $customer = null;
                if ($messageSnapshot->reminder_id !== null) {
                    $reminderSnapshot = AppointmentReminder::query()->find($messageSnapshot->reminder_id);
                    $appointmentSnapshot = $reminderSnapshot
                        ? Appointment::query()->find($reminderSnapshot->appointment_id)
                        : null;

                    // Customer deletion locks the customer first. Use the same
                    // order before appointment/reminder locks so a queued outbox
                    // cannot deliver a reminder after anonymization.
                    $customer = $appointmentSnapshot
                        ? Customer::query()
                            ->where('tenant_id', $this->tenantId)
                            ->whereKey($appointmentSnapshot->customer_id)
                            ->lockForUpdate()
                            ->first()
                        : null;
                    $appointment = $appointmentSnapshot
                        ? Appointment::query()->lockForUpdate()->find($appointmentSnapshot->id)
                        : null;
                    $reminder = AppointmentReminder::query()->lockForUpdate()->find($messageSnapshot->reminder_id);
                }

                if ($messageSnapshot->reminder_id === null) {
                    // All outbound messages must serialize with customer deletion,
                    // not only appointment reminders. Deletion locks customer before
                    // redacting messages/conversations; use the same order here.
                    $conversationSnapshot = Conversation::query()->find($messageSnapshot->conversation_id);
                    $customer = $conversationSnapshot
                        ? Customer::query()
                            ->where('tenant_id', $this->tenantId)
                            ->whereKey($conversationSnapshot->customer_id)
                            ->lockForUpdate()
                            ->first()
                        : null;
                }

                $message = Message::query()->lockForUpdate()->find($this->messageId);
                if (! $message || $message->delivery_status !== 'pending') {
                    return null;
                }

                $tenant = app(TenantContext::class)->tenant();
                if (! app(SubscriptionEntitlement::class)->hasPaidAccess($tenant)) {
                    $this->failBeforeSend($message, 'subscription_inactive');
                    if ($reminder && $reminder->status === 'processing') {
                        $reminder->forceFill(['status' => 'failed', 'last_error' => 'subscription_inactive'])->save();
                    }

                    return null;
                }

                if ($message->reminder_id !== null
                    && ! app(FeatureEntitlement::class)->allows($tenant, 'appointments')) {
                    $this->failBeforeSend($message, 'feature_not_enabled:appointments');
                    return null;
                }

                if ($message->reminder_id !== null
                    && (! $customer || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')
                        || ! $appointment || ! $reminder || $appointment->status !== 'confirmed' || $reminder->status !== 'processing')) {
                    $this->failBeforeSend($message, 'reminder_no_longer_eligible');
                    if ($reminder && $reminder->status === 'processing') {
                        $reminder->forceFill(['status' => 'cancelled', 'last_error' => 'reminder_no_longer_eligible'])->save();
                    }
                    return null;
                }

                $metadata = $message->metadata ?? [];
                $commerceNotificationId = $metadata['commerce_notification_id'] ?? null;
                if (is_string($commerceNotificationId) && ! app(FeatureEntitlement::class)->allows($tenant, 'commerce')) {
                    $this->failBeforeSend($message, 'feature_not_enabled:commerce');
                    return null;
                }

                $restaurantNotificationId = $metadata['restaurant_notification_id'] ?? null;
                if (is_string($restaurantNotificationId) && ! app(FeatureEntitlement::class)->allows($tenant, 'restaurant_operations')) {
                    $this->failBeforeSend($message, 'feature_not_enabled:restaurant_operations');
                    return null;
                }

                $proposalId = $metadata['professional_service_proposal_id'] ?? null;
                if (is_string($proposalId) && ! app(FeatureEntitlement::class)->allows($tenant, 'professional_leads')) {
                    $this->failBeforeSend($message, 'feature_not_enabled:professional_leads');
                    return null;
                }

                if (is_string($proposalId)) {
                    $proposal = \App\Models\ProfessionalServiceProposal::query()->find($proposalId);
                    if (! $proposal || $proposal->status !== 'queued'
                        || ($proposal->valid_until !== null && $proposal->valid_until->isPast())) {
                        $this->failBeforeSend($message, 'proposal_no_longer_eligible_for_delivery');
                        return null;
                    }
                }

                $conversation = Conversation::query()->lockForUpdate()->find($message->conversation_id);
                if (! $conversation || $conversation->status !== 'open') {
                    $this->failBeforeSend($message, 'conversation_unavailable');
                    return null;
                }

                $connectionId = $metadata['whatsapp_connection_id'] ?? null;
                $connection = is_string($connectionId)
                    ? WhatsAppConnection::query()->where('status', 'active')->find($connectionId)
                    : null;

                if (! $connection) {
                    $this->failBeforeSend($message, 'active_whatsapp_connection_unavailable');
                    if ($reminder) {
                        $reminder->forceFill(['status' => 'failed', 'last_error' => 'active_whatsapp_connection_unavailable'])->save();
                    }
                    return null;
                }

                if (! $customer || $customer->id !== $conversation->customer_id
                    || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')) {
                    $this->failBeforeSend($message, 'customer_unavailable');
                    if ($reminder) {
                        $reminder->forceFill(['status' => 'failed', 'last_error' => 'customer_unavailable'])->save();
                    }
                    return null;
                }

                if ($customer?->whatsapp_opted_out_at !== null) {
                    $this->failBeforeSend($message, 'customer_opted_out');
                    if ($reminder && $reminder->status === 'processing') {
                        $reminder->forceFill(['status' => 'failed', 'last_error' => 'customer_opted_out'])->save();
                    }
                    return null;
                }

                if ($message->message_type === 'text') {
                    $actor = $metadata['actor'] ?? 'automation';

                    // Staff authorization was checked when the message was
                    // committed to the outbox. Releasing automation afterwards
                    // must not silently discard that already-authorized reply.
                    // Automated replies, however, must still be cancelled if a
                    // human takes over before delivery.
                    if ($actor !== 'staff' && $conversation->automation_state !== 'AUTO_ACTIVE') {
                        $this->failBeforeSend($message, 'automation_handover_before_delivery');
                        return null;
                    }

                    $lastInbound = Message::query()
                        ->where('conversation_id', $conversation->id)
                        ->where('direction', 'inbound')
                        ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                        ->first();

                    // Older inbound records may predate provider sent_at persistence.
                    // Match the outbox service's created_at fallback when enforcing the window.
                    $lastInboundAt = $lastInbound?->sent_at ?? $lastInbound?->created_at;
                    if (! $lastInboundAt || $lastInboundAt->lt(now()->subHours(24))) {
                        $this->failBeforeSend($message, 'customer_service_window_closed');
                        return null;
                    }

                    if ($message->reply_to_message_id !== null) {
                        $latestInbound = Message::query()
                            ->where('conversation_id', $conversation->id)
                            ->where('direction', 'inbound')
                            ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                            ->orderByDesc('created_at')
                            ->first();

                        if ($latestInbound?->id !== $message->reply_to_message_id) {
                            $this->failBeforeSend($message, 'reply_is_no_longer_for_latest_inbound');
                            return null;
                        }
                    }
                } elseif ($message->message_type === 'template') {
                    $actor = $metadata['actor'] ?? 'automation';
                    if ($actor !== 'staff' && $conversation->automation_state !== 'AUTO_ACTIVE') {
                        $this->failBeforeSend($message, 'conversation_under_human_control');
                        if ($reminder) {
                            $reminder->forceFill(['status' => 'blocked_handover', 'last_error' => 'conversation_under_human_control'])->save();
                        }
                        return null;
                    }
                    if ($actor === 'staff' && ! in_array($conversation->automation_state, ['HUMAN_ACTIVE', 'WAITING_FOR_STAFF'], true)) {
                        $this->failBeforeSend($message, 'staff_template_no_longer_eligible');
                        return null;
                    }
                } else {
                    $this->failBeforeSend($message, 'unsupported_outbound_message_type');
                    return null;
                }

                $message->forceFill(['delivery_status' => 'sending'])->save();

                return [
                    'message_id' => $message->id,
                    'conversation_id' => $conversation->id,
                    'recipient' => $customer->whatsapp_wa_id,
                    'body' => $message->body,
                    'message_type' => $message->message_type,
                    'metadata' => $metadata,
                    'connection' => $connection,
                ];
            });

            if (! $context) {
                return;
            }

            $this->deliverWhileCustomerLocked($context, $graphApi);
        });
    }

    /**
     * Keep the customer row locked from the final deletion check until the
     * provider request has a persisted outcome. Otherwise deletion can commit
     * after the first claim transaction but before this worker uses its cached
     * recipient/body to send to Meta.
     */
    private function deliverWhileCustomerLocked(array $context, MetaWhatsAppGraphApi $graphApi): void
    {
        DB::transaction(function () use ($context, $graphApi): void {
            $conversationSnapshot = Conversation::query()->find($context['conversation_id']);
            $customer = $conversationSnapshot
                ? Customer::query()
                    ->where('tenant_id', $this->tenantId)
                    ->whereKey($conversationSnapshot->customer_id)
                    ->lockForUpdate()
                    ->first()
                : null;
            // Handover and assignment actions lock the conversation row. Re-lock
            // it after the customer (the established deletion lock order) so a
            // takeover cannot slip between the first eligibility check and the
            // actual provider request.
            $conversation = Conversation::query()->lockForUpdate()->find($context['conversation_id']);
            $message = Message::query()->lockForUpdate()->find($context['message_id']);

            if (! $message || $message->delivery_status !== 'sending') {
                return;
            }

            if (! $conversation || ! $customer
                || $conversation->customer_id !== $customer->id
                || $conversation->status !== 'open'
                || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')) {
                $this->failBeforeSend($message, 'customer_deleted_before_provider_request');

                return;
            }

            if ($customer->whatsapp_opted_out_at !== null) {
                $this->failBeforeSend($message, 'customer_opted_out_before_provider_request');
                return;
            }

            $metadata = $message->metadata ?? [];
            $actor = $metadata['actor'] ?? 'automation';
            if ($actor === 'staff') {
                $staffUserId = $metadata['staff_user_id'] ?? null;
                if (is_numeric($staffUserId)
                    && (int) $conversation->assigned_user_id !== (int) $staffUserId) {
                    $this->failBeforeSend($message, 'staff_assignment_changed_before_provider_request');
                    return;
                }
            } elseif ($conversation->automation_state !== 'AUTO_ACTIVE') {
                $this->failBeforeSend($message, 'automation_handover_before_provider_request');
                return;
            }
            $connection = WhatsAppConnection::query()
                ->whereKey($context['connection']->id)
                ->where('status', 'active')
                ->first();

            if (! $connection) {
                $this->failBeforeSend($message, 'active_whatsapp_connection_unavailable');
                return;
            }

            try {
                if ($message->message_type === 'text') {
                    if (! is_string($message->body) || $message->body === '') {
                        $this->failBeforeSend($message, 'outbound_message_body_unavailable');
                        return;
                    }

                    $providerMessageId = $graphApi->sendText(
                        $connection,
                        $customer->whatsapp_wa_id,
                        $message->body,
                    );
                } elseif ($message->message_type === 'template') {
                    $template = WhatsAppTemplate::query()
                        ->where('whatsapp_connection_id', $connection->id)
                        ->whereKey($metadata['whatsapp_template_id'] ?? '')
                        ->where('status', 'APPROVED')
                        ->first();

                    if (! $template) {
                        $this->complete('failed', null, null, 'approved_template_unavailable');
                        return;
                    }

                    $parameters = $metadata['template_parameters'] ?? [];
                    $components = $parameters === [] ? [] : [[
                        'type' => 'body',
                        'parameters' => array_map(
                            fn (string $value): array => ['type' => 'text', 'text' => $value],
                            $parameters,
                        ),
                    ]];

                    $providerMessageId = $graphApi->sendTemplate(
                        $connection,
                        $customer->whatsapp_wa_id,
                        $template->name,
                        $template->language,
                        $components,
                    );
                } else {
                    $this->failBeforeSend($message, 'unsupported_outbound_message_type');
                    return;
                }

                $this->complete('sent', $providerMessageId, now());
            } catch (ConnectionException) {
                $this->complete('unknown', null, null, 'provider_connection_outcome_unknown');
            } catch (MetaWhatsAppApiException $exception) {
                $this->complete(
                    $exception->outcomeUnknown ? 'unknown' : 'failed',
                    null,
                    null,
                    $exception->outcomeUnknown ? 'provider_outcome_unknown' : 'provider_rejected_request',
                );
            }
        });
    }

    public function failed(Throwable $exception): void
    {
        if (! Tenant::query()->whereKey($this->tenantId)->where('status', 'active')->exists()) {
            $this->skipForInactiveTenant();
            return;
        }

        TenantContext::runForTenant($this->tenantId, function (): void {
            $this->complete('unknown', null, null, 'delivery_worker_terminated_during_provider_request');
        });
    }

    /**
     * Resolve a queued job without establishing tenant context after suspension.
     * Pending work is cancelled; an in-flight provider request is marked unknown.
     */
    private function skipForInactiveTenant(): void
    {
        DB::transaction(function (): void {
            $message = DB::table('messages')
                ->where('tenant_id', $this->tenantId)
                ->where('id', $this->messageId)
                ->lockForUpdate()
                ->first();

            if (! $message || ! in_array($message->delivery_status, ['pending', 'sending'], true)) {
                return;
            }

            $status = $message->delivery_status === 'sending' ? 'unknown' : 'failed';
            $metadata = is_string($message->metadata)
                ? (json_decode($message->metadata, true) ?: [])
                : (array) ($message->metadata ?? []);
            $metadata['delivery_error'] = $status === 'unknown'
                ? 'tenant_suspended_during_provider_request'
                : 'tenant_suspended_before_delivery';

            DB::table('messages')->where('id', $this->messageId)->where('tenant_id', $this->tenantId)->update([
                'delivery_status' => $status,
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

            if ($message->reminder_id !== null) {
                DB::table('appointment_reminders')
                    ->where('tenant_id', $this->tenantId)
                    ->where('id', $message->reminder_id)
                    ->where('status', 'processing')
                    ->update([
                        'status' => $status === 'unknown' ? 'unknown' : 'failed',
                        'last_error' => $metadata['delivery_error'],
                        'updated_at' => now(),
                    ]);
            }
        });
    }

    private function failBeforeSend(Message $message, string $reason): void
    {
        $message->forceFill([
            'delivery_status' => 'failed',
            'metadata' => array_merge($message->metadata ?? [], ['delivery_error' => $reason]),
        ])->save();

        $proposalId = $message->metadata['professional_service_proposal_id'] ?? null;
        if (is_string($proposalId)) {
            $proposal = \App\Models\ProfessionalServiceProposal::query()->find($proposalId);
            if ($proposal) {
                app(\App\Services\ProfessionalServices\ProposalWorkflowService::class)->markDeliveryFailed($proposal);
            }
        }

        $commerceNotificationId = $message->metadata['commerce_notification_id'] ?? null;
        if (is_string($commerceNotificationId)) {
            \\App\\Models\\OrderStatusNotification::query()
                ->whereKey($commerceNotificationId)
                ->where('status', 'queued')
                ->update(['status' => 'needs_staff_action', 'failure_reason' => $reason]);
        }

        $restaurantNotificationId = $message->metadata['restaurant_notification_id'] ?? null;
        if (is_string($restaurantNotificationId)) {
            \\App\\Models\\RestaurantReservationNotification::query()
                ->whereKey($restaurantNotificationId)
                ->where('status', 'queued')
                ->update(['status' => 'needs_staff_action', 'failure_reason' => $reason]);
        }

        if ($message->reminder_id !== null) {
            AppointmentReminder::query()
                ->whereKey($message->reminder_id)
                ->where('status', 'processing')
                ->update(['status' => 'failed', 'last_error' => $reason]);
        }
    }

    private function complete(string $status, ?string $providerMessageId, mixed $sentAt = null, ?string $error = null): void
    {
        DB::transaction(function () use ($status, $providerMessageId, $sentAt, $error): void {
            $message = Message::query()->lockForUpdate()->find($this->messageId);
            if (! $message || ! in_array($message->delivery_status, ['sending', 'unknown'], true)) {
                return;
            }

            $metadata = $message->metadata ?? [];
            $message->forceFill([
                'delivery_status' => $status,
                'provider_message_id' => $providerMessageId,
                'sent_at' => $sentAt,
                'metadata' => $error === null
                    ? $metadata
                    : array_merge($metadata, ['delivery_error' => $error]),
            ])->save();

            $proposalId = $metadata['professional_service_proposal_id'] ?? null;
            if (is_string($proposalId)) {
                $proposal = \App\Models\ProfessionalServiceProposal::query()->find($proposalId);
                if ($proposal) {
                    $workflow = app(\App\Services\ProfessionalServices\ProposalWorkflowService::class);
                    if ($status === 'sent') {
                        $sentProposal = $workflow->markSent($proposal);
                        AuditEvent::query()->create([
                            'tenant_id' => app(TenantContext::class)->id(),
                            'actor_user_id' => null,
                            'event' => 'professional_service_proposal.sent',
                            'subject_type' => \App\Models\ProfessionalServiceProposal::class,
                            'subject_id' => $sentProposal->id,
                            'metadata' => [
                                'lead_id' => $sentProposal->lead_id,
                                'revision' => $sentProposal->revision,
                                'outbound_message_id' => $message->id,
                                'provider_message_id' => $providerMessageId,
                            ],
                            'created_at' => now(),
                        ]);
                    } elseif (in_array($status, ['failed', 'unknown'], true)) {
                        $workflow->markDeliveryFailed($proposal, $status === 'unknown');
                    }
                }
            }

            Conversation::query()->whereKey($message->conversation_id)->update(['last_message_at' => now()]);

            if ($message->reminder_id !== null) {
                $reminderStatus = match ($status) {
                    'sent' => 'sent',
                    'unknown' => 'unknown',
                    default => 'failed',
                };

                AppointmentReminder::query()
                    ->whereKey($message->reminder_id)
                    ->where('status', 'processing')
                    ->update([
                        'status' => $reminderStatus,
                        'last_error' => $error,
                        'provider_message_id' => $providerMessageId,
                        'sent_at' => $sentAt,
                    ]);
            }
        });
    }
}
