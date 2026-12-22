<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\Customer;
use App\Models\ProfessionalServiceLead;
use App\Models\ProfessionalServiceProposal;
use App\Models\User;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Models\WhatsAppConnection;
use App\Jobs\ProcessMetaWebhookEvent;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MetaWhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_meta_get_verification_returns_the_challenge_for_the_configured_token(): void
    {
        config(['services.meta.webhook_verify_token' => 'test-verify-token']);

        $this->get('/api/webhooks/meta/whatsapp?hub.mode=subscribe&hub.verify_token=test-verify-token&hub.challenge=challenge-123')
            ->assertOk()
            ->assertSeeText('challenge-123');
    }

    public function test_meta_get_verification_rejects_an_invalid_token(): void
    {
        config(['services.meta.webhook_verify_token' => 'test-verify-token']);

        $this->get('/api/webhooks/meta/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=challenge-123')
            ->assertForbidden();
    }

    public function test_signed_message_event_is_encrypted_routed_and_persisted_idempotently(): void
    {
        Queue::fake();
        config(['services.meta.app_secret' => 'test-meta-app-secret']);
        $tenant = Tenant::query()->create([
            'name' => 'Webhook Workspace',
            'slug' => 'webhook-workspace',
        ]);

        TenantContext::runForTenant($tenant->id, function (): void {
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012345',
                'waba_id' => '987654321098765',
                'access_token' => 'long-lived-access-token',
                'status' => 'active',
            ]);
        });

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '987654321098765',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => '123456789012345'],
                        'messages' => [[
                            'from' => '923001112233',
                            'id' => 'wamid.test-message-1',
                            'timestamp' => '1795280000',
                            'type' => 'text',
                            'text' => ['body' => 'Hello'],
                        ]],
                    ],
                ]],
            ]],
        ];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $raw, 'test-meta-app-secret');

        $this->call('POST', '/api/webhooks/meta/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $raw)->assertOk();

        $this->assertDatabaseCount('webhook_events', 1);
        Queue::assertPushed(ProcessMetaWebhookEvent::class);
        $this->assertDatabaseHas('webhook_events', [
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'event_type' => 'message.received',
            'status' => 'pending',
        ]);

        $event = WebhookEvent::query()->firstOrFail();
        $this->assertSame('Hello', $event->payload['text']['body']);
        $this->assertStringNotContainsString('Hello', (string) $event->getRawOriginal('payload'));

        $this->call('POST', '/api/webhooks/meta/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $raw)->assertOk();

        $this->assertDatabaseCount('webhook_events', 1);
        Queue::assertPushed(ProcessMetaWebhookEvent::class, 1);
    }

    public function test_stale_pending_webhook_is_requeued_after_initial_dispatch_recovery_window(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Pending Webhook Recovery',
            'slug' => 'pending-webhook-recovery',
        ]);
        $event = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'pending-webhook-recovery'),
            'phone_number_id' => '123456789012345',
            'event_type' => 'message.received',
            'payload' => [
                'from' => '923001112243',
                'id' => 'wamid.pending-recovery',
                'timestamp' => (string) now()->timestamp,
                'type' => 'text',
                'text' => ['body' => 'Recovery check'],
            ],
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now()->subMinutes(2),
        ]);
        DB::table('webhook_events')->where('id', $event->id)->update([
            'updated_at' => now()->subMinutes(2),
        ]);

        Artisan::call('webhooks:dispatch-pending');

        Queue::assertPushed(ProcessMetaWebhookEvent::class, 1);
        $this->assertDatabaseHas('webhook_events', [
            'id' => $event->id,
            'status' => 'pending',
        ]);
        $this->assertTrue(
            CarbonImmutable::parse(DB::table('webhook_events')->where('id', $event->id)->value('updated_at'))
                ->greaterThan(now()->subMinute()),
        );
    }

    public function test_stop_keyword_persists_opt_out_and_prevents_automation_dispatch(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create(['name' => 'Opt Out Workspace', 'slug' => 'opt-out-workspace']);
        $event = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'opt-out-event'),
            'phone_number_id' => '123456789012399',
            'event_type' => 'message.received',
            'payload' => [
                'from' => '923001112299',
                'id' => 'wamid.opt-out-1',
                'timestamp' => (string) now()->timestamp,
                'type' => 'text',
                'text' => ['body' => '  stop  '],
            ],
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ]);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $customer = TenantContext::runForTenant($tenant->id, fn () => Customer::query()->where('whatsapp_wa_id', '923001112299')->firstOrFail());
        $this->assertNotNull($customer->whatsapp_opted_out_at);
        $this->assertSame('STOP', $customer->whatsapp_opt_out_keyword);
        $this->assertDatabaseHas('audit_events', ['tenant_id' => $tenant->id, 'event' => 'customer.whatsapp_opted_out', 'subject_id' => $customer->id]);
        $this->assertDatabaseHas('messages', ['tenant_id' => $tenant->id, 'provider_message_id' => 'wamid.opt-out-1', 'direction' => 'inbound']);
        Queue::assertNotPushed(\App\Jobs\ProcessBookingConversationReply::class);
    }

    public function test_account_update_webhook_is_routed_by_waba_id(): void
    {
        Queue::fake();
        config(['services.meta.app_secret' => 'test-meta-app-secret']);
        $tenant = Tenant::query()->create([
            'name' => 'Account Update Workspace',
            'slug' => 'account-update-workspace',
        ]);
        TenantContext::runForTenant($tenant->id, function (): void {
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012355',
                'waba_id' => '987654321098755',
                'access_token' => 'long-lived-account-update-token',
                'status' => 'active',
            ]);
        });

        $raw = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '987654321098755',
                'changes' => [[
                    'field' => 'account_update',
                    'value' => ['event' => 'APPROVED', 'ban_info' => ['waba_ban_state' => 'OK']],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $raw, 'test-meta-app-secret');

        $this->call('POST', '/api/webhooks/meta/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $raw)->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'tenant_id' => $tenant->id,
            'waba_id' => '987654321098755',
            'event_type' => 'account_update',
            'status' => 'pending',
        ]);
        Queue::assertPushed(ProcessMetaWebhookEvent::class);
    }

    public function test_duplicate_worker_execution_processes_an_inbound_provider_message_once(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Webhook Idempotency Workspace',
            'slug' => 'webhook-idempotency-workspace',
        ]);

        $event = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'duplicate-worker-event'),
            'phone_number_id' => '123456789012347',
            'event_type' => 'message.received',
            'payload' => [
                'from' => '923001112234',
                'id' => 'wamid.duplicate-worker-message',
                'timestamp' => '1795280000',
                'type' => 'text',
                'text' => ['body' => 'Please help'],
            ],
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ]);

        $job = new ProcessMetaWebhookEvent($event->id);
        $job->handle();
        $job->handle();
        $job->failed(new \RuntimeException('Late queue failure callback'));

        $this->assertDatabaseHas('webhook_events', [
            'id' => $event->id,
            'status' => 'processed',
            'attempts' => 1,
        ]);
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('conversations', 1);
        $message = TenantContext::runForTenant($tenant->id, fn () => Message::query()
            ->where('provider_message_id', 'wamid.duplicate-worker-message')
            ->firstOrFail());
        $this->assertSame('inbound', $message->direction);
        $this->assertSame('Please help', $message->body);
        $this->assertDatabaseCount('messages', 1);
    }

    public function test_separate_webhook_events_with_same_provider_message_id_create_one_message(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Provider Message Idempotency Workspace',
            'slug' => 'provider-message-idempotency-workspace',
        ]);

        $payload = [
            'from' => '923001112235',
            'id' => 'wamid.same-provider-message',
            'timestamp' => '1795280000',
            'type' => 'text',
            'text' => ['body' => 'One logical inbound message'],
        ];

        $events = collect(['delivery-a', 'delivery-b'])->map(fn (string $key) => WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', $key),
            'phone_number_id' => '123456789012348',
            'event_type' => 'message.received',
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ]));

        foreach ($events as $event) {
            (new ProcessMetaWebhookEvent($event->id))->handle();
        }

        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('conversations', 1);
        $this->assertDatabaseCount('messages', 1);
        $message = TenantContext::runForTenant($tenant->id, fn () => Message::query()
            ->where('provider_message_id', 'wamid.same-provider-message')
            ->firstOrFail());
        $this->assertSame('One logical inbound message', $message->body);
        $this->assertDatabaseCount('webhook_events', 2);
        $this->assertDatabaseMissing('webhook_events', ['status' => 'pending']);
    }

    public function test_interactive_replies_and_captioned_media_are_persisted_with_originating_number(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Interactive and Media Workspace',
            'slug' => 'interactive-media-workspace',
        ]);

        $payloads = [
            [
                'from' => '923001112240',
                'id' => 'wamid.interactive-reply',
                'timestamp' => (string) now()->timestamp,
                'type' => 'interactive',
                'interactive' => ['type' => 'button_reply', 'button_reply' => [
                    'id' => 'confirm_booking',
                    'title' => 'Confirm booking',
                ]],
            ],
            [
                'from' => '923001112241',
                'id' => 'wamid.image-caption',
                'timestamp' => (string) now()->timestamp,
                'type' => 'image',
                'image' => [
                    'id' => 'meta-media-asset-123',
                    'mime_type' => 'image/jpeg',
                    'sha256' => str_repeat('a', 64),
                    'caption' => 'Photo of the damaged item',
                ],
            ],
        ];

        foreach ($payloads as $index => $payload) {
            $event = WebhookEvent::query()->create([
                'tenant_id' => $tenant->id,
                'provider' => 'meta_whatsapp',
                'provider_event_key' => hash('sha256', 'interactive-media-'.$index),
                'phone_number_id' => '123456789012345',
                'event_type' => 'message.received',
                'payload' => $payload,
                'status' => 'pending',
                'attempts' => 0,
                'received_at' => now()->addSeconds($index),
            ]);

            $job = new ProcessMetaWebhookEvent($event->id);
            $this->assertCount(1, $job->middleware());
            $job->handle();
        }

        $interactive = TenantContext::runForTenant($tenant->id, fn () => Message::query()
            ->where('provider_message_id', 'wamid.interactive-reply')
            ->firstOrFail());
        $media = TenantContext::runForTenant($tenant->id, fn () => Message::query()
            ->where('provider_message_id', 'wamid.image-caption')
            ->firstOrFail());

        $this->assertSame('interactive', $interactive->message_type);
        $this->assertSame('Confirm booking', $interactive->body);
        $this->assertSame('123456789012345', $interactive->metadata['_origin_phone_number_id']);
        $this->assertSame('image', $media->message_type);
        $this->assertSame('Photo of the damaged item', $media->body);
        $this->assertSame('meta-media-asset-123', $media->metadata['image']['id']);
        $this->assertSame('123456789012345', $media->metadata['_origin_phone_number_id']);
    }

    public function test_late_inbound_webhook_does_not_move_conversation_activity_cursor_backwards(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Ordered Inbound Workspace',
            'slug' => 'ordered-inbound-workspace',
        ]);

        $newerPayload = [
            'from' => '923001112242',
            'id' => 'wamid.ordered-newer',
            'timestamp' => (string) now()->subMinute()->timestamp,
            'type' => 'text',
            'text' => ['body' => 'Newer message'],
        ];
        $olderPayload = [
            'from' => '923001112242',
            'id' => 'wamid.ordered-older',
            'timestamp' => (string) now()->subMinutes(5)->timestamp,
            'type' => 'text',
            'text' => ['body' => 'Older delayed message'],
        ];

        $newer = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'ordered-newer'),
            'phone_number_id' => '123456789012345',
            'event_type' => 'message.received',
            'payload' => $newerPayload,
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now()->subMinute(),
        ]);
        $older = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'ordered-older'),
            'phone_number_id' => '123456789012345',
            'event_type' => 'message.received',
            'payload' => $olderPayload,
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ]);

        (new ProcessMetaWebhookEvent($newer->id))->handle();
        (new ProcessMetaWebhookEvent($older->id))->handle();

        $conversation = TenantContext::runForTenant($tenant->id, fn () => Conversation::query()->firstOrFail());
        $this->assertSame(
            CarbonImmutable::createFromTimestampUTC((int) $newerPayload['timestamp'])->toDateTimeString(),
            $conversation->fresh()->last_message_at->toDateTimeString(),
        );
    }

    public function test_duplicate_inbound_event_after_conversation_close_does_not_create_a_ghost_conversation(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Closed Conversation Duplicate Workspace',
            'slug' => 'closed-conversation-duplicate-workspace',
        ]);

        $payload = [
            'from' => '923001112236',
            'id' => 'wamid.duplicate-after-close',
            'timestamp' => '1795280000',
            'type' => 'text',
            'text' => ['body' => 'A delayed duplicate'],
        ];

        $first = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'first-delivery-after-close'),
            'phone_number_id' => '123456789012349',
            'event_type' => 'message.received',
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ]);
        (new ProcessMetaWebhookEvent($first->id))->handle();

        $conversation = TenantContext::runForTenant($tenant->id, fn () => Conversation::query()->firstOrFail());
        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $conversation->forceFill(['status' => 'closed'])->save();
        });

        $duplicate = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'second-delivery-after-close'),
            'phone_number_id' => '123456789012349',
            'event_type' => 'message.received',
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now()->addMinute(),
        ]);
        (new ProcessMetaWebhookEvent($duplicate->id))->handle();

        TenantContext::runForTenant($tenant->id, function (): void {
            $this->assertDatabaseCount('customers', 1);
            $this->assertDatabaseCount('conversations', 1);
            $this->assertDatabaseCount('messages', 1);
            $this->assertSame('closed', Conversation::query()->firstOrFail()->status);
        });
        $this->assertDatabaseHas('webhook_events', ['id' => $duplicate->id, 'status' => 'processed']);
    }

    public function test_failed_webhook_processing_counts_one_attempt_per_worker_execution(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Webhook Retry Counter Workspace',
            'slug' => 'webhook-retry-counter-workspace',
        ]);
        $event = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'malformed-retry-counter-event'),
            'phone_number_id' => '123456789012350',
            'event_type' => 'message.received',
            'payload' => ['type' => 'text', 'text' => ['body' => 'Missing sender and provider ID']],
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ]);

        $job = new ProcessMetaWebhookEvent($event->id);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $job->handle();
                $this->fail('Malformed inbound webhook should fail processing.');
            } catch (\UnexpectedValueException) {
                // Expected: each failed worker execution consumes exactly one attempt.
            }

            $this->assertDatabaseHas('webhook_events', [
                'id' => $event->id,
                'status' => 'pending',
                'attempts' => $attempt,
            ]);
        }

        $job->failed(new \RuntimeException('Queue retry limit exhausted'));

        $this->assertDatabaseHas('webhook_events', [
            'id' => $event->id,
            'status' => 'failed',
            'attempts' => 5,
        ]);
    }

    public function test_stale_worker_recovery_cannot_exceed_the_durable_five_attempt_budget(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Webhook Durable Budget Workspace',
            'slug' => 'webhook-durable-budget-workspace',
        ]);
        $event = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', 'durable-budget-event'),
            'phone_number_id' => '123456789012353',
            'event_type' => 'message.received',
            'payload' => ['type' => 'text', 'text' => ['body' => 'Not processed after budget exhaustion']],
            'status' => 'pending',
            'attempts' => 5,
            'received_at' => now(),
        ]);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $this->assertDatabaseHas('webhook_events', [
            'id' => $event->id,
            'status' => 'failed',
            'attempts' => 5,
        ]);
    }

    public function test_invalid_signature_is_rejected_before_event_persistence(): void
    {
        config(['services.meta.app_secret' => 'test-meta-app-secret']);
        $raw = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/webhooks/meta/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
        ], $raw)->assertUnauthorized();

        $this->assertDatabaseCount('webhook_events', 0);
    }


    public function test_webhook_rejects_payloads_over_the_size_limit_before_json_parsing(): void
    {
        config(['services.meta.app_secret' => 'test-meta-app-secret']);
        $raw = str_repeat('x', 1_048_577);
        $signature = 'sha256='.hash_hmac('sha256', $raw, 'test-meta-app-secret');

        $this->call('POST', '/api/webhooks/meta/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $raw)->assertStatus(413);

        $this->assertDatabaseCount('webhook_events', 0);
    }

    public function test_events_for_suspended_tenants_are_quarantined_as_unmatched(): void
    {
        Queue::fake();
        config(['services.meta.app_secret' => 'test-meta-app-secret']);
        $tenant = Tenant::query()->create([
            'name' => 'Suspended Webhook Workspace',
            'slug' => 'suspended-webhook-workspace',
        ]);
        TenantContext::runForTenant($tenant->id, function (): void {
            WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012346',
                'waba_id' => '987654321098766',
                'access_token' => 'long-lived-access-token',
                'status' => 'active',
            ]);
        });
        $tenant->forceFill(['status' => 'suspended'])->save();

        $raw = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012346'],
                        'messages' => [['id' => 'wamid.suspended-tenant', 'type' => 'text']],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $raw, 'test-meta-app-secret');

        $this->call('POST', '/api/webhooks/meta/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $raw)->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'tenant_id' => null,
            'phone_number_id' => '123456789012346',
            'status' => 'unmatched',
        ]);
        Queue::assertNothingPushed();
    }

    public function test_events_from_unknown_phone_numbers_are_quarantined_as_unmatched(): void
    {
        config(['services.meta.app_secret' => 'test-meta-app-secret']);
        $raw = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '999999999999999'],
                        'messages' => [['id' => 'wamid.unknown', 'type' => 'text']],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $raw, 'test-meta-app-secret');

        $this->call('POST', '/api/webhooks/meta/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $raw)->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'tenant_id' => null,
            'phone_number_id' => '999999999999999',
            'status' => 'unmatched',
        ]);
    }

    public function test_meta_status_webhook_resolves_a_proposal_with_unknown_send_outcome(): void
    {
        Queue::fake();
        $tenant = Tenant::query()->create([
            'name' => 'Proposal Status Reconciliation Workspace',
            'slug' => 'proposal-status-reconciliation',
            'business_type' => 'professional_services',
        ]);

        [$proposal, $message, $event] = TenantContext::runForTenant($tenant->id, function () use ($tenant): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001223344']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'WAITING_FOR_STAFF',
            ]);
            $lead = ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id,
                'conversation_id' => $conversation->id,
                'title' => 'Webhook reconciliation proposal',
                'status' => 'qualified',
            ]);
            $user = User::query()->create([
                'name' => 'Proposal Owner',
                'email' => 'proposal-webhook-owner@example.test',
                'password' => 'StrongPassword123',
            ]);
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Proposal awaiting delivery confirmation',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($proposal, $user->id);
            $queued = $workflow->markQueued($proposal);
            $proposal = $workflow->markDeliveryFailed($queued, true);

            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Proposal details',
                'provider_message_id' => 'wamid.proposal-status-reconciliation',
                'delivery_status' => 'unknown',
                'metadata' => ['professional_service_proposal_id' => $proposal->id],
                'sent_at' => now(),
            ]);
            $event = WebhookEvent::query()->create([
                'tenant_id' => $tenant->id,
                'provider' => 'meta_whatsapp',
                'provider_event_key' => hash('sha256', 'proposal-status-reconciliation'),
                'event_type' => 'message.status',
                'payload' => [
                    'id' => 'wamid.proposal-status-reconciliation',
                    'status' => 'delivered',
                    'timestamp' => (string) now()->timestamp,
                ],
                'status' => 'pending',
                'attempts' => 0,
                'received_at' => now(),
            ]);

            return [$proposal, $message, $event];
        });

        (new ProcessMetaWebhookEvent($event->id))->handle();

        TenantContext::runForTenant($tenant->id, function () use ($proposal, $message): void {
            $this->assertSame('sent', $proposal->fresh()->status);
            $this->assertSame('delivered', $message->fresh()->delivery_status);
        });
        $this->assertDatabaseHas('webhook_events', ['id' => $event->id, 'status' => 'processed']);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'event' => 'professional_service_proposal.delivery_status_changed',
            'subject_id' => $proposal->id,
        ]);
    }


}
