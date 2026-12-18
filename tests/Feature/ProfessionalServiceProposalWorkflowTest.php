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
use App\Services\Messaging\WhatsAppMessageService;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
            $sent = $workflow->markSent($approved);
            $this->assertSame('sent', $sent->status);
            $this->assertSame('proposal_pending', TenantContext::runForTenant($tenant->id, fn () => $lead->fresh()->status));

            $accepted = $workflow->accept($sent);
            $this->assertSame('accepted', $accepted->status);
            $this->assertSame('converted', $lead->fresh()->status);
            $this->assertNotNull($lead->fresh()->converted_at);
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
            $sent = $workflow->markSent($proposal);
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
        $this->post('/business/proposals/'.$proposal->id.'/approve')->assertRedirect();
        $this->assertSame('approved', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));

        $outbound = new Message();
        $outbound->setAttribute('id', (string) Str::uuid());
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
        $this->assertSame('sent', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));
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
            'event' => 'professional_service_proposal.sent',
            'subject_id' => $proposal->id,
        ]);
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
            $sent = $workflow->markSent($approved);
            $this->assertSame('sent', $sent->status);
            $this->assertSame('proposal_pending', TenantContext::runForTenant($tenant->id, fn () => $lead->fresh()->status));

            $accepted = $workflow->accept($sent);
            $this->assertSame('accepted', $accepted->status);
            $this->assertSame('converted', $lead->fresh()->status);
            $this->assertNotNull($lead->fresh()->converted_at);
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
            $sent = $workflow->markSent($proposal);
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
        $this->post('/business/proposals/'.$proposal->id.'/approve')->assertRedirect();
        $this->assertSame('approved', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));

        $outbound = new Message();
        $outbound->setAttribute('id', (string) Str::uuid());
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
        $this->assertSame('sent', TenantContext::runForTenant($tenant->id, fn () => $proposal->fresh()->status));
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
            'event' => 'professional_service_proposal.sent',
            'subject_id' => $proposal->id,
        ]);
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
