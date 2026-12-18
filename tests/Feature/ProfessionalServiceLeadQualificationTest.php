<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ProfessionalServices\LeadQualificationService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfessionalServiceLeadQualificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_quote_requests_create_one_tenant_scoped_lead_and_replays_are_idempotent(): void
    {
        $user = User::query()->create([
            'name' => 'Lead Owner',
            'email' => 'lead-owner@example.test',
            'password' => 'StrongPassword123',
            'email_verified_at' => now(),
        ]);
        $tenant = Tenant::query()->create([
            'name' => 'Professional Workspace',
            'slug' => 'professional-lead-workspace',
            'business_type' => 'professional_services',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        $conversation = TenantContext::runForTenant($tenant->id, function (): Conversation {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923009998877']);
            return Conversation::query()->create(['customer_id' => $customer->id]);
        });

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $service = app(LeadQualificationService::class);
            $first = $service->captureQuoteRequest($conversation, 'Please send a quotation for a website.', 'wamid.quote-1');
            $replayed = $service->captureQuoteRequest($conversation, 'Please send a quotation for a website.', 'wamid.quote-1');
            $updated = $service->captureQuoteRequest($conversation, 'We also need an admin portal.', 'wamid.quote-2');

            $this->assertSame($first->id, $replayed->id);
            $this->assertSame($first->id, $updated->id);
            $this->assertStringContainsString('admin portal', $updated->scope_summary);
            $this->assertSame(['wamid.quote-1', 'wamid.quote-2'], $updated->qualification_data['inbound_message_ids']);
            $this->assertSame('new', $updated->status);
            $this->assertDatabaseCount('professional_service_leads', 1);
        });
    }
}
