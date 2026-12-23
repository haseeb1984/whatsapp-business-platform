<?php

namespace Tests\Feature;

use App\Models\BusinessHoliday;
use App\Models\BusinessHour;
use App\Models\BookingPolicy;
use App\Models\Customer;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Jobs\ProcessMetaWebhookEvent;
use App\Models\RestaurantReservation;
use App\Models\RestaurantReservationNotification;
use App\Jobs\SendRestaurantReservationNotification;
use Illuminate\Support\Facades\Queue;
use App\Models\RestaurantTable;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Restaurant\RestaurantReservationService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RestaurantReservationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }


    public function test_configured_default_seating_duration_is_used_when_customer_does_not_override_it(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-configured-duration');
        $reservation = TenantContext::runForTenant($tenant->id, function () use ($customer): RestaurantReservation {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            BookingPolicy::query()->create([
                'minimum_notice_minutes' => 60,
                'booking_horizon_days' => 60,
                'slot_interval_minutes' => 30,
                'hold_minutes' => 10,
                'restaurant_reservation_duration_minutes' => 120,
            ]);

            $suggestions = app(RestaurantReservationService::class)->suggestSlots('2026-12-02', 2, limit: 20);
            $suggestedTimes = array_column($suggestions, 'starts_at');
            $this->assertContains('2026-12-02 10:30', $suggestedTimes);
            $this->assertNotContains('2026-12-02 11:00', $suggestedTimes);

            return app(RestaurantReservationService::class)->requestReservation(
                $customer->id,
                '2026-12-02 19:00',
                2,
                'configured-seating-duration',
            );
        });

        $this->assertSame(120, (int) $reservation->starts_at->diffInMinutes($reservation->ends_at));
        $savedEnd = $reservation->ends_at;
        TenantContext::runForTenant($tenant->id, fn () => BookingPolicy::query()->firstOrFail()->update([
            'restaurant_reservation_duration_minutes' => 180,
        ]));
        $this->assertTrue($savedEnd->equalTo($reservation->fresh()->ends_at), 'Changing the default must not rewrite an existing reservation interval.');

        TenantContext::runForTenant($tenant->id, function () use ($customer): void {
            try {
                app(RestaurantReservationService::class)->requestReservation(
                    $customer->id,
                    '2026-12-02 19:00',
                    2,
                    'configured-seating-duration',
                );
                $this->fail('Reusing an idempotency key with a different calculated end time must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('idempotency_key', $exception->errors());
            }
        });
    }

    public function test_reservation_request_allocates_smallest_suitable_table_and_is_idempotent(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-idempotent');
        TenantContext::runForTenant($tenant->id, function () use ($customer): void {
            RestaurantTable::query()->create(['name' => 'Two seats', 'capacity' => 2, 'active' => true]);
            $bestFit = RestaurantTable::query()->create(['name' => 'Four seats', 'capacity' => 4, 'active' => true]);
            RestaurantTable::query()->create(['name' => 'Eight seats', 'capacity' => 8, 'active' => true]);
            $this->openingHours();

            $service = app(RestaurantReservationService::class);
            $first = $service->requestReservation($customer->id, '2026-12-02 19:00', 3, 'wa-reservation-1');
            $again = $service->requestReservation($customer->id, '2026-12-02 19:00', 3, 'wa-reservation-1');

            $this->assertSame($first->id, $again->id);
            $this->assertSame($bestFit->id, $first->restaurant_table_id);
            $this->assertSame('pending_confirmation', $first->status);
        });
    }

    public function test_slot_suggestions_respect_opening_hours_existing_holds_and_policy_interval(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-slot-suggestions');

        $suggestions = TenantContext::runForTenant($tenant->id, function () use ($customer): array {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            RestaurantTable::query()->create(['name' => 'Table B', 'capacity' => 4, 'active' => true]);
            $this->openingHours();

            \App\Models\BookingPolicy::query()->create([
                'minimum_notice_minutes' => 60,
                'booking_horizon_days' => 60,
                'slot_interval_minutes' => 30,
                'hold_minutes' => 10,
            ]);

            app(RestaurantReservationService::class)->requestReservation(
                $customer->id,
                '2026-12-02 10:00',
                4,
                'slot-suggestion-existing-hold',
                durationMinutes: 90,
            );

            return app(RestaurantReservationService::class)->suggestSlots('2026-12-02', 2, 90, 3);
        });

        $this->assertSame([
            ['starts_at' => '2026-12-02 10:00', 'available_tables' => 1],
            ['starts_at' => '2026-12-02 10:30', 'available_tables' => 1],
            ['starts_at' => '2026-12-02 11:00', 'available_tables' => 1],
        ], $suggestions);
    }

    public function test_slot_suggestions_reject_invalid_date_and_limit(): void
    {
        [$tenant] = $this->workspace('reservation-slot-suggestions-validation');

        TenantContext::runForTenant($tenant->id, function (): void {
            $service = app(RestaurantReservationService::class);

            try {
                $service->suggestSlots('2026-02-30', 2);
                $this->fail('Invalid calendar dates must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('date', $exception->errors());
            }

            try {
                $service->suggestSlots('2026-12-02', 2, 90, 21);
                $this->fail('Suggestion limits must be bounded.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('limit', $exception->errors());
            }
        });
    }

    public function test_overlapping_reservations_cannot_take_the_same_table_and_cancel_releases_it(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-overlap');
        TenantContext::runForTenant($tenant->id, function () use ($customer): void {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $service = app(RestaurantReservationService::class);
            $first = $service->requestReservation($customer->id, '2026-12-02 19:00', 4, 'overlap-1');

            try {
                $service->requestReservation($customer->id, '2026-12-02 20:00', 2, 'overlap-2');
                $this->fail('An overlapping request must not be allocated to the same table.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('starts_at', $exception->errors());
            }

            $service->cancel($first->id);
            $next = $service->requestReservation($customer->id, '2026-12-02 20:00', 2, 'overlap-3');
            $this->assertSame('pending_confirmation', $next->status);
        });
    }

    public function test_confirmation_is_idempotent_and_cancelled_reservation_cannot_be_confirmed(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-confirm');
        TenantContext::runForTenant($tenant->id, function () use ($customer): void {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $service = app(RestaurantReservationService::class);
            $reservation = $service->requestReservation($customer->id, '2026-12-02 19:00', 2, 'confirm-1');

            $confirmed = $service->confirm($reservation->id);
            $again = $service->confirm($reservation->id);
            $this->assertSame('confirmed', $confirmed->status);
            $this->assertSame($confirmed->id, $again->id);

            $service->cancel($reservation->id);
            $this->expectException(ValidationException::class);
            $service->confirm($reservation->id);
        });
    }

    public function test_expired_pending_hold_releases_table_and_cannot_be_confirmed(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-expiry');
        TenantContext::runForTenant($tenant->id, function () use ($customer): void {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $service = app(RestaurantReservationService::class);
            $expired = $service->requestReservation($customer->id, '2026-12-02 19:00', 2, 'expiry-1');

            CarbonImmutable::setTestNow('2026-12-01 09:00:00');
            $replacement = $service->requestReservation($customer->id, '2026-12-02 19:00', 2, 'expiry-2');
            $this->assertNotSame($expired->id, $replacement->id);
            $this->assertSame('pending_confirmation', $replacement->status);
            $this->assertSame('expired', $service->confirm($expired->id)->status);
        });
    }

    public function test_restaurant_reservation_respects_business_hours_and_holiday_closures(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-hours');
        TenantContext::runForTenant($tenant->id, function () use ($customer): void {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $service = app(RestaurantReservationService::class);

            try {
                $service->requestReservation($customer->id, '2026-12-02 09:00', 2, 'before-open');
                $this->fail('A reservation outside opening hours must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('starts_at', $exception->errors());
            }

            BusinessHoliday::query()->create([
                'date' => '2026-12-02',
                'name' => 'Annual closure',
                'recurs_annually' => false,
                'is_closed' => true,
                'opens_at' => null,
                'closes_at' => null,
            ]);

            try {
                $service->requestReservation($customer->id, '2026-12-02 19:00', 2, 'holiday-closed');
                $this->fail('A closed holiday must reject reservations.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('starts_at', $exception->errors());
            }
        });
    }

    public function test_only_restaurant_business_admin_can_confirm_reservations_from_dashboard(): void
    {
        CarbonImmutable::setTestNow('2026-12-01 08:00:00');
        $tenant = Tenant::query()->create(['name' => 'Restaurant dashboard', 'slug' => 'restaurant-reservation-dashboard']);
        $tenant->forceFill(['business_type' => 'restaurant', 'timezone' => 'UTC'])->save();
        $admin = User::query()->create(['name' => 'Restaurant Admin', 'email' => 'reservation-admin@example.test', 'password' => 'StrongPassword123']);
        $staff = User::query()->create(['name' => 'Restaurant Staff', 'email' => 'reservation-staff@example.test', 'password' => 'StrongPassword123']);
        $admin->forceFill(['email_verified_at' => now()])->save();
        $staff->forceFill(['email_verified_at' => now()])->save();
        $tenant->users()->attach($admin->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        $tenant->users()->attach($staff->id, ['role' => 'staff', 'status' => 'active']);

        [$customer, $pending, $staffPending] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '15550111222', 'display_name' => 'Guest']);
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            RestaurantTable::query()->create(['name' => 'Table B', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $service = app(RestaurantReservationService::class);

            return [
                $customer,
                $service->requestReservation($customer->id, '2026-12-02 19:00', 2, 'dashboard-admin'),
                $service->requestReservation($customer->id, '2026-12-02 21:00', 2, 'dashboard-staff'),
            ];
        });

        Queue::fake();
        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/restaurant-reservations')->assertOk();
        $this->post('/business/restaurant-reservations/'.$pending->id.'/confirm')->assertRedirect();
        $this->assertDatabaseHas('restaurant_reservations', ['id' => $pending->id, 'status' => 'confirmed']);
        $this->assertDatabaseHas('restaurant_reservation_notifications', ['restaurant_reservation_id' => $pending->id, 'event' => 'confirmed', 'status' => 'pending']);
        Queue::assertPushed(SendRestaurantReservationNotification::class, fn ($job): bool => $job->notificationId !== '' && $job->tenantId === $tenant->id);

        $this->actingAs($staff)->withSession(['current_tenant_id' => $tenant->id]);
        $this->post('/business/restaurant-reservations/'.$staffPending->id.'/confirm')->assertForbidden();
        $this->assertDatabaseHas('restaurant_reservations', ['id' => $staffPending->id, 'status' => 'pending_confirmation']);
    }

    public function test_meta_delivery_failure_after_sent_marks_reservation_notification_for_staff(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-delivery-failure');

        [$message, $notification] = TenantContext::runForTenant($tenant->id, function () use ($customer): array {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)
                ->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-delivery-failure');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);

            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now(),
            ]);
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Reservation confirmed',
                'provider_message_id' => 'wamid.reservation-notification-failure',
                'delivery_status' => 'sent',
            ]);
            $notification = RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'queued',
                'message_id' => $message->id,
            ]);

            return [$message, $notification];
        });

        $event = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'reservation-notification-failed-status'),
            'event_type' => 'message.status',
            'payload' => ['id' => 'wamid.reservation-notification-failure', 'status' => 'failed'],
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ]);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $this->assertDatabaseHas('messages', ['id' => $message->id, 'delivery_status' => 'failed']);
        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'needs_staff_action',
            'failure_reason' => 'whatsapp_provider_delivery_failed',
        ]);
    }

    public function test_meta_delivery_success_marks_reservation_notification_as_sent(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-delivered');

        [$message, $notification] = TenantContext::runForTenant($tenant->id, function () use ($customer): array {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)
                ->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-delivered');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);

            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now(),
            ]);
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Reservation confirmed',
                'provider_message_id' => 'wamid.reservation-notification-delivered',
                'delivery_status' => 'sent',
            ]);
            $notification = RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'queued',
                'message_id' => $message->id,
            ]);

            return [$message, $notification];
        });

        $event = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'reservation-notification-delivered-status'),
            'event_type' => 'message.status',
            'payload' => ['id' => 'wamid.reservation-notification-delivered', 'status' => 'delivered'],
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ]);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $this->assertDatabaseHas('messages', ['id' => $message->id, 'delivery_status' => 'delivered']);
        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'sent',
            'failure_reason' => null,
        ]);
    }

    public function test_reservation_data_is_tenant_scoped(): void
    {
        [$tenantA, $customerA] = $this->workspace('reservation-tenant-a');
        [$tenantB, $customerB] = $this->workspace('reservation-tenant-b');

        TenantContext::runForTenant($tenantA->id, function () use ($customerA): void {
            RestaurantTable::query()->create(['name' => 'Shared label', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            app(RestaurantReservationService::class)->requestReservation($customerA->id, '2026-12-02 19:00', 2, 'tenant-a-key');
        });

        TenantContext::runForTenant($tenantB->id, function () use ($customerB): void {
            $this->assertSame(0, RestaurantReservation::query()->count());
            $this->assertSame(0, RestaurantTable::query()->count());
        });
    }

    public function test_reservation_notification_worker_skips_anonymized_customers_without_sending(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-deleted-customer');
        $notification = TenantContext::runForTenant($tenant->id, function () use ($customer): RestaurantReservationNotification {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)
                ->requestReservation($customer->id, '2026-12-02 19:00', 2, 'reservation-deleted-customer');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            $notification = RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'pending',
            ]);

            $customer->forceFill([
                'whatsapp_wa_id' => 'deleted-'.$customer->id,
                'display_name' => 'Deleted customer',
            ])->save();

            return $notification;
        });

        $messenger = \Mockery::mock(\App\Services\Messaging\WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))->handle($messenger);

        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'not_applicable',
            'message_id' => null,
            'failure_reason' => 'customer_deleted',
        ]);
    }

    public function test_reservation_notification_does_not_restore_queued_state_if_customer_is_deleted_after_claim(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-delete-race');
        [$notification, $outbound] = TenantContext::runForTenant($tenant->id, function () use ($customer): array {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)
                ->requestReservation($customer->id, '2026-12-02 19:00', 2, 'reservation-delete-race');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now(),
            ]);
            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Please confirm my table',
                'sent_at' => now()->subMinutes(5),
            ]);
            $outbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Reservation confirmed',
                'delivery_status' => 'pending',
            ]);
            $notification = RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'pending',
            ]);

            return [$notification, $outbound];
        });

        $messenger = \Mockery::mock(\App\Services\Messaging\WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->andReturnUsing(function () use ($customer, $outbound): Message {
            $customer->forceFill([
                'whatsapp_wa_id' => 'deleted-'.$customer->id,
                'display_name' => 'Deleted customer',
            ])->save();

            return $outbound;
        });

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))->handle($messenger);

        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'not_applicable',
            'message_id' => null,
            'failure_reason' => 'customer_deleted',
        ]);
    }

    public function test_failed_reservation_notification_callback_cannot_restore_staff_state_after_customer_deletion(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-failed-deleted');
        $notification = TenantContext::runForTenant($tenant->id, function () use ($customer): RestaurantReservationNotification {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)
                ->requestReservation($customer->id, '2026-12-02 19:00', 2, 'reservation-failed-deleted');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            $notification = RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'processing',
            ]);
            $customer->forceFill([
                'whatsapp_wa_id' => 'deleted-'.$customer->id,
                'display_name' => 'Deleted customer',
            ])->save();

            return $notification;
        });

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))
            ->failed(new \RuntimeException('Simulated worker failure'));

        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'not_applicable',
            'message_id' => null,
            'failure_reason' => 'customer_deleted',
        ]);
    }

    public function test_notification_outside_customer_service_window_requires_approved_template(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-template-required');
        $notification = TenantContext::runForTenant($tenant->id, function () use ($customer): RestaurantReservationNotification {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-template-required');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            $conversation = Conversation::query()->create(['customer_id' => $customer->id, 'status' => 'open', 'automation_state' => 'AUTO_ACTIVE', 'last_message_at' => now()->subDays(2)]);
            Message::query()->create(['conversation_id' => $conversation->id, 'direction' => 'inbound', 'message_type' => 'text', 'body' => 'Please book a table', 'sent_at' => now()->subHours(25)]);
            return RestaurantReservationNotification::query()->create(['restaurant_reservation_id' => $reservation->id, 'event' => 'confirmed', 'status' => 'pending']);
        });

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))
            ->handle(app(\App\Services\Messaging\WhatsAppMessageService::class));

        $this->assertDatabaseHas('restaurant_reservation_notifications', ['id' => $notification->id, 'status' => 'template_required', 'failure_reason' => 'customer_service_window_closed']);
    }

    public function test_recent_inbound_without_provider_sent_at_still_uses_open_customer_service_window(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-missing-sent-at');

        [$notification, $conversation, $outbound] = TenantContext::runForTenant($tenant->id, function () use ($customer): array {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-missing-sent-at');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            $conversation = Conversation::query()->create(['customer_id' => $customer->id, 'status' => 'open', 'automation_state' => 'AUTO_ACTIVE', 'last_message_at' => now()]);
            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Please confirm my table',
                'sent_at' => null,
                'created_at' => now()->subMinutes(5),
            ]);
            $outbound = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Your reservation is confirmed',
                'delivery_status' => 'pending',
            ]);
            $notification = RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'pending',
            ]);

            return [$notification, $conversation, $outbound];
        });

        $messenger = \Mockery::mock(\App\Services\Messaging\WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')->once()->with(
            \Mockery::type(Conversation::class),
            \Mockery::type('string'),
            \App\Enums\MessageActor::Automation,
            null,
            null,
            null,
            ['restaurant_notification_id' => \Mockery::type('string')],
        )->andReturn($outbound);

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))->handle($messenger);

        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'queued',
            'message_id' => $outbound->id,
            'failure_reason' => null,
        ]);
    }

    public function test_human_handover_prevents_automated_reservation_notification(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-handover');
        $notification = TenantContext::runForTenant($tenant->id, function () use ($customer): RestaurantReservationNotification {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-handover');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            $conversation = Conversation::query()->create(['customer_id' => $customer->id, 'status' => 'open', 'automation_state' => 'HUMAN_ACTIVE', 'last_message_at' => now()]);
            Message::query()->create(['conversation_id' => $conversation->id, 'direction' => 'inbound', 'message_type' => 'text', 'body' => 'Please book a table', 'sent_at' => now()->subMinutes(5)]);
            return RestaurantReservationNotification::query()->create(['restaurant_reservation_id' => $reservation->id, 'event' => 'confirmed', 'status' => 'pending']);
        });

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))
            ->handle(app(\App\Services\Messaging\WhatsAppMessageService::class));

        $this->assertDatabaseHas('restaurant_reservation_notifications', ['id' => $notification->id, 'status' => 'needs_staff_action', 'failure_reason' => 'conversation_handed_over']);
    }

    public function test_missing_open_conversation_requires_staff_follow_up(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-no-conversation');
        $notification = TenantContext::runForTenant($tenant->id, function () use ($customer): RestaurantReservationNotification {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-no-conversation');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            return RestaurantReservationNotification::query()->create(['restaurant_reservation_id' => $reservation->id, 'event' => 'confirmed', 'status' => 'pending']);
        });

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))
            ->handle(app(\App\Services\Messaging\WhatsAppMessageService::class));

        $this->assertDatabaseHas('restaurant_reservation_notifications', ['id' => $notification->id, 'status' => 'needs_staff_action', 'failure_reason' => 'no_open_conversation']);
    }

    public function test_duplicate_reservation_notification_job_does_not_send_again_after_queued(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-duplicate');
        [$notification, $messageCount] = TenantContext::runForTenant($tenant->id, function () use ($customer): array {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-duplicate');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            $conversation = Conversation::query()->create(['customer_id' => $customer->id, 'status' => 'open', 'automation_state' => 'AUTO_ACTIVE', 'last_message_at' => now()]);
            Message::query()->create(['conversation_id' => $conversation->id, 'direction' => 'inbound', 'message_type' => 'text', 'body' => 'Please book a table', 'sent_at' => now()->subMinutes(5)]);
            $existingMessage = Message::query()->create(['conversation_id' => $conversation->id, 'direction' => 'outbound', 'message_type' => 'text', 'body' => 'Reservation confirmed', 'delivery_status' => 'pending']);
            $notification = RestaurantReservationNotification::query()->create(['restaurant_reservation_id' => $reservation->id, 'event' => 'confirmed', 'status' => 'queued', 'message_id' => $existingMessage->id]);
            return [$notification, Message::query()->count()];
        });

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))
            ->handle(app(\App\Services\Messaging\WhatsAppMessageService::class));

        $this->assertSame($messageCount, TenantContext::runForTenant($tenant->id, fn (): int => Message::query()->count()));
        $this->assertDatabaseHas('restaurant_reservation_notifications', ['id' => $notification->id, 'status' => 'queued']);
    }


    public function test_inactive_paid_access_flags_reservation_notification_for_staff_without_sending(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-paid-access-inactive');
        $notification = TenantContext::runForTenant($tenant->id, function () use ($customer): RestaurantReservationNotification {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)
                ->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-paid-access-inactive');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);

            return RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'pending',
            ]);
        });

        \App\Models\TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->update(['ends_at' => now()->subMinute()]);
        $messenger = \Mockery::mock(\App\Services\Messaging\WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))->handle($messenger);

        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'needs_staff_action',
            'failure_reason' => 'paid_access_inactive',
        ]);
    }

    public function test_stale_processing_reservation_notification_is_flagged_for_staff_without_resending(): void
    {
        CarbonImmutable::setTestNow('2026-12-01 08:00:00');
        [$tenant, $customer] = $this->workspace('reservation-notification-stale');

        $notification = TenantContext::runForTenant($tenant->id, function () use ($customer): RestaurantReservationNotification {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)
                ->requestReservation($customer->id, '2026-12-02 19:00', 2, 'notification-stale');
            app(RestaurantReservationService::class)->confirm($reservation->id);

            return RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'processing',
            ]);
        });

        \Illuminate\Support\Facades\DB::table('restaurant_reservation_notifications')
            ->where('id', $notification->id)
            ->update(['updated_at' => now()->subMinutes(11)]);

        $this->artisan('restaurant-reservations:reconcile-stale-processing', ['--tenant' => $tenant->id])
            ->expectsOutput('Flagged 1 stale reservation notification(s) for staff review; none were resent.')
            ->assertSuccessful();

        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'needs_staff_action',
            'failure_reason' => 'worker_terminated_manual_review_required',
        ]);
    }


    public function test_restaurant_reservations_respect_split_hours_and_overnight_previous_day_window(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-split-overnight-hours');
        TenantContext::runForTenant($tenant->id, function () use ($customer): void {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $service = app(RestaurantReservationService::class);

            try {
                $service->requestReservation($customer->id, '2026-12-02 12:30', 2, 'restaurant-lunch-gap');
                $this->fail('Reservations must not cross the closed lunch gap.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('starts_at', $exception->errors());
            }

            $splitShift = $service->requestReservation($customer->id, '2026-12-02 13:00', 2, 'restaurant-afternoon-shift');
            $this->assertSame('pending_confirmation', $splitShift->status);

            BusinessHour::query()->create([
                'weekday' => 1,
                'interval_index' => 0,
                'is_closed' => false,
                'opens_at' => '22:00:00',
                'closes_at' => '02:00:00',
            ]);
            $overnight = $service->requestReservation($customer->id, '2026-12-02 00:30', 2, 'restaurant-overnight');
            $this->assertSame('pending_confirmation', $overnight->status);
            $this->assertSame('2026-12-02 02:00:00', $overnight->ends_at->format('Y-m-d H:i:s'));
        });
    }

    public function test_reservation_notification_requires_restaurant_operations_entitlement(): void
    {
        [$tenant, $customer] = $this->workspace('reservation-notification-feature-disabled');
        [$notification, $subscription] = TenantContext::runForTenant($tenant->id, function () use ($customer): array {
            RestaurantTable::query()->create(['name' => 'Table A', 'capacity' => 4, 'active' => true]);
            $this->openingHours();
            $reservation = app(RestaurantReservationService::class)
                ->requestReservation($customer->id, '2026-12-02 19:00', 2, 'reservation-feature-disabled');
            $reservation = app(RestaurantReservationService::class)->confirm($reservation->id);
            $notification = RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id,
                'event' => 'confirmed',
                'status' => 'pending',
            ]);

            return [
                $notification,
                \App\Models\TenantSubscription::query()->where('tenant_id', app(TenantContext::class)->id())->firstOrFail(),
            ];
        });

        $subscription->forceFill([
            'plan_snapshot' => array_merge($subscription->plan_snapshot ?? [], [
                'feature_entitlements' => ['restaurant_operations' => false],
                'feature_entitlements_enforced' => true,
            ]),
        ])->save();

        $messenger = \Mockery::mock(\App\Services\Messaging\WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new SendRestaurantReservationNotification($tenant->id, $notification->id))
            ->handle($messenger);

        $this->assertDatabaseHas('restaurant_reservation_notifications', [
            'id' => $notification->id,
            'status' => 'needs_staff_action',
            'message_id' => null,
            'failure_reason' => 'feature_not_enabled',
        ]);
    }

    private function workspace(string $slug): array
    {
        CarbonImmutable::setTestNow('2026-12-01 08:00:00');
        $tenant = Tenant::query()->create(['name' => 'Restaurant '.$slug, 'slug' => $slug]);
        $tenant->forceFill(['business_type' => 'restaurant', 'timezone' => 'UTC'])->save();
        $this->activatePaidWorkspace($tenant);
        $customer = TenantContext::runForTenant($tenant->id, fn () => Customer::query()->create([
            'whatsapp_wa_id' => '1555'.substr(hash('sha256', $slug), 0, 10),
            'display_name' => 'Test Guest',
        ]));

        return [$tenant, $customer];
    }

    private function openingHours(): void
    {
        BusinessHour::query()->create([
            'weekday' => 2,
            'interval_index' => 0,
            'is_closed' => false,
            'opens_at' => '10:00:00',
            'closes_at' => '12:30:00',
        ]);
        BusinessHour::query()->create([
            'weekday' => 2,
            'interval_index' => 1,
            'is_closed' => false,
            'opens_at' => '13:00:00',
            'closes_at' => '23:00:00',
        ]);
    }
}
