<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicConversationPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_clinic_staff_can_only_list_and_open_conversations_assigned_to_them(): void
    {
        [$tenant, $staffA, $staffB, $manager, $own, $other, $unassigned] = $this->clinicWorkspace();

        $this->actingAs($staffA)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/conversations')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Business/Conversations/Index')
            ->has('conversations', 1)
            ->where('conversations.0.id', $own->id));

        $this->get('/conversations/'.$own->id)->assertOk();
        $this->get('/conversations/'.$other->id)->assertNotFound();
        $this->get('/conversations/'.$unassigned->id)->assertNotFound();
        $this->post('/conversations/'.$unassigned->id.'/take')->assertForbidden();
        $this->post('/conversations/'.$unassigned->id.'/handover', ['reason' => 'Clinic staff review'])->assertForbidden();
        $this->post('/conversations/'.$other->id.'/handover', ['reason' => 'Clinic staff review'])->assertForbidden();
        $this->post('/conversations/'.$own->id.'/take')->assertRedirect();

        $this->assertDatabaseHas('conversations', [
            'id' => $own->id,
            'tenant_id' => $tenant->id,
            'assigned_user_id' => $staffA->id,
            'automation_state' => 'HUMAN_ACTIVE',
        ]);
    }

    public function test_clinic_manager_can_review_all_tenant_conversations_for_supervision(): void
    {
        [$tenant, , , $manager, $own, $other, $unassigned] = $this->clinicWorkspace();

        $this->actingAs($manager)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/conversations')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Business/Conversations/Index')
            ->has('conversations', 3));
        $this->get('/conversations/'.$other->id)->assertOk();
        $this->get('/conversations/'.$unassigned->id)->assertOk();
        $this->get('/conversations/'.$own->id)->assertOk();
    }

    private function clinicWorkspace(): array
    {
        $tenant = Tenant::query()->create([
            'name' => 'Clinic Privacy Workspace',
            'slug' => 'clinic-privacy-workspace',
            'business_type' => 'clinic',
            'timezone' => 'Asia/Karachi',
        ]);

        $staffA = $this->user('clinic-staff-a@example.test');
        $staffB = $this->user('clinic-staff-b@example.test');
        $manager = $this->user('clinic-manager@example.test');
        $tenant->users()->attach($staffA->id, ['role' => 'staff', 'status' => 'active']);
        $tenant->users()->attach($staffB->id, ['role' => 'staff', 'status' => 'active']);
        $tenant->users()->attach($manager->id, ['role' => 'manager', 'status' => 'active']);

        [$own, $other, $unassigned] = TenantContext::runForTenant($tenant->id, function () use ($staffA, $staffB): array {
            $create = function (string $phone, ?int $assignedUserId): Conversation {
                $customer = Customer::query()->create(['whatsapp_wa_id' => $phone]);

                return Conversation::query()->create([
                    'customer_id' => $customer->id,
                    'status' => 'open',
                    'automation_state' => 'WAITING_FOR_STAFF',
                    'assigned_user_id' => $assignedUserId,
                    'last_message_at' => now(),
                ]);
            };

            return [
                $create('923009991101', $staffA->id),
                $create('923009991102', $staffB->id),
                $create('923009991103', null),
            ];
        });

        return [$tenant, $staffA, $staffB, $manager, $own, $other, $unassigned];
    }

    private function user(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Clinic Staff',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }
}
