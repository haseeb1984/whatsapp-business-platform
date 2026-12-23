<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConversationHandoverTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_take_conversation_add_private_note_reply_and_release_automation(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Http::fake([
            'https://graph.facebook.com/v24.0/123456789012345/messages' => Http::response([
                'messages' => [['id' => 'wamid.staff-inbox-reply']],
            ], 200),
        ]);

        [$user, $tenant] = $this->workspace('handover-staff@example.test', 'staff');
        $conversation = $this->conversation($tenant, 'WAITING_FOR_STAFF', '123456789012345');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/conversations/'.$conversation->id.'/take')->assertRedirect();
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'automation_state' => 'HUMAN_ACTIVE',
            'assigned_user_id' => $user->id,
        ]);

        $this->post('/conversations/'.$conversation->id.'/notes', ['body' => 'Customer prefers afternoon appointments.'])->assertRedirect();
        $note = TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->firstOrFail());
        $this->assertSame('Customer prefers afternoon appointments.', $note->body);
        $this->assertStringNotContainsString('Customer prefers afternoon appointments.', (string) $note->getRawOriginal('body'));

        $this->post('/conversations/'.$conversation->id.'/reply', ['body' => 'A team member will help you shortly.'])->assertRedirect();
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'provider_message_id' => 'wamid.staff-inbox-reply',
        ]);

        $this->post('/conversations/'.$conversation->id.'/release')->assertRedirect();
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'automation_state' => 'AUTO_ACTIVE',
            'assigned_user_id' => null,
        ]);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('audit_events', 4);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $user->id,
            'event' => 'conversations.take',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $user->id,
            'event' => 'conversations.reply',
        ]);
    }

    public function test_staff_cannot_send_a_reply_without_taking_ownership_first(): void
    {
        Http::fake();
        [$user, $tenant] = $this->workspace('handover-not-owner@example.test', 'staff');
        $conversation = $this->conversation($tenant, 'WAITING_FOR_STAFF');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/conversations/'.$conversation->id.'/reply', ['body' => 'I will help.'])
            ->assertStatus(409);

        Http::assertNothingSent();
        $this->assertDatabaseCount('messages', 1);
    }

    public function test_staff_cannot_open_another_tenants_conversation(): void
    {
        [$user, $tenantA] = $this->workspace('handover-tenant-a@example.test', 'staff');
        [, $tenantB] = $this->workspace('handover-tenant-b@example.test', 'business_admin');
        $conversation = $this->conversation($tenantB, 'WAITING_FOR_STAFF');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenantA->id])
            ->get('/conversations/'.$conversation->id)
            ->assertNotFound();
    }

    public function test_user_cannot_mutate_another_tenants_conversation_through_inbox_actions(): void
    {
        Http::fake();

        [$user, $tenantA] = $this->workspace('handover-action-tenant-a@example.test', 'business_admin');
        [, $tenantB] = $this->workspace('handover-action-tenant-b@example.test', 'business_admin');
        $conversation = $this->conversation($tenantB, 'WAITING_FOR_STAFF');

        $auditEventsForTenantABefore = DB::table('audit_events')->where('tenant_id', $tenantA->id)->count();
        $auditEventsForTenantBBefore = DB::table('audit_events')->where('tenant_id', $tenantB->id)->count();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenantA->id]);

        $this->post('/conversations/'.$conversation->id.'/take')->assertNotFound();
        $this->post('/conversations/'.$conversation->id.'/notes', ['body' => 'Unauthorized note'])->assertNotFound();
        $this->post('/conversations/'.$conversation->id.'/reply', ['body' => 'Unauthorized reply'])->assertNotFound();
        $this->post('/conversations/'.$conversation->id.'/release')->assertNotFound();
        $this->post('/conversations/'.$conversation->id.'/handover', ['reason' => 'Unauthorized handover'])->assertNotFound();
        $this->put('/conversations/'.$conversation->id.'/assign', ['assigned_user_id' => $user->id])->assertNotFound();
        $this->post('/conversations/'.$conversation->id.'/close')->assertNotFound();
        $this->post('/conversations/'.$conversation->id.'/reopen')->assertNotFound();
        $this->get('/conversations')->assertOk()->assertDontSee($conversation->id);

        Http::assertNothingSent();
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenantB->id,
            'automation_state' => 'WAITING_FOR_STAFF',
            'assigned_user_id' => null,
        ]);
        $this->assertDatabaseCount('conversation_notes', 0);
        $this->assertDatabaseCount('messages', 1);
        $this->assertSame(
            $auditEventsForTenantABefore + 8,
            DB::table('audit_events')->where('tenant_id', $tenantA->id)->count(),
        );
        $this->assertSame(
            $auditEventsForTenantBBefore,
            DB::table('audit_events')->where('tenant_id', $tenantB->id)->count(),
        );
    }

    public function test_business_admin_can_assign_conversation_to_another_active_workspace_member(): void
    {
        [$admin, $tenant] = $this->workspace('handover-admin@example.test', 'business_admin');
        $staff = User::query()->create([
            'name' => 'Assigned Staff',
            'email' => 'assigned-staff@example.test',
            'password' => 'StrongPassword123',
        ]);
        $staff->forceFill(['email_verified_at' => now()])->save();
        $tenant->users()->attach($staff->id, ['role' => 'manager', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        $conversation = $this->conversation($tenant, 'AUTO_ACTIVE');

        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id])
            ->put('/conversations/'.$conversation->id.'/assign', ['assigned_user_id' => $staff->id])
            ->assertRedirect();

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'assigned_user_id' => $staff->id,
            'automation_state' => 'WAITING_FOR_STAFF',
        ]);
    }

    public function test_manager_can_access_inbox_and_appears_as_an_assignable_team_member(): void
    {
        [$manager, $tenant] = $this->workspace('handover-manager@example.test', 'manager');
        $conversation = $this->conversation($tenant, 'WAITING_FOR_STAFF');

        $this->actingAs($manager)->withSession(['current_tenant_id' => $tenant->id]);

        $this->get('/conversations')->assertOk();
        $this->get('/conversations/'.$conversation->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Business/Conversations/Show')
                ->where('team_members.0.id', $manager->id)
                ->where('current_user_role', 'manager')
            );

        $this->put('/conversations/'.$conversation->id.'/assign', ['assigned_user_id' => $manager->id])->assertForbidden();
    }

    public function test_staff_cannot_assign_or_close_conversations(): void
    {
        [$user, $tenant] = $this->workspace('handover-staff-restrictions@example.test', 'staff');
        $conversation = $this->conversation($tenant, 'WAITING_FOR_STAFF');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->put('/conversations/'.$conversation->id.'/assign', ['assigned_user_id' => $user->id])->assertForbidden();
        $this->post('/conversations/'.$conversation->id.'/close')->assertForbidden();
    }

    public function test_inbox_index_lists_only_the_active_workspaces_conversations(): void
    {
        [$user, $tenantA] = $this->workspace('handover-index-tenant-a@example.test', 'staff');
        [, $tenantB] = $this->workspace('handover-index-tenant-b@example.test', 'business_admin');

        $ownConversation = $this->conversation($tenantA, 'WAITING_FOR_STAFF');
        $foreignConversation = $this->conversation($tenantB, 'WAITING_FOR_STAFF');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenantA->id])
            ->get('/conversations')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Business/Conversations/Index')
                ->has('conversations', 1)
                ->where('conversations.0.id', $ownConversation->id)
                ->missing('conversations.1.id')
            );

        $this->assertNotSame($ownConversation->id, $foreignConversation->id);
    }

    public function test_conversation_detail_never_includes_another_tenants_messages_or_notes(): void
    {
        [$user, $tenantA] = $this->workspace('handover-detail-tenant-a@example.test', 'staff');
        [$foreignUser, $tenantB] = $this->workspace('handover-detail-tenant-b@example.test', 'business_admin');
        $conversation = $this->conversation($tenantA, 'WAITING_FOR_STAFF');
        $foreignConversation = $this->conversation($tenantB, 'WAITING_FOR_STAFF');

        TenantContext::runForTenant($tenantB->id, function () use ($foreignConversation, $foreignUser): void {
            ConversationNote::query()->create([
                'conversation_id' => $foreignConversation->id,
                'created_by_user_id' => $foreignUser->id,
                'body' => 'FOREIGN_PRIVATE_NOTE_SENTINEL',
            ]);
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenantA->id])
            ->get('/conversations/'.$conversation->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Business/Conversations/Show')
                ->has('messages', 1)
                ->missing('messages.1')
                ->has('notes', 0)
                ->where('conversation.id', $conversation->id)
            );

        $this->get('/conversations/'.$foreignConversation->id)->assertNotFound();
    }

    public function test_staff_can_update_conversation_labels_and_filter_the_inbox_by_label(): void
    {
        [$user, $tenant] = $this->workspace('conversation-labels@example.test', 'staff');
        $conversation = $this->conversation($tenant, 'WAITING_FOR_STAFF');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->put('/conversations/'.$conversation->id.'/labels', ['labels' => ['VIP', 'follow-up']])
            ->assertRedirect();

        $stored = TenantContext::runForTenant($tenant->id, fn () => Conversation::query()->findOrFail($conversation->id));
        $this->assertSame(['VIP', 'follow-up'], $stored->labels);

        $this->get('/conversations?label=VIP')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Business/Conversations/Index')
                ->has('conversations', 1)
                ->where('conversations.0.labels', ['VIP', 'follow-up']));

        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $user->id,
            'event' => 'conversations.labels_updated',
            'subject_id' => $conversation->id,
        ]);
    }

    public function test_conversation_labels_are_validated_and_cannot_be_changed_cross_tenant(): void
    {
        [$userA, $tenantA] = $this->workspace('conversation-labels-tenant-a@example.test', 'business_admin');
        [$userB, $tenantB] = $this->workspace('conversation-labels-tenant-b@example.test', 'business_admin');
        $conversation = $this->conversation($tenantB, 'WAITING_FOR_STAFF');

        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);
        $this->put('/conversations/'.$conversation->id.'/labels', ['labels' => ['VIP']])->assertNotFound();

        $this->actingAs($userB)->withSession(['current_tenant_id' => $tenantB->id])
            ->put('/conversations/'.$conversation->id.'/labels', ['labels' => array_map(fn (int $i): string => 'label-'.$i, range(1, 11))])
            ->assertSessionHasErrors('labels');
        $this->assertDatabaseMissing('audit_events', ['event' => 'conversations.labels_updated', 'subject_id' => $conversation->id]);
    }

    public function test_internal_junction_workspace_can_use_the_ordinary_conversation_inbox_and_handover_flow(): void
    {
        [$user, $tenant] = $this->workspace('junction-internal-inbox@example.test', 'business_admin');
        $tenant->forceFill([
            'is_internal' => true,
            'internal_key' => 'junction-systems',
            'name' => 'Junction Systems',
        ])->save();
        $conversation = $this->conversation($tenant, 'WAITING_FOR_STAFF');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/conversations')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Business/Conversations/Index')
                ->has('conversations', 1)
                ->where('conversations.0.id', $conversation->id));

        $this->post('/conversations/'.$conversation->id.'/take')->assertRedirect();

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'HUMAN_ACTIVE',
            'assigned_user_id' => $user->id,
        ]);
    }

    public function test_inbound_whatsapp_image_is_streamed_through_authenticated_meta_media_proxy(): void
    {
        config(['services.meta.graph_api_version' => 'v24.0']);
        Http::fake([
            'https://graph.facebook.com/v24.0/meta-media-asset-1' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/test-image',
            ], 200),
            'https://lookaside.fbsbx.com/*' => Http::response('fake-jpeg-bytes', 200, [
                'Content-Type' => 'image/jpeg',
            ]),
        ]);

        [$user, $tenant] = $this->workspace('media-proxy-owner@example.test', 'business_admin');
        $conversation = $this->conversation($tenant, 'WAITING_FOR_STAFF', '123456789012345');
        $message = TenantContext::runForTenant($tenant->id, function () use ($conversation): Message {
            return Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'image',
                'body' => 'Attached photo',
                'provider_message_id' => 'wamid.media-proxy-image',
                'delivery_status' => 'received',
                'metadata' => [
                    'image' => ['id' => 'meta-media-asset-1', 'mime_type' => 'image/jpeg'],
                    '_origin_phone_number_id' => '123456789012345',
                ],
                'sent_at' => now(),
            ]);
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/conversations/'.$conversation->id.'/messages/'.$message->id.'/media')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertSee('fake-jpeg-bytes');

        Http::assertSentCount(2);
    }

    public function test_manager_can_record_an_audited_unknown_delivery_review_without_changing_provider_status_or_resending(): void
    {
        [$manager, $tenant] = $this->workspace('unknown-delivery-review@example.test', 'manager');
        $conversation = $this->conversation($tenant, 'HUMAN_ACTIVE');
        $message = TenantContext::runForTenant($tenant->id, fn (): Message => Message::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Your appointment is confirmed.',
            'delivery_status' => 'unknown',
            'metadata' => [],
        ]));

        $this->actingAs($manager)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/conversations/'.$conversation->id.'/messages/'.$message->id.'/delivery-review', [
                'outcome' => 'customer_confirmed_received',
                'reason' => 'Customer replied by phone and confirmed receipt.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $reviewed = TenantContext::runForTenant($tenant->id, fn (): Message => Message::query()->findOrFail($message->id));
        $this->assertSame('unknown', $reviewed->delivery_status);
        $this->assertSame('customer_confirmed_received', data_get($reviewed->metadata, 'manual_reconciliation.outcome'));
        $this->assertSame('Customer replied by phone and confirmed receipt.', data_get($reviewed->metadata, 'manual_reconciliation.reason'));
        $this->assertSame($manager->id, data_get($reviewed->metadata, 'manual_reconciliation.actor_user_id'));

        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $manager->id,
            'event' => 'conversations.message_delivery_reviewed',
            'subject_type' => Message::class,
            'subject_id' => $message->id,
        ]);
    }

    public function test_staff_cannot_record_unknown_delivery_reviews(): void
    {
        [$staff, $tenant] = $this->workspace('unknown-delivery-review-staff@example.test', 'staff');
        $conversation = $this->conversation($tenant, 'HUMAN_ACTIVE');
        $message = TenantContext::runForTenant($tenant->id, fn (): Message => Message::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Follow-up',
            'delivery_status' => 'unknown',
            'metadata' => [],
        ]));

        $this->actingAs($staff)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/conversations/'.$conversation->id.'/messages/'.$message->id.'/delivery-review', [
                'outcome' => 'unable_to_confirm',
                'reason' => 'No customer response was received.',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('audit_events', [
            'event' => 'conversations.message_delivery_reviewed',
            'subject_id' => $message->id,
        ]);
    }

    public function test_unknown_delivery_review_rejects_messages_with_known_provider_status_and_duplicate_reviews(): void
    {
        [$admin, $tenant] = $this->workspace('unknown-delivery-review-conflict@example.test', 'business_admin');
        $conversation = $this->conversation($tenant, 'HUMAN_ACTIVE');
        $message = TenantContext::runForTenant($tenant->id, fn (): Message => Message::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Known delivery',
            'delivery_status' => 'delivered',
            'metadata' => [],
        ]));

        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);
        $payload = ['outcome' => 'customer_confirmed_received', 'reason' => 'Customer confirmed this message was received.'];
        $this->post('/conversations/'.$conversation->id.'/messages/'.$message->id.'/delivery-review', $payload)->assertStatus(409);

        TenantContext::runForTenant($tenant->id, function () use ($message): void {
            $unknown = Message::query()->findOrFail($message->id);
            $unknown->forceFill(['delivery_status' => 'unknown', 'metadata' => [
                'manual_reconciliation' => [
                    'outcome' => 'unable_to_confirm',
                    'reason' => 'Previously reviewed by a manager.',
                    'actor_user_id' => 999,
                    'reviewed_at' => now()->toIso8601String(),
                ],
            ]])->save();
        });
        $this->post('/conversations/'.$conversation->id.'/messages/'.$message->id.'/delivery-review', $payload)->assertStatus(409);
    }

    private function conversation(Tenant $tenant, string $state, ?string $phoneNumberId = null): Conversation
    {
        return TenantContext::runForTenant($tenant->id, function () use ($state, $phoneNumberId): Conversation {
            WhatsAppConnection::query()->create([
                'phone_number_id' => $phoneNumberId ?? (string) random_int(100000000000000, 999999999999999),
                'waba_id' => '987654321098765',
                'access_token' => 'test-long-lived-access-token',
                'status' => 'active',
                'verified_at' => now(),
            ]);
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001112233']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => $state,
            ]);
            Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Please have someone contact me.',
                'provider_message_id' => 'wamid.handover-'.str_replace('-', '', $conversation->id),
                'delivery_status' => 'received',
                'sent_at' => now(),
            ]);

            return $conversation;
        });
    }

    private function workspace(string $email, string $role): array
    {
        $user = User::query()->create([
            'name' => 'Workspace Member',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Conversation Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
        ]);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        return [$user, $tenant];
    }
}
