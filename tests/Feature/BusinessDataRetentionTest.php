<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\AppointmentReminder;
use App\Models\AppointmentReschedule;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffService;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Customer;
use App\Models\DataRetentionHold;
use App\Models\Message;
use App\Models\Order;
use App\Models\CustomerDeletionRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BusinessDataRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_retention_applies_workspace_periods_without_deleting_deduplication_or_pending_webhooks(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Retention Workspace',
            'slug' => 'retention-workspace',
            'settings' => ['retention_policy' => [
                'messages_days' => 30,
                'webhook_payload_days' => 7,
                'audit_days' => 365,
            ]],
        ]);
        $otherTenant = Tenant::query()->create(['name' => 'Other Workspace', 'slug' => 'other-retention-workspace']);
        $customer = null;
        $conversation = null;

        TenantContext::runForTenant($tenant->id, function () use (&$customer, &$conversation): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567', 'display_name' => 'Retention Customer']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'closed',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now()->subDays(31),
            ]);
            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'private old message',
                'metadata' => ['private' => 'payload'],
                'sent_at' => now()->subDays(31),
            ]);
        });

        $this->createConversationData($otherTenant, '923009999999', 'other tenant retained message', 31);

        WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta',
            'provider_event_key' => 'processed-old-event',
            'event_type' => 'messages',
            'payload' => ['secret' => 'old'],
            'status' => 'processed',
            'received_at' => now()->subDays(8),
        ]);
        WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta',
            'provider_event_key' => 'pending-old-event',
            'event_type' => 'messages',
            'payload' => ['secret' => 'pending'],
            'status' => 'pending',
            'received_at' => now()->subDays(8),
        ]);
        AuditEvent::query()->create([
            'tenant_id' => $tenant->id,
            'event' => 'old.audit',
            'created_at' => now()->subDays(366),
        ]);
        AuditEvent::query()->create([
            'tenant_id' => $tenant->id,
            'event' => 'recent.audit',
            'created_at' => now()->subDays(100),
        ]);

        Artisan::call('data-retention:apply', ['--tenant' => $tenant->id]);

        TenantContext::runForTenant($tenant->id, function () use ($tenant): void {
            $message = Message::query()->where('tenant_id', $tenant->id)->firstOrFail();
            $this->assertNull($message->body);
            $this->assertNull($message->metadata);
        });
        $this->assertDatabaseHas('conversations', ['id' => $conversation->id, 'tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('webhook_events', ['provider_event_key' => 'processed-old-event', 'payload' => null]);
        $this->assertDatabaseHas('webhook_events', ['provider_event_key' => 'pending-old-event']);
        $this->assertDatabaseMissing('audit_events', ['event' => 'old.audit']);
        $this->assertDatabaseHas('audit_events', ['event' => 'recent.audit']);
        TenantContext::runForTenant($otherTenant->id, function () use ($otherTenant): void {
            $otherMessage = Message::query()->where('tenant_id', $otherTenant->id)->firstOrFail();
            $this->assertSame('other tenant retained message', $otherMessage->body);
        });
    }

    public function test_unmatched_webhook_payloads_are_purged_after_the_platform_retention_window(): void
    {
        $old = WebhookEvent::query()->create([
            'tenant_id' => null,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => 'unmatched-old-event',
            'event_type' => 'message.received',
            'payload' => ['from' => '923001234567', 'message' => 'unmatched private payload'],
            'status' => 'unmatched',
            'received_at' => now()->subDays(91),
        ]);
        $recent = WebhookEvent::query()->create([
            'tenant_id' => null,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => 'unmatched-recent-event',
            'event_type' => 'message.received',
            'payload' => ['from' => '923001234568', 'message' => 'recent unmatched payload'],
            'status' => 'unmatched',
            'received_at' => now()->subDays(89),
        ]);

        Artisan::call('data-retention:apply');

        $this->assertNull($old->fresh()->payload);
        $this->assertSame('recent unmatched payload', $recent->fresh()->payload['message']);
        $this->assertDatabaseHas('webhook_events', ['id' => $old->id, 'status' => 'unmatched']);
    }

    public function test_webhook_retention_preserves_payloads_for_customers_with_active_legal_holds(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Webhook Hold Workspace',
            'slug' => 'webhook-hold-workspace',
            'settings' => ['retention_policy' => ['webhook_payload_days' => 7]],
        ]);
        $customer = null;
        $hold = null;
        TenantContext::runForTenant($tenant->id, function () use (&$customer, &$hold): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
            $hold = DataRetentionHold::query()->create([
                'record_type' => 'customer',
                'record_id' => $customer->id,
                'reason' => 'Preserve customer evidence',
            ]);
        });

        $inbound = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta',
            'provider_event_key' => 'held-inbound-event',
            'event_type' => 'message.received',
            'payload' => ['from' => '923001234567', 'message' => 'held evidence'],
            'status' => 'processed',
            'received_at' => now()->subDays(8),
        ]);
        $status = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta',
            'provider_event_key' => 'held-status-event',
            'event_type' => 'message.status',
            'payload' => ['recipient_id' => '923001234567', 'status' => 'delivered'],
            'status' => 'failed',
            'received_at' => now()->subDays(8),
        ]);
        $unrelated = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta',
            'provider_event_key' => 'unrelated-old-event',
            'event_type' => 'message.received',
            'payload' => ['from' => '923009999999', 'message' => 'ordinary old evidence'],
            'status' => 'processed',
            'received_at' => now()->subDays(8),
        ]);

        Artisan::call('data-retention:apply', ['--tenant' => $tenant->id]);

        $this->assertSame('held evidence', $inbound->fresh()->payload['message']);
        $this->assertSame('delivered', $status->fresh()->payload['status']);
        $this->assertNull($unrelated->fresh()->payload);

        TenantContext::runForTenant($tenant->id, function () use ($hold): void {
            $hold->fresh()->forceFill(['released_at' => now()])->save();
        });
        Artisan::call('data-retention:apply', ['--tenant' => $tenant->id]);

        $this->assertNull($inbound->fresh()->payload);
        $this->assertNull($status->fresh()->payload);
    }

    public function test_webhook_retention_preserves_payload_for_a_message_level_legal_hold(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Message Hold Workspace',
            'slug' => 'message-hold-workspace',
            'settings' => ['retention_policy' => ['webhook_payload_days' => 7]],
        ]);
        $hold = $event = null;
        TenantContext::runForTenant($tenant->id, function () use (&$hold): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234568']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'closed',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now()->subDays(40),
            ]);
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'message under legal hold',
            ]);
            $hold = DataRetentionHold::query()->create([
                'record_type' => 'message',
                'record_id' => $message->id,
                'reason' => 'Preserve message evidence',
            ]);
        });
        $event = WebhookEvent::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'meta',
            'provider_event_key' => 'message-hold-webhook',
            'event_type' => 'message.received',
            'payload' => ['from' => '923001234568', 'message' => 'held source payload'],
            'status' => 'processed',
            'received_at' => now()->subDays(8),
        ]);

        Artisan::call('data-retention:apply', ['--tenant' => $tenant->id]);
        $this->assertSame('held source payload', $event->fresh()->payload['message']);

        TenantContext::runForTenant($tenant->id, function () use ($hold): void {
            $hold->fresh()->forceFill(['released_at' => now()])->save();
        });
        Artisan::call('data-retention:apply', ['--tenant' => $tenant->id]);
        $this->assertNull($event->fresh()->payload);
    }

    public function test_business_admin_can_export_only_their_workspace_data_with_decrypted_content(): void
    {
        [$user, $tenant] = $this->workspace();
        [$otherUser, $otherTenant] = $this->workspace('other-export@example.test');
        $this->createConversationData($tenant, '923001111111', 'Visible export message');
        $this->createConversationData($otherTenant, '923002222222', 'Other tenant secret');
        $this->createConversationData($tenant, '923001234510', 'current.workspace.private.message');
        $this->createConversationData($otherTenant, '923001234511', 'other.workspace.secret.message');

        TenantContext::runForTenant($tenant->id, function () use ($tenant, $user): void {
            AuditEvent::query()->create([
                'tenant_id' => $tenant->id, 'actor_user_id' => $user->id, 'event' => 'export.audit.visible',
                'subject_type' => 'customer', 'ip_address' => '192.0.2.10',
                'user_agent' => 'Export test agent', 'metadata' => ['reason' => 'data portability'], 'created_at' => now(),
            ]);
        });
        TenantContext::runForTenant($otherTenant->id, function () use ($otherTenant, $otherUser): void {
            AuditEvent::query()->create([
                'tenant_id' => $otherTenant->id, 'actor_user_id' => $otherUser->id, 'event' => 'export.audit.secret',
                'subject_type' => 'customer', 'metadata' => ['secret' => 'other workspace'], 'created_at' => now(),
            ]);
        });
        $exportCustomer = null;
        TenantContext::runForTenant($tenant->id, function () use (&$exportCustomer): void {
            $exportCustomer = Customer::query()->create(['whatsapp_wa_id' => '923001111112', 'display_name' => 'Export vertical customer']);
            $reservation = \App\Models\RestaurantReservation::query()->create([
                'customer_id' => $exportCustomer->id, 'party_size' => 3,
                'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
                'status' => 'confirmed', 'source' => 'dashboard', 'idempotency_key' => 'export-reservation',
                'customer_note' => 'Window seat',
            ]);
            $lead = \App\Models\ProfessionalServiceLead::query()->create([
                'customer_id' => $exportCustomer->id, 'title' => 'Website project',
                'scope_summary' => 'New public website', 'qualification_data' => ['budget' => 'PKR 100000'],
            ]);
            $proposal = \App\Models\ProfessionalServiceProposal::query()->create([
                'lead_id' => $lead->id, 'revision' => 1, 'title' => 'Website proposal',
                'scope_summary' => 'Build and support', 'line_items' => [['description' => 'Build']],
                'subtotal_amount' => 100000, 'tax_amount' => 0, 'total_amount' => 100000,
                'currency' => 'PKR', 'status' => 'sent',
            ]);
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $response = $this->get('/business/data-export?format=json')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        foreach (['private', 'no-store', 'no-cache', 'must-revalidate'] as $directive) {
            $this->assertStringContainsString($directive, (string) $response->headers->get('Cache-Control'));
        }
        $response->assertHeader('content-disposition');
        $body = $response->streamedContent();
        $this->assertStringContainsString('Visible export message', $body);
        $this->assertStringContainsString('"orders"', $body);
        $this->assertStringContainsString('"invoices"', $body);
        $this->assertStringContainsString('"appointments"', $body);
        $this->assertStringContainsString('"restaurant_reservations"', $body);
        $this->assertStringContainsString('"professional_service_leads"', $body);
        $this->assertStringContainsString('"professional_service_proposals"', $body);
        $this->assertStringContainsString('Window seat', $body);
        $this->assertStringContainsString('Website project', $body);
        $this->assertStringContainsString('export.audit.visible', $body);
        $this->assertStringContainsString('data portability', $body);
        $this->assertStringNotContainsString('export.audit.secret', $body);
        $this->assertStringNotContainsString('other workspace', $body);
        $this->assertStringNotContainsString('Other tenant secret', $body);
        $this->assertStringNotContainsString('eyJpdiI6', $body);
    }

    public function test_csv_export_neutralizes_spreadsheet_formulas_in_customer_and_message_fields(): void
    {
        [$user, $tenant] = $this->workspace('csv-formula-export@example.test');
        TenantContext::runForTenant($tenant->id, function (): void {
            $customer = Customer::query()->create([
                'whatsapp_wa_id' => '923001234567',
                'display_name' => '=HYPERLINK("https://example.invalid","open")',
            ]);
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
                'body' => '+SUM(1,1)',
            ]);
            \App\Models\RestaurantReservation::query()->create([
                'customer_id' => $customer->id, 'party_size' => 2,
                'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
                'status' => 'confirmed', 'source' => 'dashboard', 'idempotency_key' => 'csv-export-reservation',
                'customer_note' => 'CSV export note',
            ]);
            $lead = \App\Models\ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id, 'title' => 'CSV export lead',
                'scope_summary' => 'CSV export scope',
            ]);
            \App\Models\ProfessionalServiceProposal::query()->create([
                'lead_id' => $lead->id, 'revision' => 1, 'title' => 'CSV export proposal',
                'scope_summary' => 'CSV export proposal scope', 'line_items' => [['description' => 'Work']],
                'subtotal_amount' => 100, 'tax_amount' => 0, 'total_amount' => 100,
                'currency' => 'PKR', 'status' => 'sent',
            ]);
        });

        $this->createConversationData($tenant, '923001234511', 'current.workspace.private.message');
        $this->createConversationData($otherTenant, '923001234512', 'other.workspace.secret.message');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $csv = $this->get('/business/data-export?format=csv')->assertOk()->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+SUM(1,1)", $csv);
        $this->assertStringContainsString('restaurant_reservation', $csv);
        $this->assertStringContainsString('professional_service_lead', $csv);
        $this->assertStringContainsString('professional_service_proposal', $csv);
    }

    public function test_active_legal_holds_exempt_held_conversations_and_audit_events_from_retention(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Legal Hold Workspace',
            'slug' => 'legal-hold-workspace',
            'settings' => ['retention_policy' => ['messages_days' => 30, 'audit_days' => 365]],
        ]);
        $ids = [];
        TenantContext::runForTenant($tenant->id, function () use (&$ids): void {
            foreach (['held', 'unheld'] as $label) {
                $customer = Customer::query()->create(['whatsapp_wa_id' => '92300'.($label === 'held' ? '111111' : '222222')]);
                $conversation = Conversation::query()->create([
                    'customer_id' => $customer->id,
                    'status' => 'closed',
                    'automation_state' => 'AUTO_ACTIVE',
                    'last_message_at' => now()->subDays(40),
                ]);
                $message = Message::query()->create([
                    'conversation_id' => $conversation->id,
                    'direction' => 'inbound',
                    'message_type' => 'text',
                    'body' => $label.' private message',
                ]);
                $ids[$label] = ['conversation' => $conversation->id, 'message' => $message->id];
            }
        });

        $heldAudit = AuditEvent::query()->create(['tenant_id' => $tenant->id, 'event' => 'held.audit', 'created_at' => now()->subDays(400)]);
        AuditEvent::query()->create(['tenant_id' => $tenant->id, 'event' => 'unheld.audit', 'created_at' => now()->subDays(400)]);
        TenantContext::runForTenant($tenant->id, function () use ($tenant, $ids, $heldAudit): void {
            DataRetentionHold::query()->create([
                'record_type' => 'conversation',
                'record_id' => $ids['held']['conversation'],
                'reason' => 'Preserve during legal dispute',
            ]);
            DataRetentionHold::query()->create([
                'record_type' => 'audit_event',
                'record_id' => $heldAudit->id,
                'reason' => 'Required for active investigation',
            ]);
        });

        Artisan::call('data-retention:apply', ['--tenant' => $tenant->id]);

        TenantContext::runForTenant($tenant->id, function () use ($ids): void {
            $this->assertSame('held private message', Message::query()->findOrFail($ids['held']['message'])->body);
            $this->assertNull(Message::query()->findOrFail($ids['unheld']['message'])->body);
        });
        $this->assertDatabaseHas('audit_events', ['id' => $heldAudit->id, 'event' => 'held.audit']);
        $this->assertDatabaseMissing('audit_events', ['event' => 'unheld.audit']);
    }

    public function test_business_admin_can_place_and_release_only_workspace_legal_holds(): void
    {
        [$user, $tenant] = $this->workspace('legal-hold-admin@example.test');
        [, $otherTenant] = $this->workspace('legal-hold-other@example.test');
        $customer = null;
        $otherCustomer = null;
        TenantContext::runForTenant($tenant->id, function () use (&$customer): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
        });
        TenantContext::runForTenant($otherTenant->id, function () use (&$otherCustomer): void {
            $otherCustomer = Customer::query()->create(['whatsapp_wa_id' => '923009876543']);
        });
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/data-governance/holds', [
            'record_type' => 'customer',
            'record_id' => $customer->id,
            'reason' => 'Customer has an active legal dispute',
        ])->assertRedirect();

        $holdId = TenantContext::runForTenant($tenant->id, function () use ($customer): string {
            $hold = DataRetentionHold::query()->where('record_id', $customer->id)->firstOrFail();
            $this->assertNull($hold->released_at);

            return $hold->id;
        });

        $this->delete('/business/data-governance/holds/'.$holdId)->assertRedirect();
        $this->delete('/business/data-governance/holds/'.$holdId)->assertRedirect();
        TenantContext::runForTenant($tenant->id, function () use ($holdId): void {
            $this->assertNotNull(DataRetentionHold::query()->findOrFail($holdId)->released_at);
        });
        $this->assertSame(1, DB::table('audit_events')->where('event', 'data_retention.hold_released')->where('subject_id', $holdId)->count());

        $this->post('/business/data-governance/holds', [
            'record_type' => 'customer',
            'record_id' => $otherCustomer->id,
            'reason' => 'Attempt to hold another workspace record',
        ])->assertSessionHasErrors('record_id');
    }

    public function test_business_admin_cannot_release_another_tenants_hold_or_cancel_its_deletion_request(): void
    {
        [$user, $tenant] = $this->workspace('governance-isolation-owner@example.test');
        [, $otherTenant] = $this->workspace('governance-isolation-foreign@example.test');
        $holdId = $deletionId = null;

        TenantContext::runForTenant($otherTenant->id, function () use (&$holdId, &$deletionId): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
            $hold = DataRetentionHold::query()->create([
                'record_type' => 'customer',
                'record_id' => $customer->id,
                'reason' => 'Foreign workspace legal matter',
                'placed_by_user_id' => null,
            ]);
            $deletion = CustomerDeletionRequest::query()->create([
                'customer_id' => $customer->id,
                'requested_by_user_id' => null,
                'reason' => 'Foreign workspace erasure request',
                'status' => 'scheduled',
                'requested_at' => now(),
                'scheduled_for' => now()->addDays(30),
            ]);
            $holdId = $hold->id;
            $deletionId = $deletion->id;
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->delete('/business/data-governance/holds/'.$holdId)->assertNotFound();
        $this->delete('/business/data-governance/deletion-requests/'.$deletionId)->assertNotFound();

        $this->assertDatabaseHas('data_retention_holds', [
            'id' => $holdId,
            'tenant_id' => $otherTenant->id,
            'released_at' => null,
        ]);
        $this->assertDatabaseHas('customer_deletion_requests', [
            'id' => $deletionId,
            'tenant_id' => $otherTenant->id,
            'status' => 'scheduled',
            'cancelled_at' => null,
        ]);
    }

    public function test_retention_redacted_messages_cannot_receive_a_late_legal_hold(): void
    {
        [$user, $tenant] = $this->workspace('late-message-hold@example.test');
        $message = null;
        TenantContext::runForTenant($tenant->id, function () use (&$message): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'closed',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now()->subDays(400),
            ]);
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'expired private content',
                'metadata' => ['private' => 'value'],
            ]);
        });

        Artisan::call('data-retention:apply', ['--tenant' => $tenant->id]);

        $this->assertDatabaseHas('messages', ['id' => $message->id, 'body' => null, 'metadata' => null]);
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/data-governance/holds', [
                'record_type' => 'message',
                'record_id' => $message->id,
                'reason' => 'Attempt to hold a message after retention redaction',
            ])->assertSessionHasErrors('record_id');

        $this->assertDatabaseMissing('data_retention_holds', [
            'tenant_id' => $tenant->id,
            'record_id' => $message->id,
        ]);
    }

    public function test_business_admin_cannot_place_a_customer_related_hold_after_anonymization(): void
    {
        [$user, $tenant] = $this->workspace('legal-hold-after-deletion@example.test');
        $message = null;
        TenantContext::runForTenant($tenant->id, function () use (&$message): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'closed',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now(),
            ]);
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'already anonymized content',
            ]);
            $customer->forceFill([
                'display_name' => 'Deleted customer',
                'whatsapp_wa_id' => 'deleted-'.$customer->id,
                'profile_metadata' => null,
            ])->save();
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/data-governance/holds', [
                'record_type' => 'message',
                'record_id' => $message->id,
                'reason' => 'Attempt to retroactively hold anonymized customer data',
            ])->assertSessionHasErrors('record_id');

        $this->assertDatabaseMissing('data_retention_holds', [
            'tenant_id' => $tenant->id,
            'record_id' => $message->id,
        ]);
    }

    public function test_business_admin_can_schedule_cancel_and_receive_pre_deletion_notice(): void
    {
        [$user, $tenant] = $this->workspace('customer-deletion-admin@example.test');
        $customer = null;
        TenantContext::runForTenant($tenant->id, function () use (&$customer): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567', 'display_name' => 'Deletion Customer']);
        });
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/data-governance/deletion-requests', [
            'customer_id' => $customer->id,
            'reason' => 'Customer requested erasure of personal information',
        ])->assertRedirect();

        $requestId = TenantContext::runForTenant($tenant->id, function () use ($customer): string {
            $request = CustomerDeletionRequest::query()->where('customer_id', $customer->id)->firstOrFail();
            $this->assertSame('scheduled', $request->status);
            $this->assertSame('Customer requested erasure of personal information', $request->reason);
            $this->assertEqualsWithDelta(30, $request->requested_at->diffInDays($request->scheduled_for), 0.001);

            return $request->id;
        });
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $user->id, 'type' => 'customer_deletion_notice']);

        $this->travel(24)->days();
        Artisan::call('customer-deletions:process');
        Artisan::call('customer-deletions:process');
        $this->assertNotNull(DB::table('customer_deletion_requests')->where('id', $requestId)->value('advance_notified_at'));
        $this->assertSame(2, DB::table('notifications')->where('notifiable_id', $user->id)->where('type', 'customer_deletion_notice')->count(), 'Repeated scheduler runs must not duplicate the advance notice.');

        $this->delete('/business/data-governance/deletion-requests/'.$requestId)->assertRedirect();
        $this->assertDatabaseHas('customer_deletion_requests', ['id' => $requestId, 'status' => 'cancelled']);
    }

    public function test_due_customer_deletion_waits_for_legal_hold_then_anonymizes_without_deleting_orders(): void
    {
        [$user, $tenant] = $this->workspace('customer-deletion-hold@example.test');
        $customer = null;
        $conversation = null;
        $message = null;
        $sendingMessage = null;
        $order = null;
        $reservation = null;
        $lead = null;
        $proposal = null;
        $commerceSession = null;
        $commerceSessionItem = null;
        $reservationSession = null;
        $bookingSession = null;
        $webhookInbound = null;
        $webhookStatus = null;
        $webhookPending = null;
        $hold = null;
        $proposalHold = null;
        $deletion = null;

        TenantContext::runForTenant($tenant->id, function () use ($user, &$customer, &$conversation, &$message, &$sendingMessage, &$order, &$reservation, &$lead, &$proposal, &$commerceSession, &$commerceSessionItem, &$reservationSession, &$bookingSession, &$webhookInbound, &$webhookStatus, &$webhookPending, &$hold, &$proposalHold, &$deletion): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998877', 'display_name' => 'Private Customer', 'profile_metadata' => ['email' => 'private@example.test', 'notes' => 'customer-specific note']]);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'handover_reason' => 'Private customer context',
                'labels' => ['private-customer-label'],
                'last_message_at' => now()->subDays(40),
            ]);
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'private conversation content',
            ]);
            $sendingMessage = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'private outbound message in provider flight',
                'delivery_status' => 'sending',
                'metadata' => ['actor' => 'automation'],
            ]);
            ConversationNote::query()->create([
                'conversation_id' => $conversation->id,
                'created_by_user_id' => $user->id,
                'body' => 'private staff note',
            ]);
            $commerceSession = \App\Models\CommerceOrderSession::query()->create([
                'conversation_id' => $conversation->id,
                'state' => 'awaiting_address',
                'shipping_address' => 'Private temporary shipping address',
                'last_reply' => 'Please confirm delivery to private address',
                'expires_at' => now()->addDay(),
            ]);
            $cartProduct = \App\Models\Product::query()->create(['name' => 'Private cart item', 'price_amount' => 100, 'currency' => 'PKR']);
            $commerceSessionItem = \App\Models\CommerceOrderSessionItem::query()->create([
                'session_id' => $commerceSession->id,
                'product_id' => $cartProduct->id,
                'quantity' => 2,
                'selected_modifiers' => ['private' => 'customer preference'],
                'unit_price_snapshot' => 100,
            ]);
            $reservationSession = \App\Models\RestaurantReservationSession::query()->create([
                'conversation_id' => $conversation->id,
                'state' => 'awaiting_time',
                'party_size' => 4,
                'local_date' => now()->addDay()->toDateString(),
                'local_time' => '19:00',
                'expires_at' => now()->addDay(),
            ]);
            $bookingSession = \App\Models\ConversationBookingSession::query()->create([
                'conversation_id' => $conversation->id,
                'state' => 'awaiting_service',
                'local_date' => now()->addDay()->toDateString(),
                'offered_services' => [['id' => 'private-service', 'name' => 'Private treatment']],
                'offered_staff' => [['id' => 'private-staff', 'name' => 'Private stylist']],
                'offered_slots' => [['starts_at' => now()->addDay()->toIso8601String()]],
                'expires_at' => now()->addDay(),
            ]);
            $webhookInbound = WebhookEvent::query()->create([
                'tenant_id' => $customer->tenant_id,
                'provider' => 'meta_whatsapp',
                'provider_event_key' => hash('sha256', 'customer-deletion-inbound-webhook'),
                'event_type' => 'message.received',
                'payload' => [
                    'from' => '923009998877',
                    'id' => 'wamid.customer-deletion-inbound',
                    'timestamp' => (string) now()->timestamp,
                    'type' => 'text',
                    'text' => ['body' => 'Private inbound webhook text'],
                    '_contact_name' => 'Private Customer',
                ],
                'status' => 'processed',
                'attempts' => 1,
                'received_at' => now(),
                'processed_at' => now(),
            ]);
            $webhookStatus = WebhookEvent::query()->create([
                'tenant_id' => $customer->tenant_id,
                'provider' => 'meta_whatsapp',
                'provider_event_key' => hash('sha256', 'customer-deletion-status-webhook'),
                'event_type' => 'message.status',
                'payload' => [
                    'recipient_id' => '923009998877',
                    'id' => 'wamid.customer-deletion-status',
                    'status' => 'delivered',
                    'timestamp' => (string) now()->timestamp,
                ],
                'status' => 'processed',
                'attempts' => 1,
                'received_at' => now(),
                'processed_at' => now(),
            ]);
            $webhookPending = WebhookEvent::query()->create([
                'tenant_id' => $customer->tenant_id,
                'provider' => 'meta_whatsapp',
                'provider_event_key' => hash('sha256', 'customer-deletion-pending-webhook'),
                'event_type' => 'message.received',
                'payload' => [
                    'from' => '923009998877',
                    'id' => 'wamid.customer-deletion-pending',
                    'type' => 'text',
                    'text' => ['body' => 'Pending private content'],
                ],
                'status' => 'pending',
                'attempts' => 0,
                'received_at' => now(),
            ]);
            $reservation = \App\Models\RestaurantReservation::query()->create([
                'customer_id' => $customer->id, 'party_size' => 2,
                'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
                'status' => 'confirmed', 'source' => 'dashboard',
                'idempotency_key' => 'delete-customer-reservation',
                'customer_note' => 'Private anniversary surprise details',
            ]);
            $lead = \App\Models\ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id, 'title' => 'Private client project',
                'scope_summary' => 'Confidential business requirements', 'service_interest' => 'Consulting',
                'budget_currency' => 'PKR', 'budget_amount' => 50000,
                'preferred_timeline' => 'Next month', 'qualification_data' => ['private_contact' => 'client@example.test'],
            ]);
            $proposal = \App\Models\ProfessionalServiceProposal::query()->create([
                'lead_id' => $lead->id, 'revision' => 1, 'title' => 'Consulting proposal',
                'scope_summary' => 'Confidential proposal scope',
                'line_items' => [['description' => 'Private deliverable', 'amount' => 100]],
                'subtotal_amount' => 100, 'tax_amount' => 0, 'total_amount' => 100,
                'currency' => 'PKR', 'status' => 'sent',
            ]);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'DEL-1001',
                'status' => 'fulfilled',
                'customer_name' => 'Private Customer',
                'customer_phone' => '+923009998877',
                'shipping_address' => 'Private delivery address',
                'delivery_zone_name' => 'Private neighborhood',
                'customer_note' => 'Private order note',
            ]);
            $hold = DataRetentionHold::query()->create([
                'record_type' => 'restaurant_reservation',
                'record_id' => $reservation->id,
                'reason' => 'Retain reservation details for a dispute',
            ]);
            $proposalHold = DataRetentionHold::query()->create([
                'record_type' => 'professional_service_proposal',
                'record_id' => $proposal->id,
                'reason' => 'Retain the approved proposal for a dispute',
            ]);
            $deletion = CustomerDeletionRequest::query()->create([
                'customer_id' => $customer->id,
                'requested_by_user_id' => $user->id,
                'reason' => 'Customer erasure request',
                'status' => 'scheduled',
                'requested_at' => now()->subDays(31),
                'scheduled_for' => now()->subDay(),
            ]);
        });

        Artisan::call('customer-deletions:process');
        $this->assertDatabaseHas('customer_deletion_requests', ['id' => $deletion->id, 'status' => 'on_hold']);
        $this->assertDatabaseHas('restaurant_reservations', ['id' => $reservation->id, 'customer_note' => 'Private anniversary surprise details']);
        $this->assertSame('923009998877', $webhookInbound->fresh()->payload['from'], 'A legal hold must preserve matching inbound webhook evidence.');
        $this->assertSame('923009998877', $webhookStatus->fresh()->payload['recipient_id'], 'A legal hold must preserve matching status webhook evidence.');
        $this->assertDatabaseHas('webhook_events', ['id' => $webhookPending->id, 'status' => 'pending']);

        TenantContext::runForTenant($tenant->id, function () use ($hold, $proposalHold): void {
            $hold->forceFill(['released_at' => now()])->save();
            $proposalHold->forceFill(['released_at' => now()])->save();
        });
        Artisan::call('customer-deletions:process');

        $this->assertDatabaseHas('customer_deletion_requests', [
            'id' => $deletion->id,
            'status' => 'completed',
            'customer_identifier_hash' => hash_hmac('sha256', '923009998877', (string) config('app.key')),
        ]);
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'display_name' => 'Deleted customer', 'whatsapp_wa_id' => 'deleted-'.$customer->id, 'profile_metadata' => null]);
        $this->assertDatabaseHas('messages', ['id' => $message->id, 'body' => null, 'metadata' => null]);
        $this->assertDatabaseHas('messages', [
            'id' => $sendingMessage->id,
            'delivery_status' => 'failed',
            'body' => null,
            'metadata' => null,
        ]);
        $this->assertDatabaseHas('commerce_order_sessions', ['id' => $commerceSession->id, 'state' => 'expired', 'shipping_address' => null, 'last_reply' => null, 'product_id' => null, 'quantity' => null]);
        $this->assertDatabaseMissing('commerce_order_session_items', ['id' => $commerceSessionItem->id]);
        $this->assertDatabaseHas('restaurant_reservation_sessions', ['id' => $reservationSession->id, 'state' => 'expired', 'reservation_id' => null, 'party_size' => null, 'local_date' => null, 'local_time' => null]);
        $this->assertDatabaseHas('conversation_booking_sessions', ['id' => $bookingSession->id, 'state' => 'expired', 'service_id' => null, 'staff_id' => null, 'local_date' => null, 'offered_services' => null, 'offered_staff' => null, 'offered_slots' => null, 'appointment_id' => null]);
        $this->assertDatabaseHas('conversations', ['id' => $conversation->id, 'status' => 'closed', 'automation_state' => 'WAITING_FOR_STAFF', 'handover_reason' => null, 'labels' => null, 'last_message_at' => null]);
        $inboundWebhookPayload = $webhookInbound->fresh()->payload;
        $this->assertTrue($inboundWebhookPayload['redacted']);
        $this->assertArrayNotHasKey('from', $inboundWebhookPayload);
        $this->assertArrayNotHasKey('text', $inboundWebhookPayload);
        $this->assertArrayNotHasKey('_contact_name', $inboundWebhookPayload);
        $this->assertSame('wamid.customer-deletion-inbound', $inboundWebhookPayload['id']);
        $statusWebhookPayload = $webhookStatus->fresh()->payload;
        $this->assertTrue($statusWebhookPayload['redacted']);
        $this->assertArrayNotHasKey('recipient_id', $statusWebhookPayload);
        $this->assertSame('delivered', $statusWebhookPayload['status']);
        $this->assertDatabaseHas('webhook_events', ['id' => $webhookPending->id, 'status' => 'failed']);
        $pendingWebhookPayload = $webhookPending->fresh()->payload;
        $this->assertTrue($pendingWebhookPayload['redacted']);
        $this->assertArrayNotHasKey('from', $pendingWebhookPayload);
        $this->assertArrayNotHasKey('text', $pendingWebhookPayload);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'customer_id' => $customer->id, 'customer_name' => null, 'customer_phone' => null, 'shipping_address' => null, 'delivery_zone_name' => null, 'customer_note' => null]);
        $this->assertDatabaseHas('restaurant_reservations', ['id' => $reservation->id, 'customer_note' => null]);
        $this->assertDatabaseHas('professional_service_leads', ['id' => $lead->id, 'conversation_id' => null, 'title' => null, 'service_interest' => null, 'scope_summary' => null, 'budget_currency' => null, 'budget_amount' => null, 'preferred_timeline' => null, 'qualification_data' => null]);
        $this->assertDatabaseHas('professional_service_proposals', ['id' => $proposal->id, 'title' => 'Redacted proposal', 'scope_summary' => '']);
        $this->assertSame([], TenantContext::runForTenant($tenant->id, fn () => \App\Models\ProfessionalServiceProposal::query()->findOrFail($proposal->id)->line_items));

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $note = ConversationNote::query()->where('conversation_id', $conversation->id)->firstOrFail();
            $this->assertSame('', $note->body);
        });
    }

    public function test_json_and_csv_exports_include_only_the_current_workspaces_records(): void
    {
        [$user, $tenant] = $this->workspace('csv-audit-export@example.test');
        [$otherUser, $otherTenant] = $this->workspace('other-csv-audit-export@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($tenant, $user): void {
            AuditEvent::query()->create([
                'tenant_id' => $tenant->id,
                'actor_user_id' => $user->id,
                'event' => 'csv.audit.visible',
                'subject_type' => 'customer',
                'ip_address' => '192.0.2.20',
                'user_agent' => 'CSV audit test agent',
                'metadata' => ['scope' => 'current workspace'],
                'created_at' => now(),
            ]);
        });
        TenantContext::runForTenant($otherTenant->id, function () use ($otherTenant, $otherUser): void {
            AuditEvent::query()->create([
                'tenant_id' => $otherTenant->id,
                'actor_user_id' => $otherUser->id,
                'event' => 'csv.audit.secret',
                'metadata' => ['scope' => 'other workspace'],
                'created_at' => now(),
            ]);
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $csv = $this->get('/business/data-export?format=csv')->assertOk()->streamedContent();
        $json = $this->get('/business/data-export?format=json')->assertOk()->streamedContent();

        foreach ([$csv, $json] as $export) {
            $this->assertStringContainsString('csv.audit.visible', $export);
            $this->assertStringContainsString('current workspace', $export);
            $this->assertStringContainsString('current.workspace.private.message', $export);
            $this->assertStringNotContainsString('csv.audit.secret', $export);
            $this->assertStringNotContainsString('other workspace', $export);
            $this->assertStringNotContainsString('other.workspace.secret.message', $export);
            $this->assertStringNotContainsString('923001234511', $export);
        }
        $this->assertStringContainsString('audit_event', $csv);
        $this->assertStringContainsString('audit_events', $json);
    }

    public function test_json_and_csv_exports_include_appointment_events_reminders_and_reschedules(): void
    {
        [$user, $tenant] = $this->workspace('appointment-history-export@example.test');

        TenantContext::runForTenant($tenant->id, function (): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234599']);
            $service = Service::query()->create([
                'name' => 'Export consultation', 'price_amount' => '100.00', 'currency' => 'PKR',
                'duration_minutes' => 30, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'active' => true,
            ]);
            $staff = Staff::query()->create(['name' => 'Export staff', 'active' => true]);
            StaffService::query()->create(['staff_id' => $staff->id, 'service_id' => $service->id]);

            $start = now()->addDays(2)->startOfHour();
            $end = $start->copy()->addMinutes(30);
            $appointment = Appointment::query()->create([
                'customer_id' => $customer->id, 'service_id' => $service->id, 'staff_id' => $staff->id,
                'service_name' => 'Export consultation', 'price_amount' => 100, 'currency' => 'PKR',
                'duration_minutes' => 30, 'starts_at' => $start, 'ends_at' => $end,
                'reserved_starts_at' => $start, 'reserved_ends_at' => $end,
                'status' => 'confirmed', 'source' => 'dashboard', 'idempotency_key' => 'export-appointment-history',
                'calendar_sync_status' => 'synced', 'external_event_id' => 'google-export-event',
            ]);

            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id, 'status' => 'open', 'automation_state' => 'HUMAN_HANDOVER',
                'handover_requested_at' => now(), 'handover_reason' => 'customer_requested_agent',
                'labels' => ['priority', 'booking'],
            ]);
            \App\Models\ConversationBookingSession::query()->create([
                'conversation_id' => $conversation->id, 'state' => 'hold_created',
                'service_id' => $service->id, 'staff_id' => $staff->id, 'local_date' => $start->toDateString(),
                'offered_services' => [['id' => $service->id, 'name' => 'Export consultation']],
                'offered_staff' => [['id' => $staff->id, 'name' => 'Export staff']],
                'offered_slots' => [['starts_at' => $start->toIso8601String()]],
                'appointment_id' => $appointment->id, 'expires_at' => now()->addHour(),
            ]);
            $firstMessage = Message::query()->create([
                'conversation_id' => $conversation->id, 'direction' => 'inbound',
                'message_type' => 'text', 'body' => 'Initial booking request',
            ]);
            Message::query()->create([
                'conversation_id' => $conversation->id, 'reply_to_message_id' => $firstMessage->id,
                'direction' => 'outbound', 'message_type' => 'text', 'body' => 'Booking details shared',
            ]);

            $order = \App\Models\Order::query()->create([
                'customer_id' => $customer->id, 'order_number' => 'EXPORT-ORDER-001',
                'status' => 'confirmed', 'subtotal_amount' => 100, 'shipping_amount' => 0,
                'total_amount' => 100, 'currency' => 'PKR', 'customer_name' => 'Export Customer',
                'customer_phone' => '923001234599',
            ]);
            \App\Models\OrderItem::query()->create([
                'order_id' => $order->id, 'product_name' => 'Export item', 'quantity' => 1,
                'unit_price' => 100, 'line_total' => 100, 'modifiers_snapshot' => [['name' => 'No sugar']],
                'variant_snapshot' => ['size' => 'Regular'], 'kitchen_status' => 'ready',
            ]);
            \App\Models\OrderStatusNotification::query()->create([
                'order_id' => $order->id, 'event' => 'confirmed', 'status' => 'queued',
            ]);
            \App\Models\RestaurantReservation::query()->create([
                'customer_id' => $customer->id, 'party_size' => 2,
                'starts_at' => $start, 'ends_at' => $end, 'status' => 'confirmed',
                'source' => 'dashboard', 'idempotency_key' => 'export-history-reservation',
                'customer_note' => 'Quiet table',
            ]);
            $reservation = \App\Models\RestaurantReservation::query()->where('idempotency_key', 'export-history-reservation')->firstOrFail();
            \App\Models\RestaurantReservationNotification::query()->create([
                'restaurant_reservation_id' => $reservation->id, 'event' => 'confirmed', 'status' => 'queued',
                'failure_reason' => 'awaiting_delivery',
            ]);
            AppointmentEvent::query()->create([
                'appointment_id' => $appointment->id, 'event_type' => 'export_history_event',
                'actor_type' => 'system', 'metadata' => ['detail' => 'appointment event metadata'],
            ]);
            AppointmentReminder::query()->create([
                'appointment_id' => $appointment->id, 'channel' => 'whatsapp', 'reminder_type' => '2_hours',
                'scheduled_at' => $start->copy()->subHours(2), 'status' => 'sent',
                'idempotency_key' => 'export-appointment-reminder', 'attempts' => 1,
                'sent_at' => $start->copy()->subHours(2), 'provider_message_id' => 'wamid.export-reminder',
            ]);
            AppointmentReschedule::query()->create([
                'appointment_id' => $appointment->id,
                'old_starts_at' => $start->copy()->subDay(), 'old_ends_at' => $end->copy()->subDay(),
                'old_reserved_starts_at' => $start->copy()->subDay(), 'old_reserved_ends_at' => $end->copy()->subDay(),
                'new_starts_at' => $start, 'new_ends_at' => $end,
                'new_reserved_starts_at' => $start, 'new_reserved_ends_at' => $end,
                'status' => 'synced', 'idempotency_key' => 'export-appointment-reschedule',
            ]);
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $json = $this->get('/business/data-export?format=json')->assertOk()->streamedContent();
        $csv = $this->get('/business/data-export?format=csv')->assertOk()->streamedContent();

        foreach ([$json, $csv] as $body) {
            $this->assertStringContainsString('export_history_event', $body);
            $this->assertStringContainsString('appointment event metadata', $body);
            $this->assertStringContainsString('wamid.export-reminder', $body);
            $this->assertStringContainsString('export-appointment-reschedule', $body);
            $this->assertStringContainsString('EXPORT-ORDER-001', $body);
            $this->assertStringContainsString('No sugar', $body);
            $this->assertStringContainsString('awaiting_delivery', $body);
            $this->assertStringContainsString('export-history-reservation', $body);
            $this->assertStringContainsString('customer_requested_agent', $body);
            $this->assertStringContainsString('HUMAN_HANDOVER', $body);
            $this->assertStringContainsString('offered_slots', $body);
            $this->assertStringContainsString('reply_to_message_id', $body);
        }
    }

    private function createConversationData(Tenant $tenant, string $waId, string $body, int $ageDays = 0): void
    {
        TenantContext::runForTenant($tenant->id, function () use ($waId, $body, $ageDays): void {
            $customer = Customer::query()->create(['whatsapp_wa_id' => $waId, 'display_name' => 'Export Customer']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now()->subDays($ageDays),
            ]);
            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => $body,
                'metadata' => ['source' => 'test'],
                'sent_at' => now()->subDays($ageDays),
            ]);
        });
    }

    private function workspace(string $email = 'export-admin@example.test'): array
    {
        $user = User::query()->create(['name' => 'Export Admin', 'email' => $email, 'password' => 'StrongPassword123']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create(['name' => 'Export Workspace', 'slug' => str_replace(['@', '.'], '-', $email)]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        return [$user, $tenant];
    }
}
