<?php

namespace App\Jobs;

use App\Enums\MessageActor;
use App\Models\Appointment;
use App\Models\ConversationNote;
use App\Models\ProfessionalServiceLead;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Booking\AppointmentCalendarOrchestrator;
use App\Services\Booking\BookingConversationHandler;
use App\Services\Commerce\CommerceConversationHandler;
use App\Services\Restaurant\RestaurantReservationConversationHandler;
use App\Services\ProfessionalServices\LeadQualificationService;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Services\Billing\FeatureEntitlement;
use App\Services\Billing\SubscriptionEntitlement;
use App\Services\Messaging\WhatsAppMessageService;
use App\Services\Messaging\ConversationNotificationService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessBookingConversationReply implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $conversationId,
        public readonly string $inboundMessageId,
    ) {
    }

    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(
        BookingConversationHandler $booking,
        CommerceConversationHandler $commerce,
        RestaurantReservationConversationHandler $restaurantReservations,
        AppointmentCalendarOrchestrator $calendar,
        WhatsAppMessageService $messenger,
    ): void {
        TenantContext::runForTenant($this->tenantId, function () use ($booking, $commerce, $restaurantReservations, $calendar, $messenger): void {
            $tenant = app(TenantContext::class)->tenant();
            $entitlements = app(FeatureEntitlement::class);
            if (! app(SubscriptionEntitlement::class)->hasPaidAccess($tenant)) {
                return;
            }

            $context = DB::transaction(function (): ?array {
                $conversation = Conversation::query()->lockForUpdate()->find($this->conversationId);
                if (! $conversation || $conversation->status !== 'open'
                    || ! in_array($conversation->automation_state, ['AUTO_ACTIVE', 'WAITING_FOR_STAFF'], true)) {
                    return null;
                }

                $inbound = Message::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('direction', 'inbound')
                    ->whereKey($this->inboundMessageId)
                    ->first();

                $latest = Message::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('direction', 'inbound')
                    ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                    ->orderByDesc('created_at')
                    ->first();

                if (! $inbound || $latest?->id !== $inbound->id || $inbound->message_type !== 'text' || ! is_string($inbound->body)) {
                    return null;
                }

                return ['conversation' => $conversation, 'inbound' => $inbound];
            });

            if (! $context) {
                return;
            }

            if ($context['conversation']->automation_state === 'WAITING_FOR_STAFF' && $entitlements->allows($tenant, 'professional_leads')) {
                $this->handleProfessionalProposalDecision(
                    $context['conversation'],
                    $context['inbound']->body,
                );

                return;
            }

            if (app(TenantContext::class)->tenant()->business_type === 'clinic'
                && $this->requiresClinicalHandover($context['inbound']->body)) {
                $conversation = DB::transaction(function () use ($context): ?Conversation {
                    $conversation = Conversation::query()->lockForUpdate()->find($context['conversation']->id);
                    if (! $conversation || $conversation->status !== 'open' || $conversation->automation_state !== 'AUTO_ACTIVE') {
                        return null;
                    }

                    $conversation->forceFill([
                        'automation_state' => 'WAITING_FOR_STAFF',
                        'handover_requested_at' => now(),
                        'handover_reason' => 'Clinic safety escalation — staff review required',
                    ])->save();

                    return $conversation;
                });

                if ($conversation) {
                    app(ConversationNotificationService::class)->handover($conversation->id);
                    $messenger->sendText(
                        $conversation,
                        $this->clinicalSafetyReply($context['inbound']->body),
                        MessageActor::Automation,
                        $this->inboundMessageId,
                    );
                }

                return;
            }

            if (app(TenantContext::class)->tenant()->business_type === 'salon_beauty'
                && $this->requiresSalonWalkInHandover($context['inbound']->body)) {
                $conversation = DB::transaction(function () use ($context): ?Conversation {
                    $conversation = Conversation::query()->lockForUpdate()->find($context['conversation']->id);
                    if (! $conversation || $conversation->status !== 'open' || $conversation->automation_state !== 'AUTO_ACTIVE') {
                        return null;
                    }

                    ConversationNote::query()->create([
                        'conversation_id' => $conversation->id,
                        'created_by_user_id' => null,
                        'body' => 'Customer requested a salon walk-in. Staff must confirm current staff, chair and service availability. No walk-in slot was confirmed automatically.',
                    ]);
                    $conversation->forceFill([
                        'automation_state' => 'WAITING_FOR_STAFF',
                        'handover_requested_at' => now(),
                        'handover_reason' => 'Salon walk-in request — real-time availability confirmation required',
                    ])->save();

                    return $conversation;
                });

                if ($conversation) {
                    app(ConversationNotificationService::class)->handover($conversation->id);
                    $messenger->sendText(
                        $conversation,
                        'I have forwarded your walk-in request to the salon team. They must confirm staff and chair availability before you come in; this is not a confirmed appointment.',
                        MessageActor::Automation,
                        $this->inboundMessageId,
                    );
                }

                return;
            }

            if ($tenant->business_type === 'restaurant' && $entitlements->allows($tenant, 'restaurant_operations')
                && $this->requiresRestaurantDineInHandover($context['inbound']->body)) {
                $conversation = DB::transaction(function () use ($context): ?Conversation {
                    $conversation = Conversation::query()->lockForUpdate()->find($context['conversation']->id);
                    if (! $conversation || $conversation->status !== 'open' || $conversation->automation_state !== 'AUTO_ACTIVE') {
                        return null;
                    }

                    ConversationNote::query()->create([
                        'conversation_id' => $conversation->id,
                        'created_by_user_id' => null,
                        'body' => 'Customer requested dine-in service. Staff must confirm table availability and take/associate the dine-in order. No table or dine-in order was created automatically.',
                    ]);
                    $conversation->forceFill([
                        'automation_state' => 'WAITING_FOR_STAFF',
                        'handover_requested_at' => now(),
                        'handover_reason' => 'Restaurant dine-in request — table and order handling required',
                    ])->save();

                    return $conversation;
                });

                if ($conversation) {
                    app(ConversationNotificationService::class)->handover($conversation->id);
                    $messenger->sendText(
                        $conversation,
                        'I have forwarded your dine-in request to the restaurant team. They will confirm table availability and help place the dine-in order; no table or order has been created yet.',
                        MessageActor::Automation,
                        $this->inboundMessageId,
                    );
                }

                return;
            }

            if ($tenant->business_type === 'restaurant' && $entitlements->allows($tenant, 'restaurant_operations')) {
                $reservationReply = $restaurantReservations->handle(
                    $context['conversation'],
                    $context['inbound']->body,
                    $context['inbound']->id,
                );

                if ($reservationReply !== null) {
                    $messenger->sendText(
                        $context['conversation'],
                        $reservationReply,
                        MessageActor::Automation,
                        $this->inboundMessageId,
                    );

                    return;
                }
            }

            if ($tenant->business_type === 'professional_services' && $entitlements->allows($tenant, 'professional_leads')
                && $this->requiresQuoteHandover($context['inbound']->body)) {
                app(LeadQualificationService::class)->captureQuoteRequest(
                    $context['conversation'],
                    $context['inbound']->body,
                    $this->inboundMessageId,
                );
                $conversation = DB::transaction(function () use ($context): ?Conversation {
                    $conversation = Conversation::query()->lockForUpdate()->find($context['conversation']->id);
                    if (! $conversation || $conversation->status !== 'open' || $conversation->automation_state !== 'AUTO_ACTIVE') {
                        return null;
                    }

                    ConversationNote::query()->create([
                        'conversation_id' => $conversation->id,
                        'created_by_user_id' => null,
                        'body' => 'Customer requested a project quotation or proposal. Manual scope review is required. No price, delivery date or project commitment was promised automatically.',
                    ]);
                    $conversation->forceFill([
                        'automation_state' => 'WAITING_FOR_STAFF',
                        'handover_requested_at' => now(),
                        'handover_reason' => 'Project quotation request — staff scoping required',
                    ])->save();

                    return $conversation;
                });

                if ($conversation) {
                    app(ConversationNotificationService::class)->handover($conversation->id);
                    $messenger->sendText(
                        $conversation,
                        'I have passed your project quotation request to our team. They will review the requirements with you before confirming any price or delivery timeline.',
                        MessageActor::Automation,
                        $this->inboundMessageId,
                    );
                }

                return;
            }

            $reply = $entitlements->allows($tenant, 'commerce')
                ? $commerce->handle(
                    $context['conversation'],
                    $context['inbound']->body,
                    $context['inbound']->id,
                )
                : null;

            // Calendar confirmation is a booking-only side effect. A retail
            // commerce reply must never confirm or rewrite an unrelated
            // pending appointment in the same conversation.
            $handledByBooking = false;
            if ($reply === null
                && $entitlements->allows($tenant, 'appointments')
                && $entitlements->allows($tenant, 'google_calendar')) {
                $reply = $booking->handle(
                    $context['conversation'],
                    $context['inbound']->body,
                    $context['inbound']->id,
                );
                $handledByBooking = $reply !== null;
            }

            if ($reply === null) {
                GenerateAutomatedFaqReply::dispatch(
                    $this->tenantId,
                    $this->conversationId,
                    $this->inboundMessageId,
                );

                return;
            }

            $session = $context['conversation']->bookingSession()->first();
            $appointment = $session?->appointment_id
                ? Appointment::query()->find($session->appointment_id)
                : null;

            if ($handledByBooking && $appointment && $appointment->status === 'pending_hold') {
                try {
                    $calendar->confirm($appointment->id);
                } catch (Throwable) {
                    // The lifecycle records definite failures or ambiguous outcomes.
                    // The customer-facing status below is re-read from persisted state.
                }

                $reply = $booking->handle(
                    $context['conversation'],
                    $context['inbound']->body,
                    $context['inbound']->id,
                ) ?? $reply;
            }

            $messenger->sendText(
                $context['conversation'],
                $reply,
                MessageActor::Automation,
                $this->inboundMessageId,
            );
        });
    }
    private function handleProfessionalProposalDecision(Conversation $conversation, string $message): void
    {
        $normalized = mb_strtolower(trim($message));
        $accept = preg_match('/\\b(i\\s+)?(accept|approve)\\s+(this\\s+)?(proposal|quote|quotation)\\b/u', $normalized) === 1
            || preg_match('/\\b(i\\s+)?agree\\s+to\\s+(this\\s+)?(proposal|quote|quotation)\\b/u', $normalized) === 1
            || preg_match('/(میں\\s*(یہ\\s*)?(تجویز|کوٹیشن)\\s*(قبول|منظور)\\s*کرتا|میں\\s*(یہ\\s*)?(تجویز|کوٹیشن)\\s*(قبول|منظور)\\s*کرتی)/u', $message) === 1;
        $decline = preg_match('/\\b(i\\s+)?(decline|reject)\\s+(this\\s+)?(proposal|quote|quotation)\\b/u', $normalized) === 1
            || preg_match('/\\b(i\\s+)?do\\s+not\\s+accept\\s+(this\\s+)?(proposal|quote|quotation)\\b/u', $normalized) === 1
            || preg_match('/(میں\\s*(یہ\\s*)?(تجویز|کوٹیشن)\\s*(مسترد|رد)\\s*کرتا|میں\\s*(یہ\\s*)?(تجویز|کوٹیشن)\\s*(مسترد|رد)\\s*کرتی)/u', $message) === 1;

        if ($accept === $decline) {
            return;
        }

        $result = DB::transaction(function () use ($conversation, $accept): ?array {
            $lead = ProfessionalServiceLead::query()
                ->where('conversation_id', $conversation->id)
                ->first();

            if (! $lead) {
                return null;
            }

            if (in_array($lead->status, ['converted', 'lost'], true)) {
                ConversationNote::query()->create([
                    'conversation_id' => $conversation->id,
                    'created_by_user_id' => null,
                    'body' => 'Customer replied to a proposal after the lead was already closed. Staff must review the request; no proposal was changed.',
                ]);

                return ['notify' => true, 'status' => 'lead_closed'];
            }

            $decisionProposals = $lead->proposals()
                ->whereIn('status', ['sent', 'delivery_unknown'])
                ->lockForUpdate()
                ->get();

            if ($decisionProposals->count() > 1) {
                ConversationNote::query()->create([
                    'conversation_id' => $conversation->id,
                    'created_by_user_id' => null,
                    'body' => 'Customer sent a proposal acceptance/decline response while multiple proposal revisions may have reached them. Staff must clarify which revision the customer means; no proposal was changed.',
                ]);

                return ['notify' => true, 'status' => 'ambiguous'];
            }

            if ($decisionProposals->isEmpty()) {
                return null;
            }

            $proposal = $decisionProposals->first();
            if ($proposal->status !== 'sent') {
                ConversationNote::query()->create([
                    'conversation_id' => $conversation->id,
                    'created_by_user_id' => null,
                    'body' => 'Customer replied to a proposal whose WhatsApp delivery outcome is unknown. Staff must reconcile delivery before recording acceptance or decline; no proposal was changed.',
                ]);

                return ['notify' => true, 'status' => 'delivery_unknown'];
            }
            $updated = $accept
                ? app(ProposalWorkflowService::class)->accept($proposal)
                : app(ProposalWorkflowService::class)->decline($proposal);

            $outcome = $updated->status;
            ConversationNote::query()->create([
                'conversation_id' => $conversation->id,
                'created_by_user_id' => null,
                'body' => $outcome === 'expired'
                    ? 'Customer attempted to accept proposal revision '.$proposal->revision.', but the offer had expired. Staff follow-up is required.'
                    : 'Customer '.($outcome === 'accepted' ? 'accepted' : 'declined').' proposal revision '.$proposal->revision.' via WhatsApp. Staff follow-up is required.',
            ]);

            return ['notify' => true, 'status' => $outcome];
        });

        if ($result && $result['notify']) {
            app(ConversationNotificationService::class)->handover($conversation->id);
        }
    }

    private function requiresSalonWalkInHandover(string $message): bool
    {
        return preg_match('/\\b(walk[- ]?in|walk[- ]?in appointment|do you accept walk ins|can i come now|come in now)\\b/iu', $message) === 1
            || preg_match('/\\b(abhi aa sakta|abhi aa sakti|walk in appointment chahiye|walk in karna)\\b/iu', $message) === 1
            || preg_match('/(بغیر اپائنٹمنٹ|واک اِن|ابھی آ سکتا|ابھی آ سکتی)/u', $message) === 1;
    }

    private function requiresRestaurantDineInHandover(string $message): bool
    {
        if ($this->requiresRestaurantReservationHandover($message)) {
            return false;
        }

        return preg_match('/\\b(dine[- ]?in|eat here|sit[- ]?down|table service|order at (the )?table)\\b/iu', $message) === 1
            || preg_match('/\\b(yahin khana|restaurant mein khana|table par order)\\b/iu', $message) === 1
            || preg_match('/(یہیں کھانا|وہیں کھانا|ٹیبل پر آرڈر)/u', $message) === 1;
    }

    private function requiresRestaurantReservationHandover(string $message): bool
    {
        return preg_match('/\\b(table reservation|reserve a table|book a table|table booking|reserve seats|dine[- ]in reservation|table for \\d+)\\b/iu', $message) === 1
            || preg_match('/\\b(table reserve karna|table book karna|table chahiye|mez reserve|mez book)\\b/iu', $message) === 1
            || preg_match('/(ٹیبل ریزرو|میز بک|میز ریزرو|ٹیبل بک)/u', $message) === 1;
    }

    private function requiresQuoteHandover(string $message): bool
    {
        return preg_match('/\\b(quote|quotation|estimate|proposal|tender|rfp|cost estimate|price estimate|project pricing)\\b/i', $message) === 1
            || preg_match('/\\b(quotation chahiye|estimate chahiye|project ka quote|proposal bana dein|quote bana dein)\\b/iu', $message) === 1
            || preg_match('/(کوٹیشن|تخمینہ|پروجیکٹ کی قیمت|پروپوزل|ٹینڈر)/u', $message) === 1;
    }

    private function requiresClinicalHandover(string $message): bool
    {
        $patterns = [
            '/\\b(chest pain|difficulty breathing|shortness of breath|cannot breathe|can.t breathe|unconscious|heavy bleeding|severe bleeding|stroke|heart attack|seizure)\\b/i',
            '/\\b(saans nahi aa rahi|saans lene mein mushkil|seene mein shadeed dard|seene mein dard|behosh|shadeed bleeding)\\b/iu',
            '/(سانس نہیں آ رہی|سانس لینے میں دشواری|سینے میں شدید درد|بے ہوش|شدید خون بہنا|فالج|دل کا دورہ)/u',
            '/\\b(symptom|diagnos|medicine|medication|prescription|dosage|dose|test result|lab report|treatment advice|blood pressure|blood sugar)\\b/i',
            '/\\b(what should i take|which medicine|can i take|meri dawa|kaunsi dawa|dawai bata|ilaj bata|report samjha)\\b/iu',
            '/(علامات|تشخیص|دوا بتائیں|کون سی دوا|نسخہ|ٹیسٹ رپورٹ|علاج بتائیں|بلڈ پریشر|شوگر لیول)/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message) === 1) {
                return true;
            }
        }

        return false;
    }

    private function clinicalSafetyReply(string $message): string
    {
        if (preg_match('/\\b(chest pain|difficulty breathing|shortness of breath|cannot breathe|can.t breathe|unconscious|heavy bleeding|severe bleeding|stroke|heart attack|seizure)\\b|سانس نہیں آ رہی|سینے میں شدید درد|بے ہوش|شدید خون بہنا/iu', $message) === 1) {
            return 'This may need urgent medical attention. Please contact your local emergency services or go to the nearest emergency department now; do not wait for a WhatsApp reply. I have asked the clinic team to review this conversation.';
        }

        return 'I cannot provide a diagnosis, treatment or medication advice here. Please avoid sharing medical records or sensitive health details in this chat. I have asked the clinic team to assist you through its approved process.';
    }

}
