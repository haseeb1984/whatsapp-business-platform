<?php

namespace App\Services\Restaurant;

use App\Models\Conversation;
use App\Models\RestaurantReservation;
use App\Models\RestaurantReservationSession;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RestaurantReservationConversationHandler
{
    public function __construct(private readonly RestaurantReservationService $reservations)
    {
    }

    public function handle(Conversation $conversation, string $message, string $inboundMessageId): ?string
    {
        if (app(TenantContext::class)->tenant()->business_type !== 'restaurant') {
            return null;
        }

        $message = trim($message);
        if ($message === '' || $inboundMessageId === '') {
            return null;
        }

        // Keep the session lock for the complete state transition. If the queue
        // retries after the state was saved but before the WhatsApp reply was
        // persisted, the same inbound message must receive the same reply.
        return DB::transaction(function () use ($conversation, $message, $inboundMessageId): ?string {
            $session = RestaurantReservationSession::query()
                ->where('conversation_id', $conversation->id)
                ->lockForUpdate()
                ->first();

            if ($session && $session->last_inbound_message_id === $inboundMessageId) {
                return $session->last_reply;
            }

            if ($session) {
                $linkedReservation = $session->reservation_id
                    ? RestaurantReservation::query()->find($session->reservation_id)
                    : null;
                if ($linkedReservation
                    && $linkedReservation->status === 'pending_confirmation'
                    && $linkedReservation->hold_expires_at
                    && $linkedReservation->hold_expires_at->lessThanOrEqualTo(CarbonImmutable::now())) {
                    $linkedReservation->forceFill(['status' => 'expired'])->save();
                }
                $canRestart = in_array($session->state, ['cancelled', 'expired'], true)
                    || ($linkedReservation !== null && in_array($linkedReservation->status, ['cancelled', 'expired'], true));
                if ($canRestart && $this->isReservationIntent($message)) {
                    $session->forceFill([
                        'state' => 'awaiting_party_size',
                        'party_size' => null,
                        'local_date' => null,
                        'local_time' => null,
                        'reservation_id' => null,
                        'expires_at' => now()->addMinutes(30),
                    ])->save();
                } elseif ($session->expires_at->isPast() && $session->state !== 'request_created') {
                    $session->forceFill([
                        'state' => 'awaiting_party_size',
                        'party_size' => null,
                        'local_date' => null,
                        'local_time' => null,
                        'reservation_id' => null,
                        'expires_at' => now()->addMinutes(30),
                    ])->save();
                }
            } elseif ($this->isReservationIntent($message)) {
                $session = RestaurantReservationSession::query()->create([
                    'conversation_id' => $conversation->id,
                    'state' => 'awaiting_party_size',
                    'expires_at' => now()->addMinutes(30),
                ]);
            }

            if (! $session) {
                return null;
            }

            if (preg_match('/^\s*(cancel|stop|cancel reservation)\s*$/iu', $message) === 1) {
                if ($session->reservation_id) {
                    $this->reservations->cancel($session->reservation_id);
                }
                $session->forceFill(['state' => 'cancelled', 'expires_at' => now()->addDay()])->save();

                return $this->rememberReply($session, $inboundMessageId, 'Your table reservation request has been cancelled. Send “book a table” if you need a new request.');
            }

            if ($session->state === 'request_created') {
                $reservation = $session->reservation_id
                    ? RestaurantReservation::query()->find($session->reservation_id)
                    : null;
                if (! $reservation) {
                    return $this->rememberReply($session, $inboundMessageId, 'I could not find the reservation request. Send “book a table” to start again.');
                }

                $reply = $reservation->status === 'confirmed'
                    ? 'Your table reservation is confirmed. We look forward to welcoming you.'
                    : (in_array($reservation->status, ['cancelled', 'expired'], true)
                        ? 'This table reservation request has expired or was cancelled. Send “book a table” to make a new request.'
                        : 'Your table request has been sent to the restaurant team. It is not confirmed yet; the team will confirm it with you.');

                return $this->rememberReply($session, $inboundMessageId, $reply);
            }

            if ($session->state === 'awaiting_party_size') {
                $partySize = $this->extractPartySize($message);
                if ($partySize === null || $partySize < 1 || $partySize > 50) {
                    return $this->rememberReply($session, $inboundMessageId, 'How many guests will be joining? Please reply with a number from 1 to 50.');
                }

                $session->forceFill([
                    'party_size' => $partySize,
                    'state' => 'awaiting_date',
                    'expires_at' => now()->addMinutes(30),
                ])->save();

                return $this->rememberReply($session, $inboundMessageId, 'Thanks. What date would you like? Please reply in YYYY-MM-DD format.');
            }

            if ($session->state === 'awaiting_date') {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $message, app(TenantContext::class)->tenant()->timezone ?: 'UTC');
                if (! $date || $date->format('Y-m-d') !== $message) {
                    return $this->rememberReply($session, $inboundMessageId, 'Please send the date in YYYY-MM-DD format, for example 2026-12-10.');
                }
                $session->forceFill([
                    'local_date' => $date->toDateString(),
                    'state' => 'awaiting_time',
                    'expires_at' => now()->addMinutes(30),
                ])->save();

                $slots = $this->reservations->suggestSlots($session->local_date->format('Y-m-d'), (int) $session->party_size);
                if ($slots === []) {
                    return $this->rememberReply($session, $inboundMessageId, 'There are no available table times on that date. Please send another date in YYYY-MM-DD format.');
                }

                $lines = ['These table times are currently available for '.$session->party_size.' guests:'];
                foreach (array_slice($slots, 0, 5) as $index => $slot) {
                    $lines[] = ($index + 1).'. '.$slot['starts_at'];
                }
                $lines[] = 'Reply with the option number to request that time. Availability is checked again before a temporary hold is created.';

                return $this->rememberReply($session, $inboundMessageId, implode("\n", $lines));
            }

            if ($session->state === 'awaiting_time') {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $message) === 1) {
                    $date = CarbonImmutable::createFromFormat('!Y-m-d', $message, app(TenantContext::class)->tenant()->timezone ?: 'UTC');
                    if ($date && $date->format('Y-m-d') === $message) {
                        $session->forceFill(['local_date' => $date->toDateString(), 'expires_at' => now()->addMinutes(30)])->save();
                        $slots = $this->reservations->suggestSlots($date->format('Y-m-d'), (int) $session->party_size);
                        if ($slots === []) {
                            return $this->rememberReply($session, $inboundMessageId, 'There are no available table times on that date. Please send another date in YYYY-MM-DD format.');
                        }
                        $lines = ['These table times are currently available for '.$session->party_size.' guests:'];
                        foreach (array_slice($slots, 0, 5) as $index => $slot) {
                            $lines[] = ($index + 1).'. '.$slot['starts_at'];
                        }
                        $lines[] = 'Reply with the option number to request that time. Availability is checked again before a temporary hold is created.';

                        return $this->rememberReply($session, $inboundMessageId, implode("\n", $lines));
                    }
                }

                $slots = array_slice($this->reservations->suggestSlots($session->local_date->format('Y-m-d'), (int) $session->party_size), 0, 5);
                $selectedSlot = null;

                if (preg_match('/^[1-5]$/D', $message) === 1) {
                    $selectedSlot = $slots[((int) $message) - 1] ?? null;
                } elseif (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', $message) === 1) {
                    foreach ($slots as $slot) {
                        if (str_ends_with($slot['starts_at'], ' '.$message)) {
                            $selectedSlot = $slot;
                            break;
                        }
                    }
                }

                if (! $selectedSlot) {
                    if ($slots === []) {
                        return $this->rememberReply($session, $inboundMessageId, 'There are no available table times left on that date. Please send another date in YYYY-MM-DD format.');
                    }
                    $lines = ['Please choose one of the currently available options:'];
                    foreach ($slots as $index => $slot) {
                        $lines[] = ($index + 1).'. '.$slot['starts_at'];
                    }

                    return $this->rememberReply($session, $inboundMessageId, implode("\n", $lines));
                }

                $localDateTime = $selectedSlot['starts_at'];
                try {
                    $reservation = $this->reservations->requestReservation(
                        $conversation->customer_id,
                        $localDateTime,
                        (int) $session->party_size,
                        'whatsapp-reservation:'.$inboundMessageId,
                        'whatsapp',
                    );
                } catch (ValidationException $exception) {
                    $errors = $exception->errors();
                    if (isset($errors['starts_at'])) {
                        $freshSlots = $this->reservations->suggestSlots($session->local_date->format('Y-m-d'), (int) $session->party_size);
                        if ($freshSlots === []) {
                            return $this->rememberReply($session, $inboundMessageId, 'That time was just taken and no other times are available on this date. Please send another date in YYYY-MM-DD format.');
                        }
                        $lines = ['That time is no longer available. Please choose another option:'];
                        foreach (array_slice($freshSlots, 0, 5) as $index => $slot) {
                            $lines[] = ($index + 1).'. '.$slot['starts_at'];
                        }

                        return $this->rememberReply($session, $inboundMessageId, implode("\n", $lines));
                    }

                    return $this->rememberReply($session, $inboundMessageId, 'I could not create the reservation request. Please check the details and try again.');
                }

                $session->forceFill([
                    'reservation_id' => $reservation->id,
                    'local_time' => CarbonImmutable::parse($localDateTime, app(TenantContext::class)->tenant()->timezone ?: 'UTC')->format('H:i'),
                    'state' => 'request_created',
                    'expires_at' => now()->addDays(2),
                ])->save();

                $reply = 'Your table request for '.$session->party_size.' guests on '.$session->local_date->format('D, d M Y').' at '.substr($localDateTime, 11, 5).' has been sent to the restaurant team. It is not confirmed yet; we will confirm after the team reviews table availability.';

                return $this->rememberReply($session, $inboundMessageId, $reply);
            }

            return $this->rememberReply($session, $inboundMessageId, 'To start a table request, send “book a table”.');
        }, 3);
    }

    private function rememberReply(RestaurantReservationSession $session, string $inboundMessageId, string $reply): string
    {
        $session->forceFill([
            'last_inbound_message_id' => $inboundMessageId,
            'last_reply' => $reply,
        ])->save();

        return $reply;
    }

    private function extractPartySize(string $message): ?int
    {
        if (preg_match('/^\\s*([1-9][0-9]?)\\s*$/u', $message, $match) === 1) {
            return (int) $match[1];
        }

        if (preg_match('/\\b(?:table|reservation|booking)\\s+(?:for|of)\\s+([1-9][0-9]?)\\b/iu', $message, $match) === 1
            || preg_match('/\\b([1-9][0-9]?)\\s+(?:guests?|people|persons?|seats?|logon?|afrad|banday|bandon)\\b/iu', $message, $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }

    private function isReservationIntent(string $message): bool
    {
        return preg_match('/\\b(table reservation|reserve (?:a )?table|book (?:a )?table|table booking|reserve seats|dine[- ]in reservation|table for [1-9][0-9]?)\\b/iu', $message) === 1
            || preg_match('/\\b(table reserve karna|table book karna|table chahiye|mez reserve|mez book|table booking)\\b/iu', $message) === 1
            || preg_match('/\\b(?:table|mez)\\b.{0,40}\\b(chahiye|book|reserve|karwa|karna)\\b/iu', $message) === 1
            || preg_match('/\\b[1-9][0-9]?\\s+(?:logon|afrad|bandon)\\s+(?:ke liye|kay liye)\\s+(?:table|mez)\\b/iu', $message) === 1
            || preg_match('/(ٹیبل ریزرو|میز بک|میز ریزرو|ٹیبل بک|ٹیبل چاہیے|میز چاہیے)/u', $message) === 1;
    }
}
