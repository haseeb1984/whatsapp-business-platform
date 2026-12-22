<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Appointment;
use App\Models\Staff;
use App\Services\Booking\AppointmentAvailabilityService;
use App\Services\Booking\AppointmentCalendarOrchestrator;
use App\Services\Booking\AppointmentRescheduleService;
use Carbon\CarbonImmutable;
use Mockery;
use App\Models\ConversationBookingSession;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\BookingConversationHandler;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingConversationHandlerTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_intent_starts_a_tenant_scoped_service_selection_session(): void
    {
        [$tenant, $conversation] = $this->conversation('booking-start');

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'I want to book an appointment',
            'wamid.booking-start',
        ));

        $this->assertStringContainsString('which service would you like to book', strtolower($reply));
        $this->assertStringContainsString('Consultation', $reply);

        $session = TenantContext::runForTenant($tenant->id, fn () => ConversationBookingSession::query()->firstOrFail());
        $this->assertSame('awaiting_service', $session->state);
        $this->assertSame([$this->serviceId($tenant)], $session->offered_services);
    }

    public function test_service_selection_moves_booking_conversation_to_date_selection(): void
    {
        [$tenant, $conversation] = $this->conversation('booking-service');

        TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'book',
            'wamid.booking-service-start',
        ));

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            '1',
            'wamid.booking-service-choice',
        ));

        $this->assertStringContainsString('What date would you prefer', $reply);

        $session = TenantContext::runForTenant($tenant->id, fn () => ConversationBookingSession::query()->firstOrFail());
        $this->assertSame('awaiting_date', $session->state);
        $this->assertSame($this->serviceId($tenant), $session->service_id);
    }

    public function test_cancelled_booking_session_can_be_restarted_with_a_new_booking_intent(): void
    {
        [$tenant, $conversation] = $this->conversation('booking-restart');

        $reply = TenantContext::runForTenant($tenant->id, function () use ($conversation): ?string {
            $handler = app(BookingConversationHandler::class);
            $handler->handle($conversation, 'book', 'wamid.booking-restart-start');
            $handler->handle($conversation, 'cancel', 'wamid.booking-restart-cancel');

            return $handler->handle($conversation, 'book', 'wamid.booking-restart-again');
        });

        $this->assertStringContainsString('which service would you like to book', strtolower($reply));

        $session = TenantContext::runForTenant($tenant->id, fn () => ConversationBookingSession::query()->firstOrFail());
        $this->assertSame('awaiting_service', $session->state);
    }


    public function test_natural_language_appointment_request_starts_booking_session(): void
    {
        [$tenant, $conversation] = $this->conversation('booking-natural-language');

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'I need an appointment',
            'wamid.booking-natural-language',
        ));

        $this->assertStringContainsString('which service would you like to book', strtolower($reply));
        $session = TenantContext::runForTenant($tenant->id, fn () => ConversationBookingSession::query()->firstOrFail());
        $this->assertSame('awaiting_service', $session->state);
    }


    public function test_service_name_in_a_natural_request_starts_booking_flow(): void
    {
        [$tenant, $conversation] = $this->conversation('booking-service-intent');

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'I want a consultation',
            'wamid.booking-service-intent',
        ));

        $this->assertStringContainsString('which service would you like to book', strtolower($reply));
        $session = TenantContext::runForTenant($tenant->id, fn () => ConversationBookingSession::query()->firstOrFail());
        $this->assertSame('awaiting_service', $session->state);
    }


    public function test_service_price_question_does_not_start_a_booking_session(): void
    {
        [$tenant, $conversation] = $this->conversation('booking-price-question');

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'I want to know the price of a consultation',
            'wamid.booking-price-question',
        ));

        $this->assertNull($reply);
        TenantContext::runForTenant($tenant->id, fn () => $this->assertDatabaseCount('conversation_booking_sessions', 0));
    }

    public function test_internal_junction_workspace_can_start_its_own_whatsapp_booking_flow(): void
    {
        [$tenant, $conversation, $serviceId] = $this->conversation('junction-internal-booking');
        $tenant->forceFill([
            'is_internal' => true,
            'internal_key' => 'junction-systems',
            'name' => 'Junction Systems',
        ])->save();

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'I want to book an appointment',
            'wamid.junction-internal-booking',
        ));

        $this->assertStringContainsString('which service would you like to book', strtolower($reply));
        $session = TenantContext::runForTenant($tenant->id, fn () => ConversationBookingSession::query()->firstOrFail());
        $this->assertSame('awaiting_service', $session->state);
        $this->assertSame($serviceId, $session->offered_services[0]);
        $this->assertSame($tenant->id, $session->tenant_id);
    }

    public function test_all_appointment_led_verticals_can_start_their_booking_workflow(): void
    {
        foreach (['salon_beauty', 'professional_services', 'clinic'] as $businessType) {
            [$tenant, $conversation] = $this->conversation('booking-supported-'.$businessType, $businessType);

            $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
                $conversation,
                'I want to book an appointment',
                'wamid-booking-supported-'.$businessType,
            ));

            $this->assertStringContainsString('which service would you like to book', strtolower($reply));
            TenantContext::runForTenant($tenant->id, fn () => $this->assertDatabaseHas('conversation_booking_sessions', [
                'tenant_id' => $tenant->id,
                'conversation_id' => $conversation->id,
                'state' => 'awaiting_service',
            ]));
        }
    }

    public function test_retail_and_restaurant_messages_do_not_enter_staff_appointment_booking_flow(): void
    {
        foreach (['retail', 'restaurant'] as $businessType) {
            [$tenant, $conversation] = $this->conversation('booking-not-applicable-'.$businessType, $businessType);

            $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
                $conversation,
                'I want to book an appointment',
                'wamid-booking-not-applicable-'.$businessType,
            ));

            $this->assertNull($reply);
            TenantContext::runForTenant($tenant->id, fn () => $this->assertDatabaseCount('conversation_booking_sessions', 0));
        }
    }

    private function conversation(string $slug, string $businessType = 'professional_services'): array
    {
        $user = User::query()->create([
            'name' => 'Booking Test Admin',
            'email' => $slug.'@example.test',
            'password' => 'StrongPassword123',
        ]);
        $tenant = Tenant::query()->create([
            'name' => 'Booking Test Workspace',
            'slug' => $slug,
            'business_type' => $businessType,
            'timezone' => 'Asia/Karachi',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        return TenantContext::runForTenant($tenant->id, function () use ($slug, $tenant): array {
            $service = Service::query()->create([
                'name' => 'Consultation',
                'price_amount' => '1500.00',
                'currency' => 'PKR',
                'duration_minutes' => 30,
                'buffer_before_minutes' => 0,
                'buffer_after_minutes' => 0,
                'active' => true,
            ]);
            $customer = Customer::query()->create(['whatsapp_wa_id' => '92300'.str_pad((string) random_int(1000000, 9999999), 7, '0', STR_PAD_LEFT)]);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now(),
            ]);

            return [$tenant, $conversation, $service->id];
        });
    }

    private function serviceId(Tenant $tenant): string
    {
        return TenantContext::runForTenant($tenant->id, fn () => Service::query()->value('id'));
    }

    public function test_appointment_management_targets_the_next_upcoming_appointment(): void
    {
        [$tenant, $conversation, $serviceId] = $this->conversation('booking-next-upcoming-management');
        [$nextAppointment, $session] = $this->createConfirmedConversationAppointment($conversation, $serviceId);

        TenantContext::runForTenant($tenant->id, function () use ($nextAppointment, $session): void {
            $expiredHold = $nextAppointment->replicate();
            $expiredHoldStart = $nextAppointment->starts_at->copy()->subDays(4);
            $expiredHold->forceFill([
                'starts_at' => $expiredHoldStart,
                'ends_at' => $expiredHoldStart->copy()->addMinutes(30),
                'reserved_starts_at' => $expiredHoldStart,
                'reserved_ends_at' => $expiredHoldStart->copy()->addMinutes(30),
                'status' => 'pending_hold',
                'calendar_sync_status' => 'pending',
                'external_event_id' => null,
                'hold_expires_at' => now()->subMinute(),
                'idempotency_key' => 'whatsapp-booking-expired-hold',
            ])->save();

            $laterAppointment = $nextAppointment->replicate();
            $laterStart = $nextAppointment->starts_at->copy()->addDays(10);
            $laterAppointment->forceFill([
                'starts_at' => $laterStart,
                'ends_at' => $laterStart->copy()->addMinutes(30),
                'reserved_starts_at' => $laterStart,
                'reserved_ends_at' => $laterStart->copy()->addMinutes(30),
                'idempotency_key' => 'whatsapp-booking-later-appointment',
                'external_event_id' => 'google-event-later-appointment',
            ])->save();

            $session->delete();
        });

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'Please reschedule my appointment',
            'wamid-next-upcoming-management',
        ));

        $this->assertStringContainsString('What new date', $reply);
        $this->assertDatabaseHas('conversation_booking_sessions', [
            'conversation_id' => $conversation->id,
            'appointment_id' => $nextAppointment->id,
            'state' => 'awaiting_reschedule_date',
        ]);
    }

    public function test_customer_can_reschedule_a_confirmed_appointment_through_whatsapp(): void
    {
        [$tenant, $conversation, $serviceId] = $this->conversation('booking-customer-reschedule');
        [$appointment, $session, $staff] = $this->createConfirmedConversationAppointment($conversation, $serviceId);
        $requestedStart = CarbonImmutable::now('Asia/Karachi')->addDays(7)->setTime(11, 0);
        $slot = [
            'starts_at' => $requestedStart->utc()->toIso8601String(),
            'local_start' => '11:00',
            'local_end' => '11:30',
            'utc_offset' => '+05:00',
            'staff_id' => $staff->id,
            'staff_name' => $staff->name,
        ];

        $availability = Mockery::mock(AppointmentAvailabilityService::class);
        $availability->shouldReceive('availableSlots')->once()->with($serviceId, $requestedStart->toDateString(), $staff->id)->andReturn([$slot]);
        $this->app->instance(AppointmentAvailabilityService::class, $availability);

        $updated = $appointment->forceFill(['starts_at' => $requestedStart->utc()]);
        $reschedules = Mockery::mock(AppointmentRescheduleService::class);
        $reschedules->shouldReceive('reschedule')
            ->once()
            ->with($appointment->id, Mockery::on(fn ($value) => $value->equalTo($requestedStart)), Mockery::type('string'))
            ->andReturn($updated);
        $this->app->instance(AppointmentRescheduleService::class, $reschedules);

        $handler = app(BookingConversationHandler::class);
        $start = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, 'Please reschedule my appointment', 'wamid-reschedule-start'));
        $date = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, $requestedStart->toDateString(), 'wamid-reschedule-date'));
        $choice = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, '1', 'wamid-reschedule-choice'));

        $this->assertStringContainsString('What new date', $start);
        $this->assertStringContainsString('11:00–11:30', $date);
        $this->assertStringContainsString('rescheduled', strtolower($choice));
        $this->assertDatabaseHas('conversation_booking_sessions', ['id' => $session->id, 'state' => 'hold_created']);
    }

    public function test_customer_can_cancel_a_confirmed_appointment_through_whatsapp(): void
    {
        [$tenant, $conversation, $serviceId] = $this->conversation('booking-customer-cancel');
        [$appointment, $session] = $this->createConfirmedConversationAppointment($conversation, $serviceId);
        TenantContext::runForTenant($tenant->id, fn () => $session->delete());
        $cancelled = $appointment->forceFill(['status' => 'cancelled']);

        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldReceive('cancel')->once()->with($appointment->id)->andReturn($cancelled);
        $this->app->instance(AppointmentCalendarOrchestrator::class, $calendar);

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'Meri appointment cancel kar dein',
            'wamid-customer-appointment-cancel',
        ));

        $this->assertStringContainsString('confirmed appointment has been cancelled', strtolower($reply));
        $this->assertDatabaseHas('conversation_booking_sessions', ['conversation_id' => $conversation->id, 'appointment_id' => $appointment->id, 'state' => 'cancelled']);
    }

    private function createConfirmedConversationAppointment(Conversation $conversation, string $serviceId): array
    {
        return TenantContext::runForTenant($conversation->tenant_id, function () use ($conversation, $serviceId): array {
            $staff = Staff::query()->create(['name' => 'Booking Team Member', 'active' => true]);
            $start = CarbonImmutable::now('Asia/Karachi')->addDays(5)->setTime(10, 0)->utc();
            $appointment = Appointment::query()->create([
                'customer_id' => $conversation->customer_id,
                'service_id' => $serviceId,
                'staff_id' => $staff->id,
                'service_name' => 'Consultation',
                'price_amount' => '1500.00',
                'currency' => 'PKR',
                'duration_minutes' => 30,
                'starts_at' => $start,
                'ends_at' => $start->addMinutes(30),
                'reserved_starts_at' => $start,
                'reserved_ends_at' => $start->addMinutes(30),
                'status' => 'confirmed',
                'source' => 'whatsapp',
                'idempotency_key' => 'whatsapp-customer-booking-'.str_replace('-', '', (string) $conversation->id),
                'calendar_sync_status' => 'synced',
                'external_event_id' => 'google-event-'.str_replace('-', '', (string) $conversation->id),
            ]);
            $session = ConversationBookingSession::query()->create([
                'conversation_id' => $conversation->id,
                'state' => 'hold_created',
                'service_id' => $serviceId,
                'staff_id' => $staff->id,
                'appointment_id' => $appointment->id,
                'expires_at' => now()->addDay(),
            ]);

            return [$appointment, $session, $staff];
        });
    }



    public function test_customer_cannot_restart_booking_while_a_calendar_change_is_unresolved(): void
    {
        [$tenant, $conversation, $serviceId] = $this->conversation('booking-no-restart-during-reconciliation');
        [$appointment, $session] = $this->createConfirmedConversationAppointment($conversation, $serviceId);
        TenantContext::runForTenant($tenant->id, fn () => $appointment->forceFill(['calendar_sync_status' => 'unknown'])->save());

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            'book',
            'wamid-book-during-calendar-reconciliation',
        ));

        $this->assertStringContainsString('still being reconciled', strtolower($reply));
        $this->assertDatabaseHas('conversation_booking_sessions', ['id' => $session->id, 'state' => 'hold_created']);
    }



    public function test_expired_reschedule_prompt_keeps_the_existing_appointment_unchanged(): void
    {
        [$tenant, $conversation, $serviceId] = $this->conversation('booking-reschedule-expired');
        [$appointment, $session] = $this->createConfirmedConversationAppointment($conversation, $serviceId);
        TenantContext::runForTenant($tenant->id, fn () => $session->forceFill([
            'state' => 'awaiting_reschedule_date',
            'expires_at' => now()->subMinute(),
        ])->save());

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(BookingConversationHandler::class)->handle(
            $conversation,
            '2026-12-30',
            'wamid-reschedule-expired-date',
        ));

        $this->assertStringContainsString('reschedule request expired', strtolower($reply));
        $this->assertDatabaseHas('conversation_booking_sessions', ['id' => $session->id, 'state' => 'hold_created']);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'confirmed', 'calendar_sync_status' => 'synced']);
    }


}
