<?php

namespace Tests\Feature;

use App\Enums\MessageActor;
use App\Jobs\ProcessAppointmentReminder;
use App\Jobs\DeliverWhatsAppMessage;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\BusinessHour;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffService;
use App\Models\StaffWorkingHour;
use App\Models\Tenant;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppTemplate;
use App\Services\Booking\AppointmentBookingService;
use App\Services\Booking\AppointmentLifecycleService;
use App\Services\Messaging\WhatsAppMessageService;
use App\Services\Meta\MetaWhatsAppGraphApi;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AppointmentReminderJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 06:00:00 UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_reminder_is_held_when_no_approved_template_is_configured(): void
    {
        [$tenant, $appointment, $reminder, $conversation] = $this->confirmedReminder('reminder-window-closed', 'AUTO_ACTIVE', 25);
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessAppointmentReminder($tenant->id, $reminder->id))->handle($messenger);

        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'blocked_template_required',
            'last_error' => 'approved_template_unavailable',
        ]);
    }

    public function test_reminder_does_not_override_human_handover(): void
    {
        [$tenant, $appointment, $reminder] = $this->confirmedReminder('reminder-human-handover', 'HUMAN_ACTIVE', 1);
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendText');

        (new ProcessAppointmentReminder($tenant->id, $reminder->id))->handle($messenger);

        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'blocked_handover',
            'last_error' => 'conversation_is_under_human_control',
        ]);
    }

    public function test_text_reminder_cannot_be_attached_to_another_customers_conversation(): void
    {
        [$tenant, $appointment, $reminder] = $this->confirmedReminder('reminder-customer-isolation', 'AUTO_ACTIVE', 1);

        $otherConversation = TenantContext::runForTenant($tenant->id, function (): Conversation {
            $otherCustomer = Customer::query()->create(['whatsapp_wa_id' => '923009998877']);

            return Conversation::query()->create([
                'customer_id' => $otherCustomer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now(),
            ]);
        });

        $messenger = app(WhatsAppMessageService::class);

        try {
            TenantContext::runForTenant($tenant->id, fn () => $messenger->sendText(
                $otherConversation,
                'Appointment reminder',
                MessageActor::Automation,
                null,
                null,
                $reminder->id,
            ));
            $this->fail('A reminder must never be attached to a different customer conversation.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('reminder', $exception->errors());
        }

        $this->assertDatabaseMissing('messages', ['reminder_id' => $reminder->id]);
    }

    public function test_reminder_uses_idempotent_whatsapp_sender_and_records_provider_message(): void
    {
        [$tenant, $appointment, $reminder, $conversation] = $this->confirmedReminder('reminder-send-success', 'AUTO_ACTIVE', 1);
        $outbound = new Message();
        $outbound->forceFill([
            'delivery_status' => 'sent',
            'provider_message_id' => 'wamid.reminder.123',
            'sent_at' => now(),
        ]);

        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $template = TenantContext::runForTenant($tenant->id, function () {
            $connection = WhatsAppConnection::query()->firstOrFail();
            return WhatsAppTemplate::query()->create([
                'whatsapp_connection_id' => $connection->id,
                'provider_template_id' => 'reminder-template-provider-id',
                'name' => 'appointment_reminder',
                'language' => 'en_US',
                'category' => 'UTILITY',
                'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Your {{1}} appointment is at {{2}}.']],
                'synced_at' => now(),
            ]);
        });

        $messenger->shouldReceive('sendTemplate')
            ->once()
            ->with(
                Mockery::type(Conversation::class),
                Mockery::type(WhatsAppTemplate::class),
                ['Consultation', 'Tue, 24 Nov 2026 10:00'],
                $reminder->id,
            )
            ->andReturn($outbound);

        (new ProcessAppointmentReminder($tenant->id, $reminder->id))->handle($messenger);

        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'sent',
            'provider_message_id' => 'wamid.reminder.123',
        ]);
    }


    public function test_reminder_stays_processing_until_the_outbox_worker_confirms_delivery(): void
    {
        [$tenant, $appointment, $reminder, $conversation] = $this->confirmedReminder('reminder-outbox-delivery', 'AUTO_ACTIVE', 1);
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake([
            'https://graph.facebook.com/v24.0/123456789012345/messages' => Http::response([
                'messages' => [['id' => 'wamid.reminder-outbox']],
            ], 200),
        ]);

        $template = TenantContext::runForTenant($tenant->id, function () {
            $connection = WhatsAppConnection::query()->firstOrFail();
            return WhatsAppTemplate::query()->create([
                'whatsapp_connection_id' => $connection->id,
                'provider_template_id' => 'reminder-outbox-provider-id',
                'name' => 'appointment_reminder',
                'language' => 'en_US',
                'category' => 'UTILITY',
                'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Your {{1}} appointment is at {{2}}.']],
                'synced_at' => now(),
            ]);
        });

        (new ProcessAppointmentReminder($tenant->id, $reminder->id))->handle(app(WhatsAppMessageService::class));

        $message = TenantContext::runForTenant($tenant->id, fn () => Message::query()->where('reminder_id', $reminder->id)->firstOrFail());
        $this->assertSame('pending', $message->delivery_status);
        $this->assertDatabaseHas('appointment_reminders', ['id' => $reminder->id, 'status' => 'processing']);

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertDatabaseHas('messages', [
            'id' => $message->id,
            'delivery_status' => 'sent',
            'provider_message_id' => 'wamid.reminder-outbox',
        ]);
        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'sent',
            'provider_message_id' => 'wamid.reminder-outbox',
        ]);
    }

    public function test_reminder_job_cannot_process_another_tenants_reminder(): void
    {
        [$ownerTenant, $appointment, $reminder] = $this->confirmedReminder('reminder-owner-tenant', 'AUTO_ACTIVE', 1);
        $otherTenant = Tenant::query()->create([
            'name' => 'Different Reminder Workspace',
            'slug' => 'reminder-other-tenant',
        ]);
        $messenger = Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldNotReceive('sendTemplate');

        (new ProcessAppointmentReminder($otherTenant->id, $reminder->id))->handle($messenger);

        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'queued',
        ]);
        $this->assertFalse(app()->bound(TenantContext::class), 'A completed reminder job must not leak tenant context.');
    }

    public function test_late_failed_queue_callback_cannot_overwrite_cancelled_reminder(): void
    {
        [$tenant, $appointment, $reminder] = $this->confirmedReminder('reminder-cancel-before-failed-callback', 'AUTO_ACTIVE', 1);

        TenantContext::runForTenant($tenant->id, function () use ($appointment, $reminder): void {
            $reminder->forceFill(['status' => 'processing'])->save();
            app(AppointmentLifecycleService::class)->cancelAfterCalendarDeletion($appointment->id);
        });

        (new ProcessAppointmentReminder($tenant->id, $reminder->id))->failed(new \RuntimeException('Late queue failure'));

        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'cancelled',
            'last_error' => null,
        ]);
    }

    public function test_scheduler_recovers_queue_exhausted_reminders_only_when_no_outbox_message_exists(): void
    {
        [$tenant, $appointment, $retryable, $conversation] = $this->confirmedReminder('reminder-safe-recovery', 'AUTO_ACTIVE', 1);
        $outboxOwned = TenantContext::runForTenant($tenant->id, fn () =>
            AppointmentReminder::query()->where('appointment_id', $appointment->id)
                ->where('reminder_type', '24_hours')->firstOrFail());

        TenantContext::runForTenant($tenant->id, function () use ($retryable, $outboxOwned, $conversation): void {
            $retryable->forceFill([
                'status' => 'failed',
                'last_error' => 'queue_attempts_exhausted',
                'attempts' => 3,
                'scheduled_at' => now()->subMinute(),
            ])->save();
            $outboxOwned->forceFill([
                'status' => 'failed',
                'last_error' => 'queue_attempts_exhausted',
                'attempts' => 3,
                'scheduled_at' => now()->subMinute(),
            ])->save();

            Message::query()->create([
                'conversation_id' => $conversation->id,
                'reminder_id' => $outboxOwned->id,
                'direction' => 'outbound',
                'message_type' => 'template',
                'body' => 'Appointment reminder',
                'delivery_status' => 'unknown',
                'metadata' => ['actor' => 'automation'],
            ]);
        });

        Queue::fake();

        $this->artisan('appointments:dispatch-reminders', ['--tenant' => $tenant->id])
            ->expectsOutput('Dispatched 1 appointment reminder job(s).')
            ->assertExitCode(0);

        Queue::assertPushed(ProcessAppointmentReminder::class, 1);
        Queue::assertPushed(ProcessAppointmentReminder::class, fn (ProcessAppointmentReminder $job): bool =>
            $job->tenantId === $tenant->id && $job->reminderId === $retryable->id);

        $this->assertDatabaseHas('appointment_reminders', ['id' => $retryable->id, 'status' => 'queued']);
        $this->assertDatabaseHas('appointment_reminders', ['id' => $outboxOwned->id, 'status' => 'failed']);
    }

    public function test_scheduler_dispatches_due_reminders_in_a_tenant_scoped_batch(): void
    {
        [$tenant, $appointment, $reminder] = $this->confirmedReminder('reminder-scheduler', 'AUTO_ACTIVE', 1);
        TenantContext::runForTenant($tenant->id, function () use ($reminder): void {
            $reminder->forceFill(['status' => 'pending', 'queued_at' => null, 'scheduled_at' => now()->subMinute()])->save();
        });

        Queue::fake();

        $this->artisan('appointments:dispatch-reminders', ['--tenant' => $tenant->id])
            ->expectsOutput('Dispatched 1 appointment reminder job(s).')
            ->assertExitCode(0);

        Queue::assertPushed(ProcessAppointmentReminder::class, fn (ProcessAppointmentReminder $job): bool => $job->tenantId === $tenant->id
            && $job->reminderId === $reminder->id);
        $this->assertDatabaseHas('appointment_reminders', ['id' => $reminder->id, 'status' => 'queued']);
    }

    public function test_scheduler_defers_due_reminders_while_paid_access_is_inactive(): void
    {
        [$tenant, $appointment, $reminder] = $this->confirmedReminder('reminder-scheduler-inactive', 'AUTO_ACTIVE', 1);
        \App\Models\TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->update(['ends_at' => now()->subMinute()]);

        Queue::fake();

        $this->artisan('appointments:dispatch-reminders', ['--tenant' => $tenant->id])
            ->expectsOutput('Dispatched 0 appointment reminder job(s).')
            ->assertExitCode(0);

        Queue::assertNotPushed(ProcessAppointmentReminder::class);
        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'queued',
        ]);
    }

    public function test_outbox_worker_does_not_send_a_queued_reminder_after_customer_anonymization(): void
    {
        [$tenant, $appointment, $reminder, $conversation] = $this->confirmedReminder('reminder-customer-deleted-before-delivery', 'AUTO_ACTIVE', 1);

        $message = TenantContext::runForTenant($tenant->id, function () use ($appointment, $reminder, $conversation): Message {
            $reminder->forceFill(['status' => 'processing'])->save();
            $appointment->customer()->update(['whatsapp_wa_id' => 'deleted-'.str()->uuid()]);

            return Message::query()->create([
                'conversation_id' => $conversation->id,
                'reminder_id' => $reminder->id,
                'direction' => 'outbound',
                'message_type' => 'template',
                'body' => 'Appointment reminder',
                'delivery_status' => 'pending',
                'metadata' => ['actor' => 'automation'],
            ]);
        });

        Http::fake();

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertDatabaseHas('messages', [
            'id' => $message->id,
            'delivery_status' => 'failed',
        ]);
        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'cancelled',
        ]);
        Http::assertNothingSent();
    }

    public function test_outbox_worker_does_not_send_a_queued_text_reply_after_customer_anonymization(): void
    {
        [$tenant, $appointment, $reminder, $conversation] = $this->confirmedReminder('text-customer-deleted-before-delivery', 'AUTO_ACTIVE', 1);

        $message = TenantContext::runForTenant($tenant->id, function () use ($appointment, $conversation): Message {
            $appointment->customer()->update(['whatsapp_wa_id' => 'deleted-'.str()->uuid()]);

            return Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Private reply',
                'delivery_status' => 'pending',
                'metadata' => ['actor' => 'automation'],
            ]);
        });

        Http::fake();

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertDatabaseHas('messages', [
            'id' => $message->id,
            'delivery_status' => 'failed',
        ]);
        Http::assertNothingSent();
    }

    public function test_outbox_worker_does_not_send_queued_reminder_after_appointments_feature_is_disabled(): void
    {
        [$tenant, $appointment, $reminder, $conversation] = $this->confirmedReminder('reminder-feature-disabled-before-delivery', 'AUTO_ACTIVE', 1);

        $message = TenantContext::runForTenant($tenant->id, function () use ($reminder, $conversation): Message {
            $reminder->forceFill(['status' => 'processing'])->save();

            return Message::query()->create([
                'conversation_id' => $conversation->id,
                'reminder_id' => $reminder->id,
                'direction' => 'outbound',
                'message_type' => 'template',
                'body' => 'Appointment reminder',
                'delivery_status' => 'pending',
                'metadata' => ['actor' => 'automation'],
            ]);
        });

        $features = Mockery::mock(\App\Services\Billing\FeatureEntitlement::class);
        $features->shouldReceive('allows')->once()
            ->with(Mockery::type(Tenant::class), 'appointments')
            ->andReturn(false);
        $this->app->instance(\App\Services\Billing\FeatureEntitlement::class, $features);

        Http::fake();

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertSame('failed', $message->fresh()->delivery_status);
                $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => 'failed',
            'last_error' => 'feature_not_enabled:appointments',
        ]);
        Http::assertNothingSent();
    }

    public function test_outbox_worker_blocks_queued_commerce_notification_when_feature_is_disabled(): void
    {
        [$tenant, , , $conversation] = $this->confirmedReminder('commerce-feature-disabled-before-delivery', 'AUTO_ACTIVE', 1);
        $message = TenantContext::runForTenant($tenant->id, function () use ($conversation): Message {
            return Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Order update',
                'delivery_status' => 'pending',
                'metadata' => [
                    'actor' => 'automation',
                    'whatsapp_connection_id' => WhatsAppConnection::query()->value('id'),
                    'commerce_notification_id' => (string) \Illuminate\Support\Str::uuid(),
                ],
            ]);
        });

        $features = Mockery::mock(\App\Services\Billing\FeatureEntitlement::class);
        $features->shouldReceive('allows')->once()->with(Mockery::type(Tenant::class), 'commerce')->andReturn(false);
        $this->app->instance(\App\Services\Billing\FeatureEntitlement::class, $features);
        Http::fake();

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertSame('failed', $message->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_outbox_worker_blocks_queued_restaurant_notification_when_feature_is_disabled(): void
    {
        [$tenant, , , $conversation] = $this->confirmedReminder('restaurant-feature-disabled-before-delivery', 'AUTO_ACTIVE', 1);
        $message = TenantContext::runForTenant($tenant->id, function () use ($conversation): Message {
            return Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Reservation update',
                'delivery_status' => 'pending',
                'metadata' => [
                    'actor' => 'automation',
                    'whatsapp_connection_id' => WhatsAppConnection::query()->value('id'),
                    'restaurant_notification_id' => (string) \Illuminate\Support\Str::uuid(),
                ],
            ]);
        });

        $features = Mockery::mock(\App\Services\Billing\FeatureEntitlement::class);
        $features->shouldReceive('allows')->once()->with(Mockery::type(Tenant::class), 'restaurant_operations')->andReturn(false);
        $this->app->instance(\App\Services\Billing\FeatureEntitlement::class, $features);
        Http::fake();

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertSame('failed', $message->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_template_reminder_replay_returns_existing_outbox_message(): void
    {
        [$tenant, $appointment, $reminder, $conversation] = $this->confirmedReminder('template-reminder-replay', 'AUTO_ACTIVE', 30);

        [$template, $existing] = TenantContext::runForTenant($tenant->id, function () use ($reminder, $conversation): array {
            $reminder->forceFill(['status' => 'processing'])->save();
            $connection = WhatsAppConnection::query()->firstOrFail();
            $template = WhatsAppTemplate::query()->create([
                'whatsapp_connection_id' => $connection->id,
                'provider_template_id' => 'reminder-replay-provider-id',
                'name' => 'appointment_reminder',
                'language' => 'en_US',
                'category' => 'UTILITY',
                'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Your {{1}} appointment is coming up.']],
                'synced_at' => now(),
            ]);
            $existing = Message::query()->create([
                'conversation_id' => $conversation->id,
                'reminder_id' => $reminder->id,
                'direction' => 'outbound',
                'message_type' => 'template',
                'body' => 'WhatsApp template: appointment_reminder',
                'delivery_status' => 'pending',
                'metadata' => ['whatsapp_connection_id' => $connection->id, 'whatsapp_template_id' => $template->id, 'template_name' => $template->name, 'actor' => 'automation'],
            ]);
            return [$template, $existing];
        });

        $result = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
            ->sendTemplate($conversation, $template, ['Consultation'], $reminder->id));

        $this->assertSame($existing->id, $result->id);
        $this->assertSame(1, TenantContext::runForTenant($tenant->id, fn () => Message::query()->where('reminder_id', $reminder->id)->count()));
    }

    private function confirmedReminder(string $slug, string $automationState, int $inboundAgeHours): array
    {
        $tenant = Tenant::query()->create([
            'name' => 'Reminder Workspace',
            'slug' => $slug,
            'timezone' => 'Asia/Karachi',
        ]);
        $this->activatePaidWorkspace($tenant);

        [$service, $staff, $customer, $conversation] = TenantContext::runForTenant($tenant->id, function () use ($automationState, $inboundAgeHours): array {
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012345',
                'waba_id' => '987654321098765',
                'access_token' => 'reminder-long-lived-access-token',
                'status' => 'active',
                'verified_at' => now(),
            ]);
            $service = Service::query()->create([
                'name' => 'Consultation',
                'price_amount' => '100.00',
                'currency' => 'PKR',
                'duration_minutes' => 30,
                'buffer_before_minutes' => 0,
                'buffer_after_minutes' => 0,
                'active' => true,
            ]);
            $staff = Staff::query()->create(['name' => 'Reminder Staff', 'active' => true]);
            StaffService::query()->create(['staff_id' => $staff->id, 'service_id' => $service->id]);
            BusinessHour::query()->create(['weekday' => 1, 'is_closed' => false, 'opens_at' => '09:00', 'closes_at' => '17:00']);
            StaffWorkingHour::query()->create(['staff_id' => $staff->id, 'weekday' => 1, 'is_closed' => false, 'opens_at' => '09:00', 'closes_at' => '17:00']);
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001112233']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => $automationState,
                'last_message_at' => now(),
            ]);
            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Hello',
                'delivery_status' => 'received',
                'sent_at' => now()->subHours($inboundAgeHours),
            ]);

            return [$service, $staff, $customer, $conversation];
        });

        $appointment = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentBookingService::class)->createHold(
            $customer->id,
            $service->id,
            $staff->id,
            CarbonImmutable::parse('2026-11-24 10:00:00', 'Asia/Karachi'),
            'reminder-booking-'.$slug,
        ));

        TenantContext::runForTenant($tenant->id, function () use ($appointment): void {
            $lifecycle = app(AppointmentLifecycleService::class);
            $lifecycle->markCalendarPending($appointment->id);
            $lifecycle->confirmAfterCalendarSync($appointment->id, 'google-event-'.$appointment->id);
        });

        $reminder = TenantContext::runForTenant($tenant->id, function () use ($appointment): AppointmentReminder {
            $reminder = AppointmentReminder::query()->where('appointment_id', $appointment->id)->where('reminder_type', '2_hours')->firstOrFail();
            $reminder->forceFill([
                'scheduled_at' => now()->subMinute(),
                'status' => 'queued',
                'queued_at' => now(),
            ])->save();

            return $reminder;
        });

        return [$tenant, $appointment, $reminder, $conversation];
    }
}
