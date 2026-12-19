<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\ProfessionalServiceLead;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProfessionalServiceLeadManagementTest extends TestCase
{
    use RefreshDatabase;


    public function test_lead_service_window_uses_created_at_when_inbound_sent_at_is_null(): void
    {
        [$manager, $tenant] = $this->workspace('lead-service-window-null-sent-at@example.test');
        $lead = $this->lead($tenant);

        TenantContext::runForTenant($tenant->id, function () use ($lead): void {
            Message::query()->create([
                'conversation_id' => $lead->conversation_id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Recent inbound message without provider timestamp',
                'sent_at' => null,
                'created_at' => now()->subMinutes(10),
            ]);
            Message::query()->create([
                'conversation_id' => $lead->conversation_id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Older provider timestamp',
                'sent_at' => now()->subHours(25),
                'created_at' => now()->subMinutes(2),
            ]);
        });

        $this->actingAs($manager)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/leads')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('leads.0.id', $lead->id)
                ->where('leads.0.service_window_open', true));
    }

    public function test_manager_can_assign_and_qualify_a_lead_with_audit_events(): void
    {
        [$manager, $tenant] = $this->workspace('lead-manager@example.test', 'manager');
        $staff = $this->member($tenant, 'lead-staff@example.test', 'staff');
        $lead = $this->lead($tenant);

        $this->actingAs($manager)->withSession(['current_tenant_id' => $tenant->id]);

        $this->get('/business/leads')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Business/Leads/Index')
                ->where('can_manage', true)
                ->has('team_members', 2)
            );

        $this->post('/business/leads/'.$lead->id.'/assignment', ['assigned_user_id' => $staff->id])->assertRedirect();
        $this->post('/business/leads/'.$lead->id.'/status', ['status' => 'qualified'])->assertRedirect();

        $this->assertDatabaseHas('professional_service_leads', [
            'id' => $lead->id,
            'tenant_id' => $tenant->id,
            'assigned_user_id' => $staff->id,
            'status' => 'qualified',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $manager->id,
            'event' => 'professional_service_lead.assigned',
            'subject_id' => $lead->id,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $manager->id,
            'event' => 'professional_service_lead.status_changed',
            'subject_id' => $lead->id,
        ]);
    }

    public function test_staff_cannot_assign_or_change_lead_status(): void
    {
        [$staff, $tenant] = $this->workspace('lead-ordinary-staff@example.test', 'staff');
        $lead = $this->lead($tenant);

        $this->actingAs($staff)->withSession(['current_tenant_id' => $tenant->id]);
        $this->post('/business/leads/'.$lead->id.'/assignment', ['assigned_user_id' => $staff->id])->assertForbidden();
        $this->post('/business/leads/'.$lead->id.'/status', ['status' => 'qualified'])->assertForbidden();

        $this->assertDatabaseHas('professional_service_leads', ['id' => $lead->id, 'status' => 'new', 'assigned_user_id' => null]);
        $this->assertDatabaseMissing('audit_events', ['event' => 'professional_service_lead.assigned']);
        $this->assertDatabaseMissing('audit_events', ['event' => 'professional_service_lead.status_changed']);
    }

    public function test_assignment_rejects_users_outside_the_active_tenant(): void
    {
        [$admin, $tenant] = $this->workspace('lead-tenant-a@example.test');
        [, $foreignTenant] = $this->workspace('lead-tenant-b@example.test');
        $foreignUser = $this->member($foreignTenant, 'lead-foreign-user@example.test', 'staff');
        $lead = $this->lead($tenant);

        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/leads/'.$lead->id.'/assignment', ['assigned_user_id' => $foreignUser->id])
            ->assertSessionHasErrors('assigned_user_id');

        $this->assertDatabaseHas('professional_service_leads', ['id' => $lead->id, 'assigned_user_id' => null]);
    }

    public function test_database_rejects_a_lead_linked_to_another_tenants_conversation(): void
    {
        [, $tenantA] = $this->workspace('lead-conversation-fk-a@example.test');
        [, $tenantB] = $this->workspace('lead-conversation-fk-b@example.test');

        $customerA = TenantContext::runForTenant($tenantA->id, function (): Customer {
            return Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
        });
        $conversationB = TenantContext::runForTenant($tenantB->id, function (): Conversation {
            return Conversation::query()->create(['customer_id' => Customer::query()->create(['whatsapp_wa_id' => '923009876543'])->id]);
        });

        $this->expectException(QueryException::class);
        DB::table('professional_service_leads')->insert([
            'id' => (string) str()->uuid(),
            'tenant_id' => $tenantA->id,
            'customer_id' => $customerA->id,
            'conversation_id' => $conversationB->id,
            'status' => 'new',
        ]);
    }

    public function test_database_rejects_a_lead_linked_to_another_customers_conversation_in_same_tenant(): void
    {
        [, $tenant] = $this->workspace('lead-conversation-customer-fk@example.test');

        [$customerA, $conversationB] = TenantContext::runForTenant($tenant->id, function (): array {
            $customerA = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
            $customerB = Customer::query()->create(['whatsapp_wa_id' => '923001234568']);
            $conversationB = Conversation::query()->create(['customer_id' => $customerB->id]);

            return [$customerA, $conversationB];
        });

        $this->expectException(QueryException::class);
        DB::table('professional_service_leads')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'customer_id' => $customerA->id,
            'conversation_id' => $conversationB->id,
            'status' => 'new',
        ]);
    }

    public function test_lead_management_cannot_access_another_tenants_lead(): void
    {
        [$admin, $tenant] = $this->workspace('lead-isolation-a@example.test');
        [, $foreignTenant] = $this->workspace('lead-isolation-b@example.test');
        $foreignLead = $this->lead($foreignTenant);

        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);
        $this->post('/business/leads/'.$foreignLead->id.'/assignment', ['assigned_user_id' => null])->assertNotFound();
        $this->post('/business/leads/'.$foreignLead->id.'/status', ['status' => 'qualified'])->assertNotFound();
        $this->get('/business/leads')->assertOk()->assertInertia(fn ($page) => $page->has('leads', 0));
    }

    public function test_converted_and_proposal_pending_leads_cannot_be_manually_rewritten(): void
    {
        [$admin, $tenant] = $this->workspace('lead-terminal-status@example.test');
        $lead = $this->lead($tenant);

        TenantContext::runForTenant($tenant->id, function () use ($lead): void {
            $lead->forceFill(['status' => 'proposal_pending'])->save();
        });

        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/leads/'.$lead->id.'/status', ['status' => 'lost'])
            ->assertStatus(409);

        $this->assertDatabaseHas('professional_service_leads', ['id' => $lead->id, 'status' => 'proposal_pending']);
    }

    private function workspace(string $email, string $role = 'business_admin'): array
    {
        $user = User::query()->create(['name' => 'Lead Manager', 'email' => $email, 'password' => 'StrongPassword123']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Professional Lead Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
            'business_type' => 'professional_services',
        ]);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        return [$user, $tenant];
    }

    private function member(Tenant $tenant, string $email, string $role): User
    {
        $user = User::query()->create(['name' => 'Workspace Member', 'email' => $email, 'password' => 'StrongPassword123']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        return $user;
    }

    private function lead(Tenant $tenant): ProfessionalServiceLead
    {
        return TenantContext::runForTenant($tenant->id, function (): ProfessionalServiceLead {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);
            $conversation = Conversation::query()->create(['customer_id' => $customer->id]);
            return ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id,
                'conversation_id' => $conversation->id,
                'title' => 'Website project',
                'service_interest' => 'Web development',
                'scope_summary' => 'Build a customer website.',
                'status' => 'new',
            ]);
        });
    }

    public function test_manager_can_reconcile_unknown_proposal_delivery_as_not_sent(): void
    {
        [$manager, $tenant] = $this->workspace('proposal-reconcile-manager@example.test', 'manager');
        $lead = $this->lead($tenant);
        $proposal = TenantContext::runForTenant($tenant->id, function () use ($manager, $lead) {
            $workflow = app(ProposalWorkflowService::class);
            $draft = $workflow->createDraft($lead, $manager->id, [
                'title' => 'Proposal requiring reconciliation',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($draft, $manager->id);
            return $workflow->markDeliveryFailed($workflow->markQueued($draft), true);
        });

        $this->actingAs($manager)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/proposals/'.$proposal->id.'/reconcile', ['outcome' => 'not_sent'])
            ->assertRedirect();

        $this->assertDatabaseHas('professional_service_proposals', ['id' => $proposal->id, 'status' => 'approved']);
        $this->assertDatabaseHas('professional_service_leads', ['id' => $lead->id, 'status' => 'qualified']);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $manager->id,
            'event' => 'professional_service_proposal.delivery_reconciled',
            'subject_id' => $proposal->id,
        ]);
        $this->get('/business/leads')->assertInertia(fn ($page) => $page
            ->where('leads.0.proposals.0.delivery_status', 'confirmed not sent'));
    }

    public function test_manager_can_reconcile_unknown_proposal_delivery_as_sent(): void
    {
        [$manager, $tenant] = $this->workspace('proposal-reconcile-sent-manager@example.test', 'manager');
        $lead = $this->lead($tenant);
        $proposal = TenantContext::runForTenant($tenant->id, function () use ($manager, $lead) {
            $workflow = app(ProposalWorkflowService::class);
            $draft = $workflow->createDraft($lead, $manager->id, [
                'title' => 'Proposal confirmed by Meta',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($draft, $manager->id);
            return $workflow->markDeliveryFailed($workflow->markQueued($draft), true);
        });

        $this->actingAs($manager)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/proposals/'.$proposal->id.'/reconcile', ['outcome' => 'sent'])
            ->assertRedirect();

        $this->assertDatabaseHas('professional_service_proposals', ['id' => $proposal->id, 'status' => 'sent']);
        $this->assertDatabaseHas('professional_service_leads', ['id' => $lead->id, 'status' => 'proposal_pending']);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $manager->id,
            'event' => 'professional_service_proposal.delivery_reconciled',
            'subject_id' => $proposal->id,
        ]);
        $this->get('/business/leads')->assertInertia(fn ($page) => $page
            ->where('leads.0.proposals.0.delivery_status', 'confirmed sent'));
    }

    public function test_staff_cannot_reconcile_unknown_proposal_delivery(): void
    {
        [$staff, $tenant] = $this->workspace('proposal-reconcile-staff@example.test', 'staff');
        $lead = $this->lead($tenant);
        $proposal = TenantContext::runForTenant($tenant->id, function () use ($staff, $lead) {
            $workflow = app(ProposalWorkflowService::class);
            $draft = $workflow->createDraft($lead, $staff->id, [
                'title' => 'Staff proposal',
                'scope_summary' => 'A project scope.',
                'currency' => 'PKR',
                'line_items' => [['description' => 'Work', 'quantity' => 1, 'unit_amount' => '100.00']],
            ]);
            $workflow->approve($draft, $staff->id);
            return $workflow->markDeliveryFailed($workflow->markQueued($draft), true);
        });

        $this->actingAs($staff)->withSession(['current_tenant_id' => $tenant->id])
            ->post('/business/proposals/'.$proposal->id.'/reconcile', ['outcome' => 'sent'])
            ->assertForbidden();

        $this->assertDatabaseHas('professional_service_proposals', ['id' => $proposal->id, 'status' => 'delivery_unknown']);
    }


}
