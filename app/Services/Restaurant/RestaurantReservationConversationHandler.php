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
        if ($message === '') {
            return null;
        }

        $session = DB::transaction(function () use ($conversation, $message): ?RestaurantReservationSession {
            $session = RestaurantReservationSession::query()
                ->where('conversation_id', $conversation->id)
                ->lockForUpdate()
                ->first();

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

                    return $session;
                }

                if ($session->expires_at->isPast() && $session->state !== 'request_created') {
                    $session->forceFill([
                        'state' => 'awaiting_party_size',
                        'party_size' => null,
                        'local_date' => null,
                        'local_time' => null,
                        'reservation_id' => null,
                        'expires_at' => now()->addMinutes(30),
                    ])->save();
                    return $session;
                }

                return $session;
            }

            if (! $this->isReservationIntent($message)) {
                return null;
            }

            return RestaurantReservationSession::query()->create([
                'conversation_id' => $conversation->id,
                'state' => 'awaiting_party_size',
                'expires_at' => now()->addMinutes(30),
            ]);
        });

        if (! $session) {
            return null;
        }

        if (preg_match('/^\s*(cancel|stop|cancel reservation)\s*$/iu', $message) === 1) {
            if ($session->reservation_id) {
                $this->reservations->cancel($session->reservation_id);
            }
            $session->forceFill(['state' => 'cancelled', 'expires_at' => now()->addDay()])->save();

            return 'Your table reservation request has been cancelled. Send “book a table” if you need a new request.';
        }

        if ($session->state === 'request_created') {
            $reservation = $session->reservation_id
                ? RestaurantReservation::query()->find($session->reservation_id)
                : null;
            if (! $reservation) {
                return 'I could not find the reservation request. Send “book a table” to start again.';
            }

            return $reservation->status === 'confirmed'
                ? 'Your table reservation is confirmed. We look forward to welcoming you.'
                : (in_array($reservation->status, ['cancelled', 'expired'], true)
                    ? 'This table reservation request has expired or was cancelled. Send “book a table” to make a new request.'
                    : 'Your table request has been sent to the restaurant team. It is not confirmed yet; the team will confirm it with you.');
        }

        if ($session->state === 'awaiting_party_size') {
            $partySize = $this->extractPartySize($message);
            if ($partySize === null || $partySize < 1 || $partySize > 50) {
                return 'How many guests will be joining? Please reply with a number from 1 to 50.';
            }

            $session->forceFill([
                'party_size' => $partySize,
                'state' => 'awaiting_date',
                'expires_at' => now()->addMinutes(30),
            ])->save();

            return 'Thanks. What date would you like? Please reply in YYYY-MM-DD format.';
        }

        if ($session->state === 'awaiting_date') {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $message, app(TenantContext::class)->tenant()->timezone ?: 'UTC');
            if (! $date || $date->format('Y-m-d') !== $message) {
                return 'Please send the date in YYYY-MM-DD format, for example 2026-12-10.';
            }
            $session->forceFill([
                'local_date' => $date->toDateString(),
                'state' => 'awaiting_time',
                'expires_at' => now()->addMinutes(30),
            ])->save();

            return 'What time would you prefer? Please use 24-hour format HH:MM, for example 19:30.';
        }

        if ($session->state === 'awaiting_time') {
            if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $message) === 1) {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $message, app(TenantContext::class)->tenant()->timezone ?: 'UTC');
                if ($date && $date->format('Y-m-d') === $message) {
                    $session->forceFill(['local_date' => $date->toDateString(), 'expires_at' => now()->addMinutes(30)])->save();

                    return 'Date updated. What time would you prefer? Please use 24-hour format HH:MM, for example 19:30.';
                }
            }

            if (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', $message) !== 1) {
                return 'Please send the time in 24-hour HH:MM format, for example 19:30.';
            }

            $localDateTime = $session->local_date->format('Y-m-d').' '.$message;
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
                    return 'That time is unavailable or outside restaurant hours. Please send another time in HH:MM format, or send a new date in YYYY-MM-DD format.';
                }

                return 'I could not create the reservation request. Please check the details and try again.';
            }

            $session->forceFill([
                'reservation_id' => $reservation->id,
                'state' => 'request_created',
                'expires_at' => now()->addDays(2),
            ])->save();

            return 'Your table request for '.$session->party_size.' guests on '.$session->local_date->format('D, d M Y').' at '.$message.' has been sent to the restaurant team. It is not confirmed yet; we will confirm after the team reviews table availability.';
        }

        return 'To start a table request, send “book a table”.';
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
