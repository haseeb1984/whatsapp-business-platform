<?php

namespace Tests\Feature;

use App\Enums\MessageActor;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\ProfessionalServiceLead;
use App\Models\ProfessionalServiceProposal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Jobs\DeliverWhatsAppMessage;
use App\Services\Meta\MetaWhatsAppGraphApi;
use App\Services\Messaging\WhatsAppMessageService;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProfessionalServiceProposalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_proposal_requires_staff_approval_before_it_can_be_sent_and_customer_can_accept_it(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-lifecycle@example.test');
        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Website implementation',
                'scope_summary' => 'Discovery, implementation and handover.',
                'currency' => 'PKR',
                'line_items' => [
                    ['description' => 'Development', 'quantity' => 2, 'unit_amount' => '25000.00'],
                    ['description' => 'Deployment', 'quantity' => 1, 'unit_amount' => '5000'],
                ],
                'tax_amount' => '0.00',
            ]);

            $this->assertSame('draft', $proposal->status);
            $this->assertSame('55000.00', $proposal->total_amount);
            $this->assertSame('55000.00', $proposal->subtotal_amount);
            $this->assertSame('25000.00', $proposal->line_items[0]['unit_amount']);

            try {
                $workflow->markSent($proposal);
                $this->fail('A draft proposal must not be sent.');
            } catch (ValidationException) {
                $this->assertSame('draft', $proposal->fresh()->status);
            }

            $approved = $workflow->approve($proposal, $user->id);
            $this->assertSame('approved', $approved->status);
            $queued = $workflow->markQueued($approved);
            $this->assertSame('queued', $queued->status);
            $sent = $workflow->markSent($queued);
            $this->assertSame('sent', $sent->status);
            $this->assertSame('proposal_pending', $lead->fresh()->status);

            $accepted = $workflow->accept($sent);
            $this->assertSame('accepted', $accepted->status);
            $this->assertSame('converted', $lead->fresh()->status);
            $this->assertNotNull($lead->fresh()->converted_at);
        });
    }

    public function test_late_definite_failure_does_not_reopen_a_converted_lead(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-late-failure-converted@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $attributes = [
                'title' => 'Proposal revision',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ];
            $acceptedDraft = $workflow->createDraft($lead, $user->id, $attributes);
            $workflow->approve($acceptedDraft, $user->id);
            $workflow->markQueued($acceptedDraft);
            $accepted = $workflow->markSent($acceptedDraft);

            $unknownDraft = $workflow->createDraft($lead, $user->id, [...$attributes, 'title' => 'Second revision']);
            $workflow->approve($unknownDraft, $user->id);
            $unknown = $workflow->markDeliveryFailed($workflow->markQueued($unknownDraft), true);

            $workflow->accept($accepted);
            $workflow->markDeliveryFailed($unknown, false);

            $this->assertSame('converted', $lead->fresh()->status);
            $this->assertSame('approved', $unknown->fresh()->status);
        });
    }

    public function test_provider_status_callback_can_confirm_a_previously_unknown_proposal_send(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-unknown-confirmed@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Delivery-unknown proposal',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($proposal, $user->id);
            $queued = $workflow->markQueued($proposal);
            $unknown = $workflow->markDeliveryFailed($queued, true);
            $this->assertSame('delivery_unknown', $unknown->status);

            $confirmed = $workflow->confirmProviderAcceptance($unknown);
            $this->assertSame('sent', $confirmed->status);
            $this->assertSame('sent', $workflow->confirmProviderAcceptance($confirmed)->status);
        });
    }

    public function test_withdrawing_last_sent_proposal_returns_lead_to_qualified(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-withdraw-status@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Withdrawn proposal',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($proposal, $user->id);
            $workflow->markQueued($proposal);
            $sent = $workflow->markSent($proposal);

            $withdrawn = $workflow->withdraw($sent);

            $this->assertSame('withdrawn', $withdrawn->status);
            $this->assertSame('qualified', $lead->fresh()->status);
        });
    }

    public function test_declining_one_proposal_keeps_lead_pending_while_another_proposal_is_queued(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-parallel-status@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $attributes = [
                'title' => 'Proposal revision',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ];
            $first = $workflow->createDraft($lead, $user->id, $attributes);
            $workflow->approve($first, $user->id);
            $workflow->markQueued($first);
            $sent = $workflow->markSent($first);

            $second = $workflow->createDraft($lead, $user->id, [...$attributes, 'title' => 'Second proposal']);
            $workflow->approve($second, $user->id);
            $workflow->markQueued($second);

            $declined = $workflow->decline($sent);

            $this->assertSame('declined', $declined->status);
            $this->assertSame('proposal_pending', $lead->fresh()->status);
        });
    }

    public function test_proposal_amounts_are_calculated_without_float_rounding_and_invalid_lines_are_rejected(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-amounts@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Support package',
                'scope_summary' => 'Monthly support.',
                'currency' => 'USD',
                'line_items' => [
                    ['description' => 'Support hour', 'quantity' => 3, 'unit_amount' => '0.10'],
                ],
                'tax_amount' => '0.03',
            ]);

            $this->assertSame('0.33', $proposal->total_amount);
            $this->assertSame('0.30', $proposal->subtotal_amount);

            $this->expectException(ValidationException::class);
            $workflow->createDraft($lead, $user->id, [
                'title' => 'Invalid',
                'scope_summary' => 'Invalid line',
                'currency' => 'USD',
                'line_items' => [
                    ['description' => 'Invalid quantity', 'quantity' => 0, 'unit_amount' => '1.00'],
                ],
            ]);
        });
    }

    public function test_expired_sent_proposal_cannot_be_accepted_and_is_marked_expired(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-expiry@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Expired proposal',
                'scope_summary' => 'Time-limited offer.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Project', 'quantity' => 1, 'unit_amount' => '100.00']],
                'valid_until' => now()->addDay(),
            ]);
            $workflow->approve($proposal, $user->id);
            $queued = $workflow->markQueued($proposal);
            $sent = $workflow->markSent($queued);
            $sent->forceFill(['valid_until' => now()->subDay()])->save();
            $expired = $workflow->accept($sent);

            $this->assertSame('expired', $expired->status);
            $this->assertSame('qualified', $lead->fresh()->status);
        });
    }

    public function test_staff_can_create_a_draft_but_only_a_manager_can_approve_and_send_it(): void
    {
        [$admin, $tenant, $lead] = $this->workspace('proposal-routes@example.test');
        $staff = User::query()->create([
            'name' => 'Proposal Staff',
            'email' => 'proposal-routes-staff@example.test',
            'password' => 'StrongPassword123',
        ]);
        $staff->forceFill(['email_verified_at' => now()])->save();
        $tenant->users()->attach($staff->id, ['role' => 'staff', 'status' => 'active']);

        $payload = [
            'title' => 'Website implementation',
            'scope_summary' => 'Build and hand over a website.',
            'currency' => 'PKR',
            'line_items' => [
                ['description' => 'Development', 'quantity' => 1, 'unit_amount' => '50000.00'],
            ],
            'tax_amount' => '0.00',
        ];

        $this->actingAs($staff)->withSession(['current_tenant_id' => $tenant->id]);
        $this->post('/business/leads/'.$lead->id.'/proposals', $payload)->assertRedirect();
        $proposal = TenantContext::runForTenant($tenant->id, fn () => ProfessionalServiceProposal::query()->firstOrFail());
        $this->assertSame('draft', $proposal->status);
        $this->post('/business/proposals/'.$proposal->id.'/approve')->assertForbidden();
        $this->post('/business/proposals/'.$proposal->id.'/send')->assertForbidden();
        $this->assertSame('draft', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));

        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);
        TenantContext::runForTenant($tenant->id, fn () => Message::query()->create([
            'conversation_id' => $lead->conversation_id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Please send the proposal.',
            'delivery_status' => 'received',
            'sent_at' => now(),
        ]));
        $this->post('/business/proposals/'.$proposal->id.'/approve')->assertRedirect();
        $this->assertSame('approved', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));

        $outbound = TenantContext::runForTenant($tenant->id, fn () => Message::query()->create([
            'conversation_id' => $lead->conversation_id,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Proposal',
            'delivery_status' => 'pending',
            'metadata' => [],
        ]));
        $messenger = \Mockery::mock(WhatsAppMessageService::class);
        $messenger->shouldReceive('sendText')
            ->once()
            ->withArgs(fn ($conversation, string $body, MessageActor $actor): bool =>
                $conversation->id === $lead->conversation_id
                && str_contains($body, 'Total: 50000.00 PKR')
                && $actor === MessageActor::Staff
            )
            ->andReturn($outbound);
        $this->app->instance(WhatsAppMessageService::class, $messenger);

        $this->post('/business/proposals/'.$proposal->id.'/send')->assertRedirect();
        $this->assertSame('queued', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));
        $this->assertSame('proposal_pending', TenantContext::runForTenant($tenant->id, fn () => $lead->fresh()->status));

        $this->assertDatabaseHas('audit_events', [
            'event' => 'professional_service_proposal.drafted',
            'subject_id' => $proposal->id,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'professional_service_proposal.approved',
            'subject_id' => $proposal->id,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'professional_service_proposal.queued',
            'subject_id' => $proposal->id,
        ]);
    }

    public function test_proposal_cannot_be_sent_as_freeform_text_after_the_24_hour_window(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-window-closed@example.test');
        $proposal = TenantContext::runForTenant($tenant->id, function () use ($user, $lead) {
            $workflow = app(ProposalWorkflowService::class);
            $draft = $workflow->createDraft($lead, $user->id, [
                'title' => 'Follow-up proposal',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            return $workflow->approve($draft, $user->id);
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->post('/business/proposals/'.$proposal->id.'/send')->assertUnprocessable();
        $this->assertSame('approved', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));
    }

    public function test_proposal_routes_reject_invalid_currency_and_foreign_tenant_proposal_ids(): void
    {
        [$admin, $tenant, $lead] = $this->workspace('proposal-route-validation@example.test');
        [$foreignAdmin, $foreignTenant, $foreignLead] = $this->workspace('proposal-route-foreign@example.test');
        $foreignProposal = TenantContext::runForTenant($foreignTenant->id, function () use ($foreignLead, $foreignAdmin): ProfessionalServiceProposal {
            return app(ProposalWorkflowService::class)->createDraft($foreignLead, $foreignAdmin->id, [
                'title' => 'Foreign proposal',
                'scope_summary' => 'Foreign scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
        });

        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);
        $this->post('/business/leads/'.$lead->id.'/proposals', [
            'title' => 'Invalid currency',
            'scope_summary' => 'Scope',
            'currency' => 'PK',
            'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
        ])->assertSessionHasErrors('currency');

        $this->post('/business/proposals/'.$foreignProposal->id.'/approve')->assertNotFound();
        $this->post('/business/proposals/'.$foreignProposal->id.'/send')->assertNotFound();
    }

    public function test_definite_whatsapp_delivery_failure_returns_queued_proposal_to_approved(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-delivery-failed@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Delivery retry proposal',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($proposal, $user->id);
            $queued = $workflow->markQueued($proposal);
            $failed = $workflow->markDeliveryFailed($queued);

            $this->assertSame('approved', $failed->status);
            $this->assertSame('qualified', $lead->fresh()->status);
        });
    }

    public function test_unknown_whatsapp_delivery_outcome_blocks_automatic_proposal_resend(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-delivery-unknown@example.test');

        TenantContext::runForTenant($tenant->id, function () use ($user, $lead): void {
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Unknown delivery proposal',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($proposal, $user->id);
            $queued = $workflow->markQueued($proposal);
            $unknown = $workflow->markDeliveryFailed($queued, true);

            $this->assertSame('delivery_unknown', $unknown->status);
            $this->assertSame('proposal_pending', $lead->fresh()->status);
            $this->expectException(ValidationException::class);
            $workflow->markQueued($unknown);
        });
    }

    public function test_outbox_worker_does_not_send_queued_proposal_after_professional_leads_feature_is_disabled(): void
    {
        [$user, $tenant, $lead] = $this->workspace('proposal-feature-disabled@example.test');

        [$proposal, $message] = TenantContext::runForTenant($tenant->id, function () use ($user, $lead): array {
            $workflow = app(ProposalWorkflowService::class);
            $proposal = $workflow->createDraft($lead, $user->id, [
                'title' => 'Feature-gated proposal',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($proposal, $user->id);
            $workflow->markQueued($proposal);

            WhatsAppConnection::query()->create([
                'phone_number_id' => '123456789012345',
                'waba_id' => '987654321098765',
                'access_token' => 'proposal-long-lived-access-token',
                'status' => 'active',
                'verified_at' => now(),
            ]);

            $message = Message::query()->create([
                'conversation_id' => $lead->conversation_id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => 'Proposal details',
                'delivery_status' => 'pending',
                'metadata' => [
                    'actor' => 'staff',
                    'staff_user_id' => $user->id,
                    'professional_service_proposal_id' => $proposal->id,
                    'whatsapp_connection_id' => WhatsAppConnection::query()->value('id'),
                ],
            ]);

            return [$proposal, $message];
        });

        $features = \Mockery::mock(\App\Services\Billing\FeatureEntitlement::class);
        $features->shouldReceive('allows')->once()
            ->with(\Mockery::type(Tenant::class), 'professional_leads')
            ->andReturn(false);
        $this->app->instance(\App\Services\Billing\FeatureEntitlement::class, $features);

        Http::fake();

        (new DeliverWhatsAppMessage($tenant->id, $message->id))->handle(app(MetaWhatsAppGraphApi::class));

        $this->assertDatabaseHas('messages', [
            'id' => $message->id,
            'delivery_status' => 'failed',
            'metadata->delivery_error' => 'feature_not_enabled:professional_leads',
        ]);
        $this->assertSame('approved', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));
        Http::assertNothingSent();
    }

    private function workspace(string $email): array
    {
        $user = User::query()->create([
            'name' => 'Proposal User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Professional Services Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
            'business_type' => 'professional_services',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        $lead = TenantContext::runForTenant($tenant->id, function (): ProfessionalServiceLead {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
            $conversation = Conversation::query()->create(['customer_id' => $customer->id]);
            return ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id,
                'conversation_id' => $conversation->id,
                'title' => 'Website project',
                'service_interest' => 'Web development',
                'status' => 'qualified',
                'qualified_at' => now(),
            ]);
        });

        return [$user, $tenant, $lead];
    }
}
