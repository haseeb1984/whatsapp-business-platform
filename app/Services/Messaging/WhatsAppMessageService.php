<?php

namespace App\Services\Messaging;

use App\Enums\MessageActor;
use App\Jobs\DeliverWhatsAppMessage;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppTemplate;
use App\Models\WhatsAppConnection;
use App\Models\Tenant;
use App\Services\Billing\WhatsAppMessageQuota;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WhatsAppMessageService
{

    public function sendText(Conversation $conversation, string $body, MessageActor $actor = MessageActor::Automation, ?string $replyToMessageId = null, ?int $staffUserId = null, ?string $reminderId = null, array $metadata = []): Message
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 4096) {
            throw ValidationException::withMessages([
                'message' => 'Text messages must contain between 1 and 4096 characters.',
            ]);
        }

        return DB::transaction(function () use ($conversation, $body, $actor, $replyToMessageId, $staffUserId, $reminderId, $metadata): Message {
            if ($reminderId !== null) {
                $existingReminderMessage = Message::query()->where('reminder_id', $reminderId)->first();
                if ($existingReminderMessage) {
                    if ($existingReminderMessage->conversation_id !== $conversation->id) {
                        throw ValidationException::withMessages(['reminder' => 'This reminder was already sent to a different conversation.']);
                    }

                    return $existingReminderMessage;
                }

                // Match appointment lifecycle and delivery-worker lock order:
                // appointment first, then reminder, to avoid deadlocks during
                // cancellation, rescheduling, and concurrent outbox delivery.
                $reminderSnapshot = AppointmentReminder::query()->findOrFail($reminderId);
                $appointment = Appointment::query()->lockForUpdate()->findOrFail($reminderSnapshot->appointment_id);
                $reminder = AppointmentReminder::query()->lockForUpdate()->findOrFail($reminderId);
                if ($reminder->status !== 'processing'
                    || $appointment->status !== 'confirmed'
                    || $appointment->customer_id !== $conversation->customer_id) {
                    throw ValidationException::withMessages(['reminder' => 'This appointment reminder is no longer eligible to send.']);
                }

                $existingReminderMessage = Message::query()->where('reminder_id', $reminderId)->first();
                if ($existingReminderMessage) {
                    if ($existingReminderMessage->conversation_id !== $conversation->id) {
                        throw ValidationException::withMessages(['reminder' => 'This reminder was already sent to a different conversation.']);
                    }

                    return $existingReminderMessage;
                }
            }

            $lockedConversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            if ($lockedConversation->status !== 'open') {
                throw ValidationException::withMessages(['conversation' => 'This conversation is closed.']);
            }

            $allowedStates = $actor === MessageActor::Automation
                ? ['AUTO_ACTIVE']
                : ['HUMAN_ACTIVE', 'WAITING_FOR_STAFF'];

            if ($actor === MessageActor::Staff && $staffUserId !== null && $lockedConversation->assigned_user_id !== $staffUserId) {
                throw ValidationException::withMessages(['conversation' => 'Only the assigned team member may reply.']);
            }

            if (! in_array($lockedConversation->automation_state, $allowedStates, true)) {
                throw ValidationException::withMessages([
                    'conversation' => 'The conversation handover state does not allow this sender to reply.',
                ]);
            }

            if (Customer::query()->whereKey($lockedConversation->customer_id)->whereNotNull('whatsapp_opted_out_at')->exists()) {
                throw ValidationException::withMessages(['message' => 'This customer has opted out of WhatsApp messages.']);
            }

            $lastInbound = Message::query()
                ->where('conversation_id', $lockedConversation->id)
                ->where('direction', 'inbound')
                ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                ->first();

            // Older inbound records may predate provider sent_at persistence.
            // created_at is the fallback timestamp for enforcing the 24-hour window.
            $lastInboundAt = $lastInbound?->sent_at ?? $lastInbound?->created_at;

            if ($replyToMessageId !== null) {
                $latestInbound = Message::query()
                    ->where('conversation_id', $lockedConversation->id)
                    ->where('direction', 'inbound')
                    ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                    ->orderByDesc('created_at')
                    ->first();

                if ($actor !== MessageActor::Automation || ! $latestInbound || $latestInbound->id !== $replyToMessageId) {
                    throw ValidationException::withMessages(['message' => 'An automated reply must reference the latest inbound customer message.']);
                }

                $existingReply = Message::query()->where('reply_to_message_id', $replyToMessageId)->first();
                if ($existingReply) {
                    return $existingReply;
                }
            }

            if (! $lastInboundAt || $lastInboundAt->lt(now()->subHours(24))) {
                throw ValidationException::withMessages([
                    'message' => 'The 24-hour customer service window is closed. An approved WhatsApp template is required.',
                ]);
            }

            $tenant = Tenant::query()->whereKey(app(TenantContext::class)->id())->lockForUpdate()->firstOrFail();
            app(WhatsAppMessageQuota::class)->assertCapacity($tenant);

            $originPhoneNumberId = data_get($lastInbound?->metadata, '_origin_phone_number_id');
            $connectionQuery = WhatsAppConnection::query()->where('status', 'active');
            if (is_string($originPhoneNumberId) && $originPhoneNumberId !== '') {
                // Replies must leave through the same business number that
                // received the customer message. Never silently fall back to a
                // different number when that originating connection is offline.
                $connectionQuery->where('phone_number_id', $originPhoneNumberId);
            }
            $connection = $connectionQuery->first();

            if (! $connection) {
                throw ValidationException::withMessages([
                    'connection' => 'No verified active WhatsApp connection is configured for this business.',
                ]);
            }

            $message = Message::query()->create([
                'conversation_id' => $lockedConversation->id,
                'reply_to_message_id' => $replyToMessageId,
                'reminder_id' => $reminderId,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => $body,
                'delivery_status' => 'pending',
                'metadata' => [
                    'whatsapp_connection_id' => $connection->id,
                    'actor' => $actor->value,
                    'staff_user_id' => $staffUserId,
                ] + $metadata,
            ]);

            DeliverWhatsAppMessage::dispatch(app(TenantContext::class)->id(), $message->id)
                ->afterCommit();

            return $message;
        });
    }

    public function sendTemplate(Conversation $conversation, WhatsAppTemplate $template, array $parameters, ?string $reminderId = null, MessageActor $actor = MessageActor::Automation, ?int $staffUserId = null): Message
    {
        if ($template->status !== 'APPROVED') {
            throw ValidationException::withMessages(['template' => 'Only Meta-approved WhatsApp templates can be sent.']);
        }

        $body = collect($template->components ?? [])->first(
            fn ($component): bool => is_array($component) && strtoupper((string) ($component['type'] ?? '')) === 'BODY',
        );
        $bodyText = is_string($body['text'] ?? null) ? $body['text'] : '';
        preg_match_all('/\{\{\s*([^}]+)\s*\}\}/', $bodyText, $allPlaceholders);
        foreach ($allPlaceholders[1] ?? [] as $placeholder) {
            if (! ctype_digit(trim($placeholder))) {
                throw ValidationException::withMessages(['template' => 'Only sequential numeric BODY placeholders are supported for this sender.']);
            }
        }
        preg_match_all('/\{\{(\d+)\}\}/', $bodyText, $matches);
        $indexes = array_values(array_unique(array_map('intval', $matches[1] ?? [])));
        sort($indexes);

        foreach ($template->components ?? [] as $component) {
            if (! is_array($component) || strtoupper((string) ($component['type'] ?? '')) === 'BODY') {
                continue;
            }

            if (preg_match('/\{\{\s*[^}]+\s*\}\}/', (string) ($component['text'] ?? ''))) {
                throw ValidationException::withMessages(['template' => 'This template uses unsupported non-body variables.']);
            }
        }

        $expectedIndexes = $indexes === [] ? [] : range(1, count($indexes));
        if ($indexes !== $expectedIndexes || count($parameters) !== count($indexes)) {
            throw ValidationException::withMessages([
                'parameters' => 'Provide exactly one value for each sequential BODY placeholder in the approved template.',
            ]);
        }

        $normalizedParameters = [];
        foreach (array_values($parameters) as $parameter) {
            if (! is_scalar($parameter) || trim((string) $parameter) === '' || mb_strlen((string) $parameter) > 1024) {
                throw ValidationException::withMessages(['parameters' => 'Template parameters must be non-empty text values up to 1024 characters.']);
            }
            $normalizedParameters[] = trim((string) $parameter);
        }

        return DB::transaction(function () use ($conversation, $template, $normalizedParameters, $reminderId, $actor, $staffUserId): Message {
            if ($reminderId !== null) {
                $existing = Message::query()->where('reminder_id', $reminderId)->first();
                if ($existing) {
                    if ($existing->conversation_id !== $conversation->id) {
                        throw ValidationException::withMessages(['reminder' => 'This reminder was already sent to a different conversation.']);
                    }
                    return $existing;
                }

                // Keep lock ordering consistent with appointment lifecycle operations:
                // appointment first, then reminder. This avoids lock-order inversion
                // with cancellation/rescheduling transactions.
                $reminderSnapshot = AppointmentReminder::query()->findOrFail($reminderId);
                $appointment = Appointment::query()->lockForUpdate()->findOrFail($reminderSnapshot->appointment_id);
                $reminder = AppointmentReminder::query()->lockForUpdate()->findOrFail($reminderId);
                if ($reminder->status !== 'processing' || $appointment->status !== 'confirmed'
                    || $appointment->customer_id !== $conversation->customer_id) {
                    throw ValidationException::withMessages(['reminder' => 'This appointment reminder is no longer eligible to send.']);
                }

                // A concurrent sender may have committed while this request
                // waited for the appointment/reminder locks. Recheck after the
                // locks so only one outbound template is created per reminder.
                $existing = Message::query()->where('reminder_id', $reminderId)->first();
                if ($existing) {
                    if ($existing->conversation_id !== $conversation->id) {
                        throw ValidationException::withMessages(['reminder' => 'This reminder was already sent to a different conversation.']);
                    }

                    return $existing;
                }
            }

            $lockedConversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $allowedStates = $actor === MessageActor::Automation
                ? ['AUTO_ACTIVE']
                : ['HUMAN_ACTIVE', 'WAITING_FOR_STAFF'];
            if ($lockedConversation->status !== 'open' || ! in_array($lockedConversation->automation_state, $allowedStates, true)) {
                throw ValidationException::withMessages(['conversation' => 'The conversation is closed or not available to this sender.']);
            }
            if ($actor === MessageActor::Staff && $staffUserId !== null && $lockedConversation->assigned_user_id !== $staffUserId) {
                throw ValidationException::withMessages(['conversation' => 'Only the assigned team member may send this template.']);
            }

            if (Customer::query()->whereKey($lockedConversation->customer_id)->whereNotNull('whatsapp_opted_out_at')->exists()) {
                throw ValidationException::withMessages(['message' => 'This customer has opted out of WhatsApp messages.']);
            }

            $tenant = Tenant::query()->whereKey(app(TenantContext::class)->id())->lockForUpdate()->firstOrFail();
            app(WhatsAppMessageQuota::class)->assertCapacity($tenant);

            $connection = $template->connection()->where('status', 'active')->first();
            if (! $connection) {
                throw ValidationException::withMessages(['connection' => 'The template is not attached to a verified active WhatsApp connection.']);
            }

            $message = Message::query()->create([
                'conversation_id' => $lockedConversation->id,
                'reminder_id' => $reminderId,
                'direction' => 'outbound',
                'message_type' => 'template',
                'body' => 'WhatsApp template: '.$template->name,
                'delivery_status' => 'pending',
                'metadata' => [
                    'whatsapp_connection_id' => $connection->id,
                    'whatsapp_template_id' => $template->id,
                    'template_parameters' => $normalizedParameters,
                    'template_name' => $template->name,
                    'template_language' => $template->language,
                    'actor' => $actor->value,
                    'staff_user_id' => $staffUserId,
                ],
            ]);

            DeliverWhatsAppMessage::dispatch(app(TenantContext::class)->id(), $message->id)
                ->afterCommit();

            return $message;
        });
    }


}
