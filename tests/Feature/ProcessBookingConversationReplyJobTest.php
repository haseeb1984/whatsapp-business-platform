<?php

namespace Tests\Feature;

use App\Jobs\ProcessBookingConversationReply;
use App\Models\ConversationNote;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\ProfessionalServiceLead;
use App\Models\User;
use App\Models\Tenant;
use App\Models\RestaurantReservationSession;
use App\Services\Booking\AppointmentCalendarOrchestrator;
use App\Services\Booking\BookingConversationHandler;
use App\Services\Commerce\CommerceConversationHandler;
use App\Services\Restaurant\RestaurantReservationConversationHandler;
use App\Services\Messaging\WhatsAppMessageService;
use App\Services\Messaging\ConversationNotificationService;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class ProcessBookingConversationReplyJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_job_skips_commerce_appointments_and_restaurant_handlers_when_entitlements_are_disabled(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Disabled Booking Features',
            'slug' => 'disabled-booking-features',
            'business_type' => 'restaurant',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998877']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I would like to reserve a table for two.',
                'provider_message_id' => 'wamid.booking-features-disabled',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $subscription = \App\Models\TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();
        $subscription->forceFill([
            'plan_snapshot' => array_merge($subscription->plan_snapshot ?? [], [
                'feature_entitlements' => [
                    'commerce' => false,
                    'appointments' => false,
                    'restaurant_operations' => false,
                ],
                'feature_entitlements_enforced' => true,
            ]),
        ])->save();

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldNotReceive('handle');
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);
    }

    public function test_commerce_reply_does_not_invoke_booking_or_calendar_confirmation(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Retail Store',
            'slug' => 'retail-commerce-job',
            'business_type' => 'retail',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998877']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'order',
                'provider_message_id' => 'wamid.commerce-reply',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $commerce->shouldReceive('handle')->once()->andReturn('Your order has been placed.');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->with(
            Mockery::type(Conversation::class),
            'Your order has been placed.',
            \App\Enums\MessageActor::Automation,
            $inbound->id,
        );

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);
    }

    public function test_late_arriving_older_provider_message_does_not_trigger_a_reply(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Inbound Ordering Workspace',
            'slug' => 'inbound-ordering-workspace',
            'business_type' => 'retail',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $olderInbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998877']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);

            // The newer provider message is persisted first. A delayed webhook
            // for an older message is inserted later and therefore has a later
            // created_at, but it must not become the conversation's latest input.
            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'What are your opening hours?',
                'provider_message_id' => 'wamid.provider-newer',
                'delivery_status' => 'received',
                'sent_at' => now()->subMinute(),
                'created_at' => now()->subMinutes(2),
                'updated_at' => now()->subMinutes(2),
            ]);

            $olderInbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Hello',
                'provider_message_id' => 'wamid.provider-older-delayed',
                'delivery_status' => 'received',
                'sent_at' => now()->subMinutes(5),
                'created_at' => now()->subMinute(),
                'updated_at' => now()->subMinute(),
            ]);

            return [$conversation, $olderInbound];
        });

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldNotReceive('handle');
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $olderInbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);
    }

    public function test_salon_walk_in_request_is_handed_to_staff_without_confirming_availability(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Salon Workspace',
            'slug' => 'salon-walk-in-job',
            'business_type' => 'salon_beauty',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998822']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Do you accept walk-ins? Can I come now?',
                'provider_message_id' => 'wamid.salon-walk-in',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $commerce->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->with(
            Mockery::type(Conversation::class),
            Mockery::on(fn (string $reply): bool => str_contains($reply, 'confirm staff and chair availability') && str_contains($reply, 'not a confirmed appointment')),
            \App\Enums\MessageActor::Automation,
            $inbound->id,
        );

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'WAITING_FOR_STAFF',
            'handover_reason' => 'Salon walk-in request — real-time availability confirmation required',
        ]);
        $note = TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->firstOrFail());
        $this->assertStringContainsString('No walk-in slot was confirmed automatically', $note->body);
    }

    public function test_restaurant_dine_in_request_is_handed_to_staff_without_creating_an_order_or_table(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Dine In Restaurant',
            'slug' => 'restaurant-dine-in-job',
            'business_type' => 'restaurant',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998811']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I want to dine in and order at a table',
                'provider_message_id' => 'wamid.restaurant-dine-in',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $commerce->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->with(
            Mockery::type(Conversation::class),
            Mockery::on(fn (string $reply): bool => str_contains($reply, 'confirm table availability') && str_contains($reply, 'no table or order has been created yet')),
            \App\Enums\MessageActor::Automation,
            $inbound->id,
        );

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'WAITING_FOR_STAFF',
            'handover_reason' => 'Restaurant dine-in request — table and order handling required',
        ]);
        $note = TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->firstOrFail());
        $this->assertStringContainsString('No table or dine-in order was created automatically', $note->body);
        TenantContext::runForTenant($tenant->id, function (): void {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('appointments', 0);
        });
    }

    public function test_restaurant_table_reservation_collects_guest_count_without_false_confirmation(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Restaurant Workspace',
            'slug' => 'restaurant-table-reservation-job',
            'business_type' => 'restaurant',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998833']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Book a table for 4 at 7 PM',
                'provider_message_id' => 'wamid.restaurant-table-reservation',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $restaurantReservations = app(RestaurantReservationConversationHandler::class);
        $commerce->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');

        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->with(
            Mockery::type(Conversation::class),
            Mockery::on(fn (string $reply): bool => str_contains($reply, 'What date') && str_contains($reply, 'YYYY-MM-DD')),
            \App\Enums\MessageActor::Automation,
            $inbound->id,
        );

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        TenantContext::runForTenant($tenant->id, function (): void {
            $session = RestaurantReservationSession::query()->firstOrFail();
            $this->assertSame(4, $session->party_size);
            $this->assertSame('awaiting_date', $session->state);
            $this->assertDatabaseCount('restaurant_reservations', 0);
        });
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'AUTO_ACTIVE',
        ]);
    }

    public function test_professional_services_quote_request_is_handed_to_staff_without_promising_price_or_timeline(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Professional Services Workspace',
            'slug' => 'professional-quote-job',
            'business_type' => 'professional_services',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998844']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I need a quote for a website project',
                'provider_message_id' => 'wamid.professional-quote',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $commerce->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->with(
            Mockery::type(Conversation::class),
            Mockery::on(fn (string $reply): bool => str_contains($reply, 'review the requirements') && str_contains($reply, 'price or delivery timeline')),
            \App\Enums\MessageActor::Automation,
            $inbound->id,
        );

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'WAITING_FOR_STAFF',
            'handover_reason' => 'Project quotation request — staff scoping required',
        ]);
        $note = TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->firstOrFail());
        $this->assertNull($note->created_by_user_id);
        $this->assertStringContainsString('No price, delivery date or project commitment', $note->body);
    }

    public function test_clinic_emergency_message_pauses_ai_and_escalates_without_attempting_booking(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Clinic Workspace',
            'slug' => 'clinic-emergency-job',
            'business_type' => 'clinic',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998866']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I have severe chest pain and difficulty breathing',
                'provider_message_id' => 'wamid.clinic-emergency',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $commerce->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->with(
            Mockery::type(Conversation::class),
            Mockery::on(fn (string $reply): bool => str_contains($reply, 'emergency services') && str_contains($reply, 'do not wait')),
            \App\Enums\MessageActor::Automation,
            $inbound->id,
        );

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'WAITING_FOR_STAFF',
            'handover_reason' => 'Clinic safety escalation — staff review required',
        ]);
    }

    public function test_clinic_medication_advice_request_is_handed_to_staff_not_ai(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Clinic Workspace',
            'slug' => 'clinic-medication-job',
            'business_type' => 'clinic',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998855']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'What medicine should I take for fever?',
                'provider_message_id' => 'wamid.clinic-medication',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $commerce->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->with(
            Mockery::type(Conversation::class),
            Mockery::on(fn (string $reply): bool => str_contains($reply, 'cannot provide a diagnosis') && str_contains($reply, 'avoid sharing medical records')),
            \App\Enums\MessageActor::Automation,
            $inbound->id,
        );

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'automation_state' => 'WAITING_FOR_STAFF',
        ]);
    }

    public function test_booking_reply_job_cannot_read_another_tenants_conversation(): void
    {
        $owner = Tenant::query()->create(['name' => 'Booking Owner', 'slug' => 'booking-owner']);
        $other = Tenant::query()->create(['name' => 'Other Workspace', 'slug' => 'booking-other']);
        $this->activatePaidWorkspace($other);

        [$conversation, $inbound] = TenantContext::runForTenant($owner->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001112233']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I want to book an appointment',
                'provider_message_id' => 'wamid.booking-isolation',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        $booking = Mockery::mock(BookingConversationHandler::class);
        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $booking->shouldNotReceive('handle');
        $commerce->shouldNotReceive('handle');
        $calendar->shouldNotReceive('confirm');
        $messenger->shouldNotReceive('sendText');

        (new ProcessBookingConversationReply($other->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        $this->assertDatabaseCount('messages', 1);
        $this->assertFalse(app()->bound(TenantContext::class), 'A completed booking job must not leak tenant context.');
    }
    public function test_waiting_staff_conversation_records_explicit_whatsapp_proposal_acceptance(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Proposal Acceptance Workspace',
            'slug' => 'proposal-acceptance-job',
            'business_type' => 'professional_services',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound, $proposal, $lead] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009991122']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'WAITING_FOR_STAFF',
            ]);
            $lead = ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id,
                'conversation_id' => $conversation->id,
                'title' => 'Website project',
                'service_interest' => 'Web development',
                'scope_summary' => 'Build a business website.',
                'status' => 'qualified',
            ]);
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, null, [
                'title' => 'Website proposal',
                'scope_summary' => 'Design and build a business website.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Development', 'quantity' => 1, 'unit_amount' => '50000.00']],
            ]);
            $approver = User::query()->create(['name' => 'Proposal Approver', 'email' => 'proposal-approver-acceptance@example.test', 'password' => 'StrongPassword123']);
            $workflow->approve($proposal, $approver->id);
            $queued = $workflow->markQueued($proposal);
            $workflow->markSent($queued);

            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I accept this proposal',
                'provider_message_id' => 'wamid.proposal-acceptance',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound, $proposal, $lead];
        });

        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldNotReceive('handle');
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        TenantContext::runForTenant($tenant->id, function () use ($proposal, $lead, $conversation): void {
            $this->assertSame('accepted', $proposal->fresh()->status);
            $this->assertSame('converted', $lead->fresh()->status);
            $note = ConversationNote::query()->where('conversation_id', $conversation->id)->firstOrFail();
            $this->assertStringContainsString('accepted proposal revision 1 via WhatsApp', $note->body);
        });
    }

    public function test_waiting_staff_conversation_does_not_accept_ambiguous_or_unrelated_replies(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Proposal Ambiguous Workspace',
            'slug' => 'proposal-ambiguous-job',
            'business_type' => 'professional_services',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound, $proposal] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009991133']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'WAITING_FOR_STAFF',
            ]);
            $lead = ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id,
                'conversation_id' => $conversation->id,
                'title' => 'Mobile app',
                'status' => 'qualified',
            ]);
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, null, [
                'title' => 'Mobile app proposal',
                'scope_summary' => 'Build a mobile application.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Development', 'quantity' => 1, 'unit_amount' => '100000.00']],
            ]);
            $approver = User::query()->create(['name' => 'Proposal Approver', 'email' => 'proposal-approver-ambiguous@example.test', 'password' => 'StrongPassword123']);
            $workflow->approve($proposal, $approver->id);
            $queued = $workflow->markQueued($proposal);
            $workflow->markSent($queued);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I accept',
                'provider_message_id' => 'wamid.proposal-ambiguous',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound, $proposal];
        });

        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldNotReceive('handle');
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        TenantContext::runForTenant($tenant->id, function () use ($proposal): void {
            $this->assertSame('sent', $proposal->fresh()->status);
            $this->assertDatabaseCount('conversation_notes', 0);
        });
    }


    public function test_customer_decision_is_not_applied_when_another_proposal_delivery_is_unknown(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Proposal Delivery Ambiguity Workspace',
            'slug' => 'proposal-delivery-ambiguity',
            'business_type' => 'professional_services',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound, $sentProposal, $unknownProposal, $lead] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009991144']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'WAITING_FOR_STAFF',
            ]);
            $lead = ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id,
                'conversation_id' => $conversation->id,
                'title' => 'Multiple proposal revisions',
                'status' => 'qualified',
            ]);
            $workflow = app(ProposalWorkflowService::class);
            $attributes = [
                'title' => 'Proposal revision',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ];
            $sentProposal = $workflow->createDraft($lead, null, $attributes);
            $approver = User::query()->create(['name' => 'Proposal Approver', 'email' => 'proposal-approver-unknown@example.test', 'password' => 'StrongPassword123']);
            $workflow->approve($sentProposal, $approver->id);
            $workflow->markQueued($sentProposal);
            $sentProposal = $workflow->markSent($sentProposal);

            $unknownProposal = $workflow->createDraft($lead, null, [...$attributes, 'title' => 'Second revision']);
            $workflow->approve($unknownProposal, $approver->id);
            $unknownQueued = $workflow->markQueued($unknownProposal);
            $unknownProposal = $workflow->markDeliveryFailed($unknownQueued, true);

            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I accept this proposal',
                'provider_message_id' => 'wamid.proposal-delivery-unknown',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound, $sentProposal, $unknownProposal, $lead];
        });

        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldNotReceive('handle');
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        TenantContext::runForTenant($tenant->id, function () use ($sentProposal, $unknownProposal, $lead): void {
            $this->assertSame('sent', $sentProposal->fresh()->status);
            $this->assertSame('delivery_unknown', $unknownProposal->fresh()->status);
            $this->assertSame('proposal_pending', $lead->fresh()->status);
            $note = ConversationNote::query()->firstOrFail();
            $this->assertStringContainsString('multiple proposal revisions may have reached them', $note->body);
        });
    }



    public function test_proposal_reply_after_lead_conversion_is_handed_to_staff_without_queue_failure(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Closed Proposal Lead Workspace',
            'slug' => 'closed-proposal-lead',
            'business_type' => 'professional_services',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound, $first, $second, $lead] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009991155']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'WAITING_FOR_STAFF',
            ]);
            $lead = ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id,
                'conversation_id' => $conversation->id,
                'title' => 'Closed lead',
                'status' => 'qualified',
            ]);
            $workflow = app(ProposalWorkflowService::class);
            $attributes = [
                'title' => 'Proposal',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ];
            $approver = User::query()->create(['name' => 'Proposal Approver', 'email' => 'proposal-closed-lead@example.test', 'password' => 'StrongPassword123']);
            $first = $workflow->createDraft($lead, null, $attributes);
            $workflow->approve($first, $approver->id);
            $workflow->markQueued($first);
            $first = $workflow->markSent($first);

            $second = $workflow->createDraft($lead, null, [...$attributes, 'title' => 'Second proposal']);
            $workflow->approve($second, $approver->id);
            $workflow->markQueued($second);
            $second = $workflow->markSent($second);
            $workflow->accept($first);

            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'I accept this proposal',
                'provider_message_id' => 'wamid.proposal-after-conversion',
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound, $first, $second, $lead];
        });

        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldNotReceive('handle');
        $restaurantReservations = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurantReservations->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurantReservations, $calendar, $messenger);

        TenantContext::runForTenant($tenant->id, function () use ($first, $second, $lead, $conversation): void {
            $this->assertSame('accepted', $first->fresh()->status);
            $this->assertSame('sent', $second->fresh()->status);
            $this->assertSame('converted', $lead->fresh()->status);
            $note = ConversationNote::query()->where('conversation_id', $conversation->id)->firstOrFail();
            $this->assertStringContainsString('after the lead was already closed', $note->body);
        });
    }


    public function test_commerce_handler_is_skipped_when_only_commerce_entitlement_is_disabled(): void
    {
        Queue::fake();
        [$tenant, $conversation, $inbound] = $this->createFeatureToggleFixture(
            'retail',
            'commerce-entitlement-off',
            'I want to place an order.',
        );
        $this->setFeatureToggleSnapshot($tenant, ['commerce' => false]);

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldNotReceive('handle');
        $restaurant = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurant->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldReceive('handle')->once()->andReturn(null);
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurant, $calendar, $messenger);
    }

    public function test_appointment_handler_is_skipped_when_only_appointments_entitlement_is_disabled(): void
    {
        Queue::fake();
        [$tenant, $conversation, $inbound] = $this->createFeatureToggleFixture(
            'salon_beauty',
            'appointments-entitlement-off',
            'Can I book a service for next week?',
        );
        $this->setFeatureToggleSnapshot($tenant, ['appointments' => false]);

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldReceive('handle')->once()->andReturn(null);
        $restaurant = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurant->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurant, $calendar, $messenger);
    }

    public function test_appointment_handler_is_skipped_when_google_calendar_entitlement_is_disabled(): void
    {
        Queue::fake();
        [$tenant, $conversation, $inbound] = $this->createFeatureToggleFixture(
            'salon_beauty',
            'google-calendar-entitlement-off',
            'Can I book a service for next week?',
        );
        $this->setFeatureToggleSnapshot($tenant, ['google_calendar' => false]);

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldReceive('handle')->once()->andReturn(null);
        $restaurant = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurant->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldNotReceive('handle');
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurant, $calendar, $messenger);
    }

    public function test_restaurant_reservation_handler_is_skipped_when_only_restaurant_operations_is_disabled(): void
    {
        Queue::fake();
        [$tenant, $conversation, $inbound] = $this->createFeatureToggleFixture(
            'restaurant',
            'restaurant-operations-entitlement-off',
            'I would like to reserve a table for two.',
        );
        $this->setFeatureToggleSnapshot($tenant, ['restaurant_operations' => false]);

        $commerce = Mockery::mock(CommerceConversationHandler::class);
        $commerce->shouldReceive('handle')->once()->andReturn(null);
        $restaurant = Mockery::mock(RestaurantReservationConversationHandler::class);
        $restaurant->shouldNotReceive('handle');
        $booking = Mockery::mock(BookingConversationHandler::class);
        $booking->shouldReceive('handle')->once()->andReturn(null);
        $calendar = Mockery::mock(AppointmentCalendarOrchestrator::class);
        $calendar->shouldNotReceive('confirm');
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessBookingConversationReply($tenant->id, $conversation->id, $inbound->id))
            ->handle($booking, $commerce, $restaurant, $calendar, $messenger);
    }

    /**
     * @return array{0: Tenant, 1: Conversation, 2: Message}
     */
    private function createFeatureToggleFixture(string $businessType, string $slug, string $message): array
    {
        $tenant = Tenant::query()->create([
            'name' => str_replace('_', ' ', ucfirst($slug)),
            'slug' => $slug,
            'business_type' => $businessType,
        ]);
        $this->activatePaidWorkspace($tenant);

        [$conversation, $inbound] = TenantContext::runForTenant($tenant->id, function () use ($message, $slug): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998877']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $inbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => $message,
                'provider_message_id' => 'wamid.feature-toggle.'.$slug,
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return [$conversation, $inbound];
        });

        return [$tenant, $conversation, $inbound];
    }

    private function setFeatureToggleSnapshot(Tenant $tenant, array $disabled): void
    {
        $flags = [
            'commerce' => true,
            'appointments' => true,
            'google_calendar' => true,
            'restaurant_operations' => true,
        ];
        $subscription = \App\Models\TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();
        $subscription->forceFill([
            'plan_snapshot' => array_merge($subscription->plan_snapshot ?? [], [
                'feature_entitlements' => array_merge($flags, $disabled),
                'feature_entitlements_enforced' => true,
            ]),
        ])->save();
    }


}
