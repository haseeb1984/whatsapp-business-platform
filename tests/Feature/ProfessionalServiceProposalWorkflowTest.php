<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\ProfessionalServiceLead;
use App\Models\ProfessionalServiceProposal;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ProfessionalServices\ProposalWorkflowService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            $this->assertSame('proposal_pending', $lead->fresh()->status);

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
            return ProfessionalServiceLead::query()->create([
                'customer_id' => $customer->id,
                'title' => 'Website project',
                'service_interest' => 'Web development',
                'status' => 'qualified',
                'qualified_at' => now(),
            ]);
        });

        return [$user, $tenant, $lead];
    }
}
