<?php

namespace Tests\Feature;

use App\Enums\MessageActor;
use App\Jobs\DeliverWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\ProfessionalServiceLead;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\WhatsAppConnection;
use App\Services\Messaging\WhatsAppMessageService;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Services\Meta\MetaWhatsAppGraphApi;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WhatsAppMessageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_outbound_text_is_rejected_after_customer_opts_out(): void
    {
        Queue::fake();
        $tenant = $this->workspace('send-text-opted-out');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subHour());

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            Customer::query()->whereKey($conversation->customer_id)->update(['whatsapp_opted_out_at' => now()]);
        });

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
                ->sendText($conversation, 'This must not be queued.'));
            $this->fail('An opted-out customer must not receive a new outbound message.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('message', $exception->errors());
        }

        $this->assertDatabaseCount('messages', 1);
        Queue::assertNothingPushed();
    }

    public function test_queued_outbound_message_is_suppressed_if_customer_opts_out_before_delivery(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake();

        $tenant = $this->workspace('queued-send-opted-out');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subHour());
        [$message, $connection] = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $customer = Customer::query()->findOrFail($conversation->customer_id);
            $customer->forceFill(['whatsapp_opted_out_at' => now()])->save();
            $connection = WhatsAppConnection::query()->where('status', 'active')->firstOrFail();
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Previously queued reply',
                'delivery_status' => 'pending',
                'metadata' => ['whatsapp_connection_id' => $connection->id, 'actor' => 'automation'],
            ]);
            return [$message, $connection];
        });

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertSame('failed', TenantContext::runForTenant($tenant->id, fn () => $message->fresh()->delivery_status));
        Http::assertNothingSent();
    }

    public function test_automation_can_send_text_inside_the_customer_service_window(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake(function () {
            // RefreshDatabase keeps one outer test transaction open. The
            // delivery guard deliberately holds a second transaction and the
            // customer row lock until the provider request has an outcome.
            $this->assertSame(2, DB::transactionLevel());

            return Http::response([
                'messages' => [['id' => 'wamid.outbound-1']],
            ], 200);
        });

        $tenant = $this->workspace('send-text-success');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subHour());

        $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)->sendText($conversation, 'Thanks for contacting us.'));

        $this->assertSame('pending', $message->delivery_status);
        Queue::assertPushed(DeliverWhatsAppMessage::class, fn (DeliverWhatsAppMessage $job): bool => $job->tenantId === $tenant->id && $job->messageId === $message->id);
        $deliveryJob = new DeliverWhatsAppMessage($tenant->id, $message->id);
        $deliveryJob->handle(app(MetaWhatsAppGraphApi::class));
        $deliveryJob->handle(app(MetaWhatsAppGraphApi::class));
        $message->refresh();
        $this->assertSame('sent', $message->delivery_status);
        $this->assertSame('wamid.outbound-1', $message->provider_message_id);
        Http::assertSentCount(1);
        $this->assertSame('Thanks for contacting us.', $message->body);
        $this->assertSame('outbound', $message->direction);
        $this->assertStringNotContainsString('Thanks for contacting us.', (string) $message->getRawOriginal('body'));

        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v24.0/123456789012345/messages'
            && $request['messaging_product'] === 'whatsapp'
            && $request['to'] === '923001112233'
            && $request['type'] === 'text'
            && $request['text']['body'] === 'Thanks for contacting us.');
    }

    public function test_reply_uses_the_same_business_number_that_received_the_inbound_message(): void
    {
        Queue::fake();
        $tenant = $this->workspace('originating-phone-binding');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subMinutes(5), '123456789012345');

        $message = TenantContext::runForTenant($tenant->id, function () use ($conversation): Message {
            $originalConnection = WhatsAppConnection::query()
                ->where('phone_number_id', '123456789012345')
                ->firstOrFail();
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012346',
                'waba_id' => '987654321098765',
                'access_token' => 'another-long-lived-access-token',
                'status' => 'active',
            ]);
            $inbound = Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'inbound')
                ->firstOrFail();
            $inbound->forceFill(['metadata' => ['_origin_phone_number_id' => '123456789012345']])->save();

            $outbound = app(WhatsAppMessageService::class)->sendText($conversation, 'Reply on original number');
            $this->assertSame($originalConnection->id, $outbound->metadata['whatsapp_connection_id']);

            return $outbound;
        });

        $this->assertSame('pending', $message->delivery_status);
        Queue::assertPushed(DeliverWhatsAppMessage::class, 1);
    }

    public function test_recent_inbound_without_sent_at_uses_created_at_for_customer_service_window(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake();

        $tenant = $this->workspace('send-text-missing-sent-at');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subMinutes(5));

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'inbound')
                ->update(['sent_at' => null, 'created_at' => now()->subMinutes(5)]);
        });

        $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
            ->sendText($conversation, 'Legacy inbound timestamp fallback'));

        $this->assertSame('pending', $message->delivery_status);
        Queue::assertPushed(DeliverWhatsAppMessage::class, fn (DeliverWhatsAppMessage $job): bool => $job->tenantId === $tenant->id && $job->messageId === $message->id);
        Http::assertNothingSent();
    }

    public function test_free_form_text_is_blocked_after_the_24_hour_window(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Http::fake();

        $tenant = $this->workspace('send-text-expired');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subHours(25));

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)->sendText($conversation, 'Late reply'));
            $this->fail('An expired customer service window must require an approved template.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('message', $exception->errors());
        }

        $this->assertDatabaseCount('messages', 1);
        Http::assertNothingSent();
    }

    public function test_old_inbound_without_sent_at_still_requires_approved_template(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Http::fake();

        $tenant = $this->workspace('send-text-old-missing-sent-at');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subHours(25));

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'inbound')
                ->update(['sent_at' => null, 'created_at' => now()->subHours(25)]);
        });

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
                ->sendText($conversation, 'Expired legacy inbound timestamp'));
            $this->fail('An old inbound created_at must not reopen the 24-hour service window.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('message', $exception->errors());
        }

        $this->assertDatabaseCount('messages', 1);
        Http::assertNothingSent();
    }

    public function test_automation_cannot_send_after_human_handover_but_staff_can_reply(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake([
            'https://graph.facebook.com/v24.0/*/messages' => Http::response([
                'messages' => [['id' => 'wamid.staff-reply-1']],
            ], 200),
        ]);

        $tenant = $this->workspace('send-text-handover');
        $conversation = $this->conversation($tenant->id, 'HUMAN_ACTIVE', now()->subMinutes(30));

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)->sendText($conversation, 'AI reply'));
            $this->fail('Automation must be blocked during human handover.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('conversation', $exception->errors());
        }

        $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)->sendText(
            $conversation,
            'Staff reply',
            MessageActor::Staff,
        ));

        $this->assertSame('pending', $message->delivery_status);
        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $conversation->forceFill([
                'automation_state' => 'AUTO_ACTIVE',
                'assigned_user_id' => null,
            ])->save();
        });
        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));
        $message->refresh();
        $this->assertSame('sent', $message->delivery_status);
        $this->assertSame('wamid.staff-reply-1', $message->provider_message_id);
        $this->assertDatabaseCount('messages', 2);
    }

    public function test_queued_automation_reply_is_cancelled_if_staff_takes_over_before_delivery(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake();

        $tenant = $this->workspace('send-text-handover-before-delivery');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subMinutes(5));

        $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
            ->sendText($conversation, 'Automated reply queued'));

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $conversation->forceFill(['automation_state' => 'HUMAN_ACTIVE'])->save();
        });

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertDatabaseHas('messages', [
            'id' => $message->id,
            'delivery_status' => 'failed',
        ]);
        Http::assertNothingSent();
    }

    public function test_ambiguous_meta_timeout_is_recorded_without_automatic_resend(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));

        $tenant = $this->workspace('send-text-timeout');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subMinutes(5));

        $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)->sendText($conversation, 'May have been sent'));

        $this->assertSame('pending', $message->delivery_status);
        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));
        $message->refresh();
        $this->assertSame('unknown', $message->delivery_status);
        $this->assertNull($message->provider_message_id);
        $this->assertDatabaseCount('messages', 2);
    }


    public function test_provider_rejections_and_ambiguous_responses_keep_safe_delivery_states(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();

        $sequence = Http::sequence()
            ->push(['error' => ['message' => 'Invalid parameter']], 400)
            ->push(['error' => ['message' => 'Request timed out']], 408)
            ->push(['error' => ['message' => 'Rate limited']], 429)
            ->push(['error' => ['message' => 'Temporary provider failure']], 503)
            ->push(['messages' => []], 200);
        Http::fake(['https://graph.facebook.com/v24.0/*' => $sequence]);

        $cases = [
            ['provider-400', 'failed'],
            ['provider-408', 'unknown'],
            ['provider-429', 'unknown'],
            ['provider-503', 'unknown'],
            ['provider-missing-id', 'unknown'],
        ];

        foreach ($cases as $index => [$slug, $expectedStatus]) {
            $tenant = $this->workspace($slug);
            $phoneNumberId = '123456789012'.str_pad((string) ($index + 346), 3, '0', STR_PAD_LEFT);
            $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subMinutes(5), $phoneNumberId);
            $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
                ->sendText($conversation, 'Delivery classification check'));

            (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

            $this->assertDatabaseHas('messages', [
                'id' => $message->id,
                'delivery_status' => $expectedStatus,
            ]);
        }

        Http::assertSentCount(5);
    }

    public function test_approved_template_can_be_sent_with_exact_body_parameter_mapping(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake([
            'https://graph.facebook.com/v24.0/123456789012345/messages' => Http::response([
                'messages' => [['id' => 'wamid.template-1']],
            ], 200),
        ]);

        $tenant = $this->workspace('send-template-success');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subDays(3));
        $template = TenantContext::runForTenant($tenant->id, function () {
            $connection = WhatsAppConnection::query()->firstOrFail();
            return WhatsAppTemplate::query()->create([
                'whatsapp_connection_id' => $connection->id,
                'provider_template_id' => 'meta-template-1',
                'name' => 'appointment_reminder',
                'language' => 'en_US',
                'category' => 'UTILITY',
                'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}, your {{2}} appointment is coming up.']],
                'synced_at' => now(),
            ]);
        });

        $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
            ->sendTemplate($conversation, $template, ['Amina', 'Consultation']));

        $this->assertSame('template', $message->message_type);
        $this->assertSame('pending', $message->delivery_status);
        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));
        $message->refresh();
        $this->assertSame('sent', $message->delivery_status);
        $this->assertSame('wamid.template-1', $message->provider_message_id);
        $this->assertSame('appointment_reminder', $message->metadata['template_name']);

        Http::assertSent(fn ($request) => $request['type'] === 'template'
            && $request['template']['name'] === 'appointment_reminder'
            && $request['template']['language']['code'] === 'en_US'
            && $request['template']['components'][0]['parameters'][0]['text'] === 'Amina'
            && $request['template']['components'][0]['parameters'][1]['text'] === 'Consultation');
    }

    public function test_staff_can_send_approved_template_while_human_handover_is_active(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake([
            'https://graph.facebook.com/v24.0/123456789012345/messages' => Http::response([
                'messages' => [['id' => 'wamid.staff-template-1']],
            ], 200),
        ]);

        $tenant = $this->workspace('staff-send-template');
        $conversation = $this->conversation($tenant->id, 'WAITING_FOR_STAFF', now()->subDays(3));
        $template = TenantContext::runForTenant($tenant->id, function () {
            $connection = WhatsAppConnection::query()->firstOrFail();
            return WhatsAppTemplate::query()->create([
                'whatsapp_connection_id' => $connection->id,
                'provider_template_id' => 'meta-staff-template',
                'name' => 'proposal_follow_up',
                'language' => 'en_US',
                'category' => 'UTILITY',
                'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Your proposal {{1}} is ready.']],
                'synced_at' => now(),
            ]);
        });

        $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
            ->sendTemplate($conversation, $template, ['Project Alpha'], null, MessageActor::Staff));

        $this->assertSame('staff', $message->metadata['actor']);
        $this->assertSame('pending', $message->delivery_status);
        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));
        $this->assertSame('sent', $message->fresh()->delivery_status);
        Http::assertSent(fn ($request) => $request['type'] === 'template'
            && $request['template']['name'] === 'proposal_follow_up');
    }

    public function test_approved_template_http_408_remains_unknown_without_resend(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake([
            'https://graph.facebook.com/v24.0/123456789012345/messages' => Http::response([
                'error' => ['message' => 'Request timed out'],
            ], 408),
        ]);

        $tenant = $this->workspace('template-timeout-408');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subDays(3));
        $template = TenantContext::runForTenant($tenant->id, function () {
            $connection = WhatsAppConnection::query()->firstOrFail();

            return WhatsAppTemplate::query()->create([
                'whatsapp_connection_id' => $connection->id,
                'provider_template_id' => 'meta-template-timeout',
                'name' => 'appointment_reminder',
                'language' => 'en_US',
                'category' => 'UTILITY',
                'status' => 'APPROVED',
                'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}']],
                'synced_at' => now(),
            ]);
        });

        $message = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
            ->sendTemplate($conversation, $template, ['Amina']));

        $job = new DeliverWhatsAppMessage($tenant->id, $message->id);
        $job->handle(app(MetaWhatsAppGraphApi::class));
        $job->handle(app(MetaWhatsAppGraphApi::class));

        $message->refresh();
        $this->assertSame('unknown', $message->delivery_status);
        $this->assertNull($message->provider_message_id);
        Http::assertSentCount(1);
    }

    public function test_template_send_rejects_unapproved_templates_and_incorrect_parameter_count(): void
    {
        Http::fake();
        $tenant = $this->workspace('send-template-invalid');
        $conversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subDays(3));
        $template = TenantContext::runForTenant($tenant->id, function () {
            $connection = WhatsAppConnection::query()->firstOrFail();
            return WhatsAppTemplate::query()->create([
                'whatsapp_connection_id' => $connection->id,
                'provider_template_id' => 'meta-template-2',
                'name' => 'appointment_reminder',
                'language' => 'en_US',
                'category' => 'UTILITY',
                'status' => 'PENDING',
                'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}, your {{2}} appointment is coming up.']],
                'synced_at' => now(),
            ]);
        });

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
                ->sendTemplate($conversation, $template, ['Amina', 'Consultation']));
            $this->fail('Unapproved templates must not be sent.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('template', $exception->errors());
        }

        TenantContext::runForTenant($tenant->id, fn () => $template->forceFill(['status' => 'APPROVED'])->save());
        try {
            TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
                ->sendTemplate($conversation, $template, ['Amina']));
            $this->fail('Every body placeholder must have a parameter.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('parameters', $exception->errors());
        }

        Http::assertNothingSent();
    }

    public function test_monthly_outbound_quota_reserves_pending_messages_and_releases_failed_sends(): void
    {
        Queue::fake();

        $tenant = $this->workspace('monthly-message-quota');
        $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $snapshot = $subscription->plan_snapshot ?? [];
        $snapshot['limits']['whatsapp_messages_per_month'] = 1;
        $subscription->forceFill(['plan_snapshot' => $snapshot])->save();

        $firstConversation = $this->conversation($tenant->id, 'AUTO_ACTIVE', now()->subMinutes(5));
        $firstMessage = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
            ->sendText($firstConversation, 'First outbound message'));

        $secondConversation = TenantContext::runForTenant($tenant->id, function () use ($firstConversation): Conversation {
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012346',
                'waba_id' => '987654321098765',
                'access_token' => 'outbound-long-lived-access-token',
                'status' => 'active',
            ]);

            $conversation = Conversation::query()->create([
                'customer_id' => $firstConversation->customer_id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now()->subMinutes(5),
            ]);

            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Another inbound message',
                'provider_message_id' => 'wamid.monthly-quota-inbound',
                'delivery_status' => 'received',
                'sent_at' => now()->subMinutes(5),
            ]);

            return $conversation;
        });

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
                ->sendText($secondConversation, 'This must exceed the monthly cap'));
            $this->fail('A pending outbound message must reserve the only monthly seat.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('message', $exception->errors());
        }

        TenantContext::runForTenant($tenant->id, fn () => $firstMessage->forceFill(['delivery_status' => 'failed'])->save());

        $secondMessage = TenantContext::runForTenant($tenant->id, fn () => app(WhatsAppMessageService::class)
            ->sendText($secondConversation, 'Allowed after definitive failure'));

        $failedStatus = TenantContext::runForTenant($tenant->id, fn () => $firstMessage->fresh()->delivery_status);
        $this->assertSame('failed', $failedStatus);
        $this->assertSame('pending', $secondMessage->delivery_status);
        $this->assertDatabaseCount('messages', 4);
        Queue::assertPushed(DeliverWhatsAppMessage::class, 2);
    }

    public function test_proposal_becomes_sent_only_after_meta_accepts_the_outbox_message(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Queue::fake();
        Http::fake([
            'https://graph.facebook.com/v24.0/123456789012345/messages' => Http::response([
                'messages' => [['id' => 'wamid.proposal-delivery']],
            ], 200),
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Professional Services Outbound',
            'slug' => 'professional-services-outbound',
            'business_type' => 'professional_services',
        ]);
        $this->activatePaidWorkspace($tenant);
        $conversation = $this->conversation($tenant->id, 'WAITING_FOR_STAFF', now()->subHour());

        [$proposal, $message] = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $user = User::query()->create([
                'name' => 'Proposal Manager',
                'email' => 'proposal-manager-outbound@example.test',
                'password' => 'StrongPassword123',
            ]);
            $lead = ProfessionalServiceLead::query()->create([
                'customer_id' => $conversation->customer_id,
                'conversation_id' => $conversation->id,
                'title' => 'Website project',
                'status' => 'qualified',
            ]);
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Website proposal',
                'scope_summary' => 'Build and launch a website.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Development', 'quantity' => 1, 'unit_amount' => '50000.00']],
            ]);
            $workflow->approve($proposal, $user->id);
            $queued = $workflow->markQueued($proposal);

            $message = app(WhatsAppMessageService::class)->sendText(
                $conversation,
                'Project proposal: Website proposal. Total: 50000.00 PKR.',
                MessageActor::Staff,
            );
            $message->forceFill([
                'metadata' => array_merge($message->metadata ?? [], [
                    'professional_service_proposal_id' => $queued->id,
                ]),
            ])->save();

            return [$queued, $message];
        });

        $this->assertSame('queued', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));
        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        TenantContext::runForTenant($tenant->id, function () use ($proposal, $message): void {
            $this->assertSame('sent', $proposal->fresh()->status);
            $this->assertSame('sent', $message->fresh()->delivery_status);
            $this->assertSame('wamid.proposal-delivery', $message->fresh()->provider_message_id);
            $this->assertDatabaseHas('audit_events', [
                'event' => 'professional_service_proposal.sent',
                'subject_id' => $proposal->id,
            ]);
        });
        Http::assertSentCount(1);
    }

    private function conversation(string $tenantId, string $automationState, $inboundAt, string $phoneNumberId = '123456789012345'): Conversation
    {
        return TenantContext::runForTenant($tenantId, function () use ($automationState, $inboundAt, $phoneNumberId): Conversation {
            WhatsAppConnection::query()->create([
                'phone_number_id' => $phoneNumberId,
                'waba_id' => '987654321098765',
                'access_token' => 'outbound-long-lived-access-token',
                'status' => 'active',
            ]);

            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001112233']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => $automationState,
                'last_message_at' => $inboundAt,
            ]);

            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Hello',
                'provider_message_id' => 'wamid.inbound-'.str_replace('.', '-', (string) $inboundAt->timestamp),
                'delivery_status' => 'received',
                'sent_at' => $inboundAt,
            ]);

            return $conversation;
        });
    }

    private function workspace(string $slug): Tenant
    {
        $tenant = Tenant::query()->create([
            'name' => 'Outbound Workspace',
            'slug' => $slug,
        ]);
        $this->activatePaidWorkspace($tenant);

        return $tenant;
    }
}
