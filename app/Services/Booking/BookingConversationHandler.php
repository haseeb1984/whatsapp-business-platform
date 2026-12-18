<?php

namespace App\Services\Booking;

use App\Models\Appointment;
use App\Models\BookingPolicy;
use App\Models\Conversation;
use App\Models\ConversationBookingSession;
use App\Models\Service;
use App\Models\Staff;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingConversationHandler
{
    public function __construct(
        private readonly AppointmentAvailabilityService $availability,
        private readonly AppointmentBookingService $booking,
        private readonly AppointmentLifecycleService $lifecycle,
        private readonly AppointmentRescheduleService $reschedules,
        private readonly AppointmentCalendarOrchestrator $calendar,
    ) {
    }

    public function handle(Conversation $conversation, string $message, string $inboundMessageId): ?string
    {
        $businessType = app(TenantContext::class)->tenant()->business_type;
        if (! in_array($businessType, ['salon_beauty', 'professional_services', 'clinic'], true)) return null;
        $message = trim($message);
        if ($message === '') return null;

        $session = $this->sessionFor($conversation, $message);
        if (! $session) return null;

        if ($session->expires_at->isPast() && in_array($session->state, ['awaiting_reschedule_date', 'awaiting_reschedule_slot'], true)) {
            $session->forceFill([
                'state' => 'hold_created',
                'offered_slots' => null,
                'expires_at' => now()->addDay(),
            ])->save();

            return 'The reschedule request expired. Your existing appointment remains unchanged. Send “reschedule my appointment” to try again.';
        }

        if ($session->expires_at->isPast() && $session->state !== 'hold_created') {
            $session = $this->resetToServiceSelection($conversation, $session);
            return $this->serviceOptions($session);
        }

        if ($this->isPlainCancellationCommand($message)
            && in_array($session->state, ['awaiting_reschedule_date', 'awaiting_reschedule_slot'], true)) {
            $session->forceFill(['state' => 'hold_created', 'offered_slots' => null, 'expires_at' => now()->addDay()])->save();
            return 'The reschedule request has been stopped. Your existing appointment remains unchanged.';
        }

        if ($this->isAppointmentCancellationIntent($message)) return $this->cancelSession($session, $conversation);
        if ($session->state === 'hold_created' && $this->isRescheduleIntent($message)) return $this->beginReschedule($session, $conversation);
        if ($session->state === 'hold_created') return $this->holdStatus($session);

        return match ($session->state) {
            'awaiting_service' => $this->selectService($session, $message),
            'awaiting_date' => $this->selectDate($session, $message),
            'awaiting_staff' => $this->selectStaff($session, $message),
            'awaiting_slot' => $this->selectSlot($conversation, $session, $message, $inboundMessageId),
            'awaiting_reschedule_date' => $this->selectRescheduleDate($session, $message),
            'awaiting_reschedule_slot' => $this->selectRescheduleSlot($session, $message, $inboundMessageId),
            default => 'I could not continue that booking. Send “book” to start again.',
        };
    }

    private function sessionFor(Conversation $conversation, string $message): ?ConversationBookingSession
    {
        return DB::transaction(function () use ($conversation, $message): ?ConversationBookingSession {
            $session = ConversationBookingSession::query()
                ->where('conversation_id', $conversation->id)
                ->lockForUpdate()
                ->first();

            if ($session) {
                $canRestart = in_array($session->state, ['cancelled', 'expired'], true);

                if ($session->state === 'hold_created' && $session->appointment_id) {
                    $appointment = Appointment::query()->whereKey($session->appointment_id)->where('customer_id', $conversation->customer_id)->first();
                    $canRestart = $appointment !== null
                        && (
                            in_array($appointment->status, ['failed', 'expired', 'cancelled'], true)
                            || ($appointment->status === 'confirmed' && $appointment->calendar_sync_status === 'synced')
                        );
                }

                if ($canRestart && $this->isBookingIntent($message)) {
                    return $this->resetToServiceSelection($conversation, $session);
                }

                return $session;
            }

            if (! $this->isBookingIntent($message)) {
                if (! $this->isAppointmentManagementIntent($message)) {
                    return null;
                }

                // Appointment-management commands without an existing session refer to
                // the customer's next upcoming booking, not the furthest booking in
                // their history. This avoids cancelling/rescheduling an older or later
                // appointment simply because it sorts last.
                $appointment = Appointment::query()
                    ->where('customer_id', $conversation->customer_id)
                    ->where('starts_at', '>', now())
                    ->where(function ($query): void {
                        $query->whereIn('status', ['calendar_pending', 'confirmed'])
                            ->orWhere(function ($pendingHold): void {
                                $pendingHold->where('status', 'pending_hold')
                                    ->where('hold_expires_at', '>', now());
                            });
                    })
                    ->orderBy('starts_at')
                    ->first();

                if (! $appointment) {
                    return null;
                }

                return ConversationBookingSession::query()->create([
                    'conversation_id' => $conversation->id,
                    'state' => 'hold_created',
                    'service_id' => $appointment->service_id,
                    'staff_id' => $appointment->staff_id,
                    'appointment_id' => $appointment->id,
                    'expires_at' => now()->addDay(),
                ]);
            }

            $services = Service::query()->where('active', true)->orderBy('name')->limit(10)->get();
            $session = ConversationBookingSession::query()->create([
                'conversation_id' => $conversation->id,
                'state' => 'awaiting_service',
                'offered_services' => $services->pluck('id')->all(),
                'expires_at' => now()->addMinutes(30),
            ]);

            return $session;
        });
    }

    private function isPlainCancellationCommand(string $message): bool
    {
        return preg_match('/^\\s*(cancel|stop|nevermind|never mind)\\s*$/iu', $message) === 1;
    }

    private function isAppointmentManagementIntent(string $message): bool
    {
        return $this->isAppointmentCancellationIntent($message) || $this->isRescheduleIntent($message);
    }

    private function isAppointmentCancellationIntent(string $message): bool
    {
        return $this->isPlainCancellationCommand($message)
            || preg_match('/\\b(cancel|cancell?ation)\\b.{0,35}\\b(appointment|booking|visit)\\b/iu', $message) === 1
            || preg_match('/\\b(appointment|booking|visit)\\b.{0,35}\\b(cancel|cancell?ation)\\b/iu', $message) === 1
            || preg_match('/\\b(meri|mera)\\s+(appointment|booking)\\b.{0,35}\\b(cancel|khatam|mansookh)\\b/iu', $message) === 1
            || preg_match('/(اپائنٹمنٹ.*(منسوخ|کینسل)|بکنگ.*(منسوخ|کینسل))/u', $message) === 1;
    }

    private function isRescheduleIntent(string $message): bool
    {
        return preg_match('/\\b(reschedule|re[- ]?schedule|move|change)\\b.{0,35}\\b(appointment|booking|visit|time)\\b/iu', $message) === 1
            || preg_match('/\\b(appointment|booking|visit)\\b.{0,35}\\b(reschedule|re[- ]?schedule|move|change)\\b/iu', $message) === 1
            || preg_match('/\\b(meri|mera)\\s+(appointment|booking)\\b.{0,45}\\b(time|waqt|date|tareekh)\\b.{0,25}\\b(badal|change|tabdeel)\\b/iu', $message) === 1
            || preg_match('/(اپائنٹمنٹ کا وقت تبدیل|بکنگ کا وقت بدل|وقت تبدیل کرنا)/u', $message) === 1;
    }

    private function isBookingIntent(string $message): bool
    {
        if ($this->isAppointmentManagementIntent($message)) {
            return false;
        }

        if (preg_match('/^\s*(book|booking|appointment|schedule|reserve)\s*$/i', $message) === 1
            || preg_match('/\b(book|reserve|schedule)\s+(an?\s+)?(appointment|slot|visit)\b/i', $message) === 1
            || preg_match('/\b(i want|i need|i would like|i\'d like|can i|could i|please)\b.{0,40}\b(book|booking|appointment|schedule|reserve)\b/i', $message) === 1
            || preg_match('/\b(need|want|looking for)\s+(an?\s+)?appointment\b/i', $message) === 1) {
            return true;
        }

        if (preg_match('/\b(price|pricing|cost|fee|fees|how much|rate|charges|offer|provide|availability)\b/i', $message) === 1) {
            return false;
        }

        if (preg_match('/\b(book|booking|schedule|reserve|appointment|need|want|get)\b|\b(i would like|i\'d like)\b/i', $message) !== 1) {
            return false;
        }

        foreach (Service::query()->where('active', true)->pluck('name') as $serviceName) {
            $name = trim((string) $serviceName);
            if ($name !== '' && preg_match('/\b'.preg_quote($name, '/').'\b/iu', $message) === 1) {
                return true;
            }
        }

        return false;
    }

    private function serviceOptions(ConversationBookingSession $session): string
    {
        $services = Service::query()->whereIn('id', $session->offered_services ?? [])->where('active', true)->orderBy('name')->get();
        if ($services->isEmpty()) {
            return 'Online booking is not configured yet. I will ask a team member to help you.';
        }

        $lines = ['Sure — which service would you like to book?'];
        foreach ($services as $index => $service) {
            $lines[] = ($index + 1).'. '.$service->name.' — '.$service->price_amount.' '.$service->currency;
        }
        $lines[] = 'Reply with the service number.';

        return implode("\n", $lines);
    }

    private function selectService(ConversationBookingSession $session, string $message): string
    {
        $services = Service::query()->whereIn('id', $session->offered_services ?? [])->where('active', true)->orderBy('name')->get();
        $index = $this->choiceIndex($message, $services->count());
        if ($index === null) {
            return $this->serviceOptions($session);
        }

        $service = $services->values()->get($index);
        $session->forceFill([
            'state' => 'awaiting_date',
            'service_id' => $service->id,
            'offered_services' => null,
            'expires_at' => now()->addMinutes(30),
        ])->save();

        return 'You selected '.$service->name.'. What date would you prefer? Please reply in YYYY-MM-DD format.';
    }

    private function selectDate(ConversationBookingSession $session, string $message): string
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $message, app(TenantContext::class)->tenant()->timezone ?: 'UTC');
        if (! $date || $date->format('Y-m-d') !== $message) {
            return 'Please send the date in YYYY-MM-DD format, for example 2026-12-05.';
        }

        $service = Service::query()->where('active', true)->find($session->service_id);
        if (! $service) {
            return $this->resetToServiceSelection($session->conversation, $session) ? $this->serviceOptions($session) : 'Please start your booking again by sending “book”.';
        }

        $staff = Staff::query()->where('active', true)
            ->whereHas('serviceAssignments', fn ($query) => $query->where('service_id', $service->id))
            ->orderBy('name')
            ->limit(10)
            ->get();

        if ($staff->isEmpty()) {
            return 'There are no team members configured for this service yet. Please contact the business directly.';
        }

        $session->forceFill([
            'state' => 'awaiting_staff',
            'local_date' => $date->toDateString(),
            'offered_staff' => $staff->pluck('id')->all(),
            'expires_at' => now()->addMinutes(30),
        ])->save();

        $lines = ['Would you like a particular team member?'];
        $lines[] = '0. Any available team member';
        foreach ($staff as $index => $member) {
            $lines[] = ($index + 1).'. '.$member->name;
        }
        $lines[] = 'Reply with a number.';

        return implode("\n", $lines);
    }

    private function selectStaff(ConversationBookingSession $session, string $message): string
    {
        $staff = Staff::query()->whereIn('id', $session->offered_staff ?? [])->where('active', true)->orderBy('name')->get();
        $choice = strtolower(trim($message));
        if (in_array($choice, ['any', 'anyone', '0'], true)) {
            $staffId = null;
        } else {
            $index = $this->choiceIndex($message, $staff->count());
            if ($index === null) {
                return 'Please choose a team member number, or reply “any” for the first available person.';
            }

            $staffId = $staff->values()->get($index)?->id;
        }

        $session->forceFill([
            'state' => 'awaiting_slot',
            'staff_id' => $staffId,
            'offered_staff' => null,
            'expires_at' => now()->addMinutes(30),
        ])->save();

        return $this->slotOptions($session);
    }

    private function slotOptions(ConversationBookingSession $session): string
    {
        try {
            $slots = $this->availability->availableSlots(
                $session->service_id,
                $session->local_date->format('Y-m-d'),
                $session->staff_id,
            );
        } catch (ValidationException) {
            return 'I could not verify the calendar availability just now. Please try again in a moment.';
        }

        $slots = array_slice($slots, 0, 8);
        if ($slots === []) {
            $session->forceFill([
                'state' => 'awaiting_date',
                'staff_id' => null,
                'offered_slots' => null,
                'expires_at' => now()->addMinutes(30),
            ])->save();

            return 'There are no available times on that date. Please send another date in YYYY-MM-DD format.';
        }

        $session->forceFill([
            'offered_slots' => $slots,
            'expires_at' => now()->addMinutes(30),
        ])->save();

        $lines = ['These times are currently available:'];
        foreach ($slots as $index => $slot) {
            $lines[] = ($index + 1).'. '.$slot['local_start'].'–'.$slot['local_end'].' '.$slot['utc_offset'].' with '.$slot['staff_name'];
        }
        $lines[] = 'Reply with the time number you prefer. Availability will be checked again before a temporary hold is created.';

        return implode("\n", $lines);
    }

    private function selectSlot(Conversation $conversation, ConversationBookingSession $session, string $message, string $inboundMessageId): string
    {
        $slots = $session->offered_slots ?? [];
        $index = $this->choiceIndex($message, count($slots));
        if ($index === null || ! isset($slots[$index])) {
            return 'Please reply with one of the listed time numbers, or send “cancel” to stop.';
        }

        $slot = $slots[$index];
        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $localStart = CarbonImmutable::parse($slot['starts_at'])->setTimezone($timezone);

        try {
            $appointment = $this->booking->createHold(
                $conversation->customer_id,
                $session->service_id,
                $slot['staff_id'],
                $localStart,
                'whatsapp-booking:'.$inboundMessageId,
                'whatsapp',
            );
        } catch (ValidationException) {
            $session->forceFill([
                'state' => 'awaiting_slot',
                'offered_slots' => null,
                'expires_at' => now()->addMinutes(30),
            ])->save();

            return 'That time is no longer available. I will refresh the available times; please send the date again in YYYY-MM-DD format.';
        }

        $session->forceFill([
            'state' => 'hold_created',
            'appointment_id' => $appointment->id,
            'offered_slots' => null,
            'expires_at' => now()->addDay(),
        ])->save();

        $displayTime = $appointment->starts_at->setTimezone($timezone)->format('D, d M Y H:i');
        return 'I have placed a temporary hold for '.$appointment->service_name.' on '.$displayTime.' with '.$slot['staff_name'].'. This is not confirmed yet; the calendar check is in progress. I will share the booking status once the business calendar confirms it.';
    }

    private function beginReschedule(ConversationBookingSession $session, Conversation $conversation): string
    {
        $appointment = Appointment::query()->whereKey($session->appointment_id)
            ->where('customer_id', $conversation->customer_id)->first();
        if (! $appointment || $appointment->status !== 'confirmed') return 'I could not find a confirmed appointment to reschedule. Please ask a team member to help.';
        if ($appointment->calendar_sync_status !== 'synced') return 'Your appointment has an unresolved calendar update. Please wait for the team to finish checking it before requesting another change.';

        $session->forceFill([
            'state' => 'awaiting_reschedule_date',
            'service_id' => $appointment->service_id,
            'staff_id' => $appointment->staff_id,
            'offered_slots' => null,
            'expires_at' => now()->addMinutes(30),
        ])->save();

        return 'What new date would you prefer? Please reply in YYYY-MM-DD format. I will check availability with your current team member.';
    }

    private function selectRescheduleDate(ConversationBookingSession $session, string $message): string
    {
        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $message = trim($message);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $message, $timezone);
        if (! $date || $date->format('Y-m-d') !== $message) return 'Please send the new date in YYYY-MM-DD format, for example 2026-12-25.';

        try {
            $slots = $this->availability->availableSlots($session->service_id, $date->toDateString(), $session->staff_id);
        } catch (ValidationException) {
            return 'I could not verify availability just now. Please try another date in YYYY-MM-DD format.';
        }

        $slots = array_slice($slots, 0, 8);
        if ($slots === []) return 'There are no available times with your current team member on that date. Please send another date in YYYY-MM-DD format.';

        $session->forceFill([
            'state' => 'awaiting_reschedule_slot',
            'local_date' => $date->toDateString(),
            'offered_slots' => $slots,
            'expires_at' => now()->addMinutes(30),
        ])->save();

        $lines = ['These new times are available with your current team member:'];
        foreach ($slots as $index => $slot) $lines[] = ($index + 1).'. '.$slot['local_start'].'–'.$slot['local_end'].' '.$slot['utc_offset'];
        $lines[] = 'Reply with the time number to request the change. Your existing appointment stays in place until Calendar confirms the new time.';
        return implode("\n", $lines);
    }

    private function selectRescheduleSlot(ConversationBookingSession $session, string $message, string $inboundMessageId): string
    {
        $slots = $session->offered_slots ?? [];
        $index = $this->choiceIndex($message, count($slots));
        if ($index === null || ! isset($slots[$index])) return 'Please reply with one of the listed new time numbers, or send “cancel” to stop.';

        $slot = $slots[$index];
        $appointment = Appointment::query()
            ->whereKey($session->appointment_id)
            ->where('customer_id', $session->conversation->customer_id)
            ->where('status', 'confirmed')
            ->where('calendar_sync_status', 'synced')
            ->first();

        if (! $appointment) {
            $session->forceFill(['state' => 'hold_created', 'offered_slots' => null, 'expires_at' => now()->addDay()])->save();
            return 'The appointment changed while you were choosing a new time. Please check its current status with the team before trying again.';
        }

        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $requestedStart = CarbonImmutable::parse($slot['starts_at'])->setTimezone($timezone);
        $idempotencyKey = 'whatsapp-reschedule:'.substr(hash('sha256', $inboundMessageId), 0, 48);

        try {
            $appointment = $this->reschedules->reschedule($session->appointment_id, $requestedStart, $idempotencyKey);
        } catch (\Throwable) {
            $session->forceFill(['state' => 'hold_created', 'offered_slots' => null, 'expires_at' => now()->addDay()])->save();
            return $this->holdStatus($session);
        }

        $session->forceFill(['state' => 'hold_created', 'offered_slots' => null, 'expires_at' => now()->addDay()])->save();
        $displayTime = $appointment->starts_at->setTimezone($timezone)->format('D, d M Y H:i');
        return 'Your appointment has been rescheduled to '.$displayTime.'. The calendar update is confirmed.';
    }

    private function holdStatus(ConversationBookingSession $session): string
    {
        $appointment = Appointment::query()->whereKey($session->appointment_id)->where('customer_id', $session->conversation->customer_id)->first();
        if (! $appointment) return 'I could not find that booking request. Send “book” to start again.';
        if ($appointment->status === 'cancelled') {
            $session->forceFill(['state' => 'cancelled'])->save();
            return 'Your appointment has been cancelled.';
        }
        if ($appointment->status === 'confirmed' && $appointment->calendar_sync_status === 'synced') {
            $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
            return 'Your appointment is confirmed for '.$appointment->starts_at->setTimezone($timezone)->format('D, d M Y H:i').'.';
        }
        if ($appointment->status === 'confirmed' && in_array($appointment->calendar_sync_status, ['pending', 'unknown'], true)) {
            return 'Your appointment change is still being reconciled with the business calendar. Your last confirmed time remains on record.';
        }
        if ($appointment->status === 'confirmed' && $appointment->calendar_sync_status === 'failed') {
            return 'The calendar could not confirm the requested change. Your previously confirmed appointment remains in place. Please ask a team member to help.';
        }
        if (in_array($appointment->status, ['failed', 'expired'], true)) {
            $session->forceFill(['state' => 'cancelled'])->save();
            return 'That booking request was not confirmed. Send “book” if you would like to choose another time.';
        }
        return 'Your appointment request is still being checked against the business calendar. It is not confirmed yet.';
    }

    private function cancelSession(ConversationBookingSession $session, Conversation $conversation): string
    {
        $appointment = $session->appointment_id
            ? Appointment::query()->whereKey($session->appointment_id)->where('customer_id', $conversation->customer_id)->first()
            : null;

        if ($appointment && $appointment->status === 'pending_hold') {
            $this->lifecycle->cancelPendingHold($appointment->id, 'cancelled_by_customer');
        } elseif ($appointment && $appointment->status === 'calendar_pending') {
            return 'The calendar check is already in progress. I cannot safely cancel it automatically; please ask a team member to help.';
        } elseif ($appointment && $appointment->status === 'confirmed') {
            try {
                $this->calendar->cancel($appointment->id);
            } catch (\Throwable) {
                return 'I could not confirm the cancellation with the business calendar. Your appointment has not been marked as cancelled; a team member will need to review it.';
            }
        }

        $session->forceFill(['state' => 'cancelled', 'expires_at' => now()])->save();
        return $appointment && in_array($appointment->status, ['confirmed', 'cancelled'], true)
            ? 'Your confirmed appointment has been cancelled and removed from the business calendar.'
            : 'Your booking request has been cancelled.';
    }

    private function resetToServiceSelection(Conversation $conversation, ConversationBookingSession $session): ConversationBookingSession
    {
        $services = Service::query()->where('active', true)->orderBy('name')->limit(10)->get();
        $session->forceFill([
            'state' => 'awaiting_service',
            'service_id' => null,
            'staff_id' => null,
            'local_date' => null,
            'offered_services' => $services->pluck('id')->all(),
            'offered_staff' => null,
            'offered_slots' => null,
            'appointment_id' => null,
            'expires_at' => now()->addMinutes(30),
        ])->save();

        return $session;
    }

    private function choiceIndex(string $message, int $count): ?int
    {
        if (preg_match('/^\s*(\d{1,2})\s*$/', $message, $matches) !== 1) {
            return null;
        }

        $number = (int) $matches[1];
        if ($number < 1 || $number > $count) {
            return null;
        }

        return $number - 1;
    }
}
