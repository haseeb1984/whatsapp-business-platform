<?php

namespace App\Jobs;

use App\Models\AuditEvent;
use App\Models\ProfessionalServiceProposal;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\CustomerDeletionRequest;
use App\Models\Message;
use App\Models\RestaurantReservationNotification;
use App\Models\WebhookEvent;
use App\Services\Privacy\CustomerIdentifierHasher;
use App\Jobs\ProcessBookingConversationReply;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessMetaWebhookEvent implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    // Overlap-lock releases do not consume the durable processing-attempt budget.
    public int $tries = 100;

    private const MAX_PROCESSING_ATTEMPTS = 5;

    public function __construct(public readonly string $eventId)
    {
    }

    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    /**
     * Serialize inbound messages for one WhatsApp business number. The database
     * queue's FIFO reservation order is then preserved across workers; a later
     * inbound event is released rather than racing ahead of an earlier one.
     */
    public function middleware(): array
    {
        $event = DB::table('webhook_events')->where('id', $this->eventId)->first([
            'event_type',
            'phone_number_id',
        ]);

        if (! $event || $event->event_type !== 'message.received'
            || ! is_string($event->phone_number_id) || $event->phone_number_id === '') {
            return [];
        }

        return [
            (new WithoutOverlapping('meta-inbound:'.$event->phone_number_id))
                ->releaseAfter(5)
                ->expireAfter(120),
        ];
    }

    public function handle(): void
    {
        // Commit the attempt before doing provider-event work. If processing throws,
        // the business transaction may roll back, but the retry budget must not.
        $shouldProcess = DB::transaction(function (): bool {
            $event = WebhookEvent::query()->lockForUpdate()->find($this->eventId);
            if (! $event || $event->status !== 'pending' || ! $event->tenant_id) {
                return false;
            }

            // Queue-level tries reset when the stale-event reconciler dispatches
            // a replacement job. Enforce the durable event budget as well, so
            // repeated hard worker terminations cannot retry forever.
            if ($event->attempts >= self::MAX_PROCESSING_ATTEMPTS) {
                $event->forceFill([
                    'status' => 'failed',
                    'error_summary' => 'Webhook event exhausted its durable processing attempt budget.',
                ])->save();

                return false;
            }

            $event->forceFill([
                'status' => 'processing',
                'attempts' => $event->attempts + 1,
                'error_summary' => null,
            ])->save();

            return true;
        });

        if (! $shouldProcess) {
            return;
        }

        try {
            // Customer deletion locks the customer before the matching webhook
            // event. For inbound messages, take that same customer lock before
            // locking the event row; otherwise deletion and webhook processing
            // can deadlock (event -> customer versus customer -> event).
            $eventSnapshot = WebhookEvent::query()->find($this->eventId);
            if (! $eventSnapshot || ! $eventSnapshot->tenant_id) {
                return;
            }

            TenantContext::runForTenant($eventSnapshot->tenant_id, function () use ($eventSnapshot): void {
                DB::transaction(function () use ($eventSnapshot): void {
                    // Hold the customer lock in this same transaction before the
                    // webhook event lock. A SELECT FOR UPDATE outside a transaction
                    // releases immediately and would leave deletion's lock order
                    // inverted (event -> customer) inside processInboundMessage.
                    if ($eventSnapshot->event_type === 'message.received') {
                        $senderWaId = $eventSnapshot->payload['from'] ?? null;
                        if (is_string($senderWaId) && ctype_digit($senderWaId)) {
                            Customer::query()
                                ->where('tenant_id', $eventSnapshot->tenant_id)
                                ->where('whatsapp_wa_id', $senderWaId)
                                ->lockForUpdate()
                                ->first();
                        }
                    }

                    $event = WebhookEvent::query()->lockForUpdate()->find($this->eventId);
                    if (! $event || $event->status !== 'processing'
                        || $event->tenant_id !== $eventSnapshot->tenant_id) {
                        return;
                    }

                    if ($event->event_type === 'message.received') {
                        $inboundPayload = $event->payload;
                        if (is_string($event->phone_number_id) && $event->phone_number_id !== '') {
                            $inboundPayload['_origin_phone_number_id'] = $event->phone_number_id;
                        }
                        $replyContext = $this->processInboundMessage($inboundPayload, $event->received_at);
                        if ($replyContext) {
                            ProcessBookingConversationReply::dispatch(
                                $event->tenant_id,
                                $replyContext['conversation_id'],
                                $replyContext['message_id'],
                            )->afterCommit();
                        }
                    } elseif ($event->event_type === 'message.status') {
                        $recipientId = $event->payload['recipient_id'] ?? null;
                        if (is_string($recipientId) && ctype_digit($recipientId)
                            && $this->hasCompletedDeletionTombstone($recipientId)) {
                            $redactedPayload = ['redacted' => true];
                            foreach (['id', 'status', 'timestamp'] as $field) {
                                if (isset($event->payload[$field])
                                    && (is_string($event->payload[$field]) || is_numeric($event->payload[$field]))) {
                                    $redactedPayload[$field] = $event->payload[$field];
                                }
                            }
                            $event->forceFill(['payload' => $redactedPayload])->save();
                        } else {
                            $this->processMessageStatus($event->payload);
                        }
                    } elseif ($event->event_type === 'account_update') {
                        $this->processAccountUpdate($event->payload, $event->waba_id);
                    }

                    $event->forceFill([
                        'status' => 'processed',
                        'processed_at' => now(),
                        'error_summary' => null,
                    ])->save();
                });
            });
        } catch (Throwable $exception) {
            DB::transaction(function (): void {
                $event = WebhookEvent::query()->lockForUpdate()->find($this->eventId);
                if (! $event || $event->status === 'processed') {
                    return;
                }

                $event->forceFill([
                    'status' => 'pending',
                    // attempts was committed before processing and must not be incremented here.
                    'error_summary' => 'Webhook event processing failed; the job will retry.',
                ])->save();
            });

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            $event = WebhookEvent::query()->lockForUpdate()->find($this->eventId);
            if (! $event || $event->status === 'processed') {
                return;
            }

            $event->forceFill([
                'status' => 'failed',
                'error_summary' => 'Webhook event processing exhausted its retry attempts.',
            ])->save();
        });
    }

    /**
     * Meta account-level updates must never silently leave a revoked or restricted
     * WABA available for automated sends. Reconnection is deliberately manual:
     * a later positive event does not reactivate a previously disabled channel.
     */
    private function processAccountUpdate(array $payload, ?string $eventWabaId): void
    {
        $event = $payload['event'] ?? null;
        if (! is_string($event) || $event === '') {
            throw new \UnexpectedValueException('Meta account update is missing its event type.');
        }

        $payloadWabaId = data_get($payload, 'waba_info.waba_id');
        if (is_string($payloadWabaId) && $eventWabaId !== null && $payloadWabaId !== $eventWabaId) {
            throw new \UnexpectedValueException('Meta account update WABA identity does not match its webhook entry.');
        }
        $wabaId = $eventWabaId;
        if (! is_string($wabaId) || $wabaId === '') {
            return;
        }

        $attentionEvents = [
            'ACCOUNT_DELETED',
            'ACCOUNT_VIOLATION',
            'ACCOUNT_RESTRICTION',
            'DISABLED_UPDATE',
            'PARTNER_APP_UNINSTALLED',
            'PARTNER_REMOVED',
            'ACCOUNT_OFFBOARDED',
        ];

        $connectionQuery = \App\Models\WhatsAppConnection::query();
        if ($wabaId === null) {
            return;
        }
        $connectionQuery->where('waba_id', $wabaId);

        $connections = $connectionQuery->lockForUpdate()->get();
        if ($connections->isEmpty()) {
            return;
        }

        $mustDisable = in_array($event, [
            'ACCOUNT_DELETED',
            'ACCOUNT_VIOLATION',
            'ACCOUNT_RESTRICTION',
            'DISABLED_UPDATE',
            'PARTNER_APP_UNINSTALLED',
            'PARTNER_REMOVED',
            'ACCOUNT_OFFBOARDED',
        ], true);

        foreach ($connections as $connection) {
            $connection->forceFill([
                'status' => $mustDisable ? 'disabled' : $connection->status,
                'meta_account_event' => $event,
                'meta_account_event_at' => now(),
                'meta_account_attention' => $mustDisable || $connection->status === 'disabled',
            ])->save();
        }
    }

    private function processInboundMessage(array $payload, CarbonImmutable $receivedAt): ?array
    {
        $waId = $payload['from'] ?? null;
        $providerMessageId = $payload['id'] ?? null;

        if (! is_string($waId) || ! ctype_digit($waId) || ! is_string($providerMessageId) || $providerMessageId === '') {
            throw new \UnexpectedValueException('Inbound Meta message is missing its sender or provider ID.');
        }

        // Check the deletion tombstone before deduplication. Even a duplicate
        // provider message must have its late webhook payload redacted after
        // deletion; otherwise the early duplicate return would retain the sender
        // and message body in a newly received event row.
        if ($this->hasCompletedDeletionTombstone($waId)) {
            $this->redactLateDeletedInboundEvent($providerMessageId);

            return null;
        }

        // Meta retries provider events. Deduplicate before creating a conversation:
        // otherwise a delayed duplicate can create a fresh open conversation after
        // the original conversation has already been closed.
        if (Message::query()->where('provider_message_id', $providerMessageId)->exists()) {
            return null;
        }

        $customer = Customer::query()->where('whatsapp_wa_id', $waId)->lockForUpdate()->first();
        if (! $customer) {
            // Recheck after the customer lookup/lock: a deletion transaction may
            // have committed while this worker waited for the customer row.
            if ($this->hasCompletedDeletionTombstone($waId)) {
                $this->redactLateDeletedInboundEvent($providerMessageId);

                return null;
            }

            // The unique tenant/sender index is the concurrency arbiter when two
            // first messages arrive before either transaction can see a customer.
            // firstOrCreate recovers from that unique-key race and returns the winner.
            $customer = Customer::query()->firstOrCreate(['whatsapp_wa_id' => $waId]);
            $customer = Customer::query()->whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
        }

        $contactName = $payload['_contact_name'] ?? null;
        if (is_string($contactName) && $contactName !== '') {
            $customer->display_name = mb_substr($contactName, 0, 160);
            $customer->save();
        }

        $timestamp = $payload['timestamp'] ?? null;
        $validTimestamp = (is_string($timestamp) && ctype_digit($timestamp)) || (is_int($timestamp) && $timestamp >= 0);
        $sentAt = $validTimestamp
            ? CarbonImmutable::createFromTimestampUTC((int) $timestamp)
            : $receivedAt;

        $conversation = Conversation::query()
            ->where('customer_id', $customer->id)
            ->where('status', 'open')
            ->lockForUpdate()
            ->orderByDesc('last_message_at')
            ->first();

        if (! $conversation) {
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => $sentAt,
            ]);
        }

        $messageType = is_string($payload['type'] ?? null) ? mb_substr($payload['type'], 0, 32) : 'unknown';
        $body = $this->extractInboundBody($messageType, $payload);

        $message = Message::query()->firstOrCreate(
            ['provider_message_id' => $providerMessageId],
            [
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => $messageType,
                'body' => $body,
                'delivery_status' => 'received',
                'metadata' => $payload,
                'sent_at' => $sentAt,
            ],
        );

        // Webhook retries and multiple workers can observe messages out of order.
        // Keep the conversation's activity cursor monotonic even when an older
        // provider timestamp is processed after a newer message.
        $lastMessageAt = $conversation->last_message_at;
        if ($lastMessageAt === null || $sentAt->greaterThan($lastMessageAt)) {
            $conversation->forceFill(['last_message_at' => $sentAt])->save();
        }

        $keyword = is_string($body)
            ? mb_strtoupper(trim((string) preg_replace('/\\s+/u', ' ', $body)))
            : '';
        if (in_array($keyword, ['STOP', 'STOP ALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT'], true)) {
            $customer->forceFill(['whatsapp_opted_out_at' => now(), 'whatsapp_opt_out_keyword' => $keyword])->save();
            AuditEvent::query()->create([
                'tenant_id' => $customer->tenant_id,
                'event' => 'customer.whatsapp_opted_out',
                'subject_type' => Customer::class,
                'subject_id' => $customer->id,
                'metadata' => ['channel' => 'whatsapp', 'source' => 'inbound_keyword', 'keyword' => $keyword],
                'created_at' => now(),
            ]);
            return null;
        }

        if (in_array($keyword, ['START', 'UNSTOP'], true) && $customer->whatsapp_opted_out_at !== null) {
            $customer->forceFill(['whatsapp_opted_out_at' => null, 'whatsapp_opted_in_at' => now(), 'whatsapp_opt_in_keyword' => $keyword])->save();
            AuditEvent::query()->create([
                'tenant_id' => $customer->tenant_id,
                'event' => 'customer.whatsapp_opted_in',
                'subject_type' => Customer::class,
                'subject_id' => $customer->id,
                'metadata' => ['channel' => 'whatsapp', 'source' => 'inbound_keyword', 'keyword' => $keyword],
                'created_at' => now(),
            ]);
            return null;
        }

        // Keep storing inbound history, but never automate while opted out.
        if ($customer->whatsapp_opted_out_at !== null) {
            return null;
        }

        if ($message->wasRecentlyCreated && $messageType === 'text' && is_string($body) && trim($body) !== '') {
            return ['conversation_id' => $conversation->id, 'message_id' => $message->id];
        }

        return null;
    }

    private function hasCompletedDeletionTombstone(string $waId): bool
    {
        $identifierHashes = app(CustomerIdentifierHasher::class)->hashes($waId);

        return CustomerDeletionRequest::query()
            ->whereIn('customer_identifier_hash', $identifierHashes)
            ->where('status', 'completed')
            ->exists();
    }

    private function redactLateDeletedInboundEvent(string $providerMessageId): void
    {
        $event = WebhookEvent::query()->find($this->eventId);
        if (! $event) {
            return;
        }

        $redactedPayload = ['redacted' => true];
        if ($providerMessageId !== '') {
            $redactedPayload['id'] = $providerMessageId;
        }

        $event->forceFill(['payload' => $redactedPayload])->save();
    }

    /**
     * Preserve useful text for text, interactive and captioned media messages.
     * The full encrypted provider payload remains in metadata for media IDs,
     * MIME types, hashes, interactive reply IDs and future media retrieval.
     */
    private function extractInboundBody(string $messageType, array $payload): ?string
    {
        $candidates = match ($messageType) {
            'text' => [data_get($payload, 'text.body')],
            'button' => [data_get($payload, 'button.text'), data_get($payload, 'button.payload')],
            'interactive' => [
                data_get($payload, 'interactive.button_reply.title'),
                data_get($payload, 'interactive.list_reply.title'),
                data_get($payload, 'interactive.nfm_reply.body'),
            ],
            'image', 'video', 'document' => [data_get($payload, $messageType.'.caption')],
            'location' => array_filter([
                data_get($payload, 'location.name'),
                data_get($payload, 'location.address'),
                is_numeric(data_get($payload, 'location.latitude')) && is_numeric(data_get($payload, 'location.longitude'))
                    ? data_get($payload, 'location.latitude').', '.data_get($payload, 'location.longitude')
                    : null,
            ]),
            'contacts' => [data_get($payload, 'contacts.0.name.formatted_name')],
            'reaction' => [data_get($payload, 'reaction.emoji')],
            'order' => [data_get($payload, 'order.product_items.0.product_retailer_id')],
            default => [],
        };

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return mb_substr(trim($candidate), 0, 4000);
            }
        }

        return null;
    }

    private function processMessageStatus(array $payload): void
    {
        $providerMessageId = $payload['id'] ?? null;
        $status = $payload['status'] ?? null;

        if (! is_string($providerMessageId) || ! is_string($status)) {
            return;
        }

        if (! in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }

        $message = Message::query()->where('provider_message_id', $providerMessageId)->lockForUpdate()->first();
        if (! $message) {
            throw new \UnexpectedValueException('Provider status arrived before the outbound message record was committed.');
        }

        // Meta may deliver status webhooks out of order. Delivery progress is monotonic:
        // a late "sent" or "delivered" event must never downgrade a message already read.
        if ($message->direction !== 'outbound') {
            return;
        }

        $current = $message->delivery_status;
        $progress = ['pending' => 0, 'unknown' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

        // A message can be accepted by Meta (sent) and subsequently fail delivery.
        // Preserve delivered/read acknowledgements, but do not discard a later failure
        // merely because the earlier state was sent.
        if ($current === 'failed' || ($status === 'failed' && in_array($current, ['delivered', 'read'], true))) {
            return;
        }

        if ($status !== 'failed' && ($progress[$status] ?? -1) <= ($progress[$current] ?? -1)) {
            return;
        }

        $message->forceFill(['delivery_status' => $status])->save();

        // Proposal "sent" means Meta accepted the API request. Provider delivery
        // callbacks are a separate lifecycle and must be visible in the tenant audit.
        $proposalId = data_get($message->metadata, 'professional_service_proposal_id');
        if (is_string($proposalId) && $proposalId !== '') {
            $proposal = \App\Models\ProfessionalServiceProposal::query()->find($proposalId);
            if ($proposal) {
                $errors = is_array($payload['errors'] ?? null) ? $payload['errors'] : [];
                $firstError = is_array($errors[0] ?? null) ? $errors[0] : [];
                app(\App\Services\ProfessionalServices\ProposalWorkflowService::class)->confirmProviderAcceptance($proposal);

                AuditEvent::query()->create([
                    'tenant_id' => $message->tenant_id,
                    'event' => 'professional_service_proposal.delivery_status_changed',
                    'subject_type' => \App\Models\ProfessionalServiceProposal::class,
                    'subject_id' => $proposal->id,
                    'metadata' => [
                        'delivery_status' => $status,
                        'provider_message_id' => $providerMessageId,
                        'error_code' => isset($firstError['code']) ? (string) $firstError['code'] : null,
                    ],
                    'created_at' => now(),
                ]);
            }
        }

        // Keep the restaurant reservation outbox aligned with Meta's delivery
        // callbacks. "sent" means accepted by Meta; delivered/read are stronger
        // provider acknowledgements. A provider failure remains visible to staff.
        $reservationNotification = RestaurantReservationNotification::query()
            ->where('message_id', $message->id)
            ->first();

        if ($reservationNotification) {
            if (in_array($status, ['sent', 'delivered', 'read'], true)) {
                $reservationNotification->forceFill([
                    'status' => 'sent',
                    'failure_reason' => null,
                ])->save();
            } elseif ($status === 'failed') {
                $reservationNotification->forceFill([
                    'status' => 'needs_staff_action',
                    'failure_reason' => 'whatsapp_provider_delivery_failed',
                ])->save();
            }
        }
    }
}
