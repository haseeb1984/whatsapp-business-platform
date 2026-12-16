<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\Staff;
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

    public function test_clinic_staff_appointment_dashboard_and_patient_picker_are_limited_to_their_own_patients(): void
    {
        [$tenant, $staffA, $staffB, $manager, $ownConversation, $otherConversation] = $this->clinicWorkspace();

        [$staffMemberA, $staffMemberB, $ownAppointment, $otherAppointment, $service] = TenantContext::runForTenant($tenant->id, function () use ($staffA, $staffB, $ownConversation, $otherConversation): array {
            $staffMemberA = Staff::query()->create(['name' => 'Practitioner A', 'user_id' => $staffA->id, 'active' => true]);
            $staffMemberB = Staff::query()->create(['name' => 'Practitioner B', 'user_id' => $staffB->id, 'active' => true]);
            $service = Service::query()->create([
                'name' => 'General Consultation',
                'price_amount' => '2000.00',
                'currency' => 'PKR',
                'duration_minutes' => 30,
                'active' => true,
            ]);

            $createAppointment = function (Conversation $conversation, Staff $staff, string $key) use ($service): Appointment {
                $start = now()->addDays(2);

                return Appointment::query()->create([
                    'customer_id' => $conversation->customer_id,
                    'service_id' => $service->id,
                    'staff_id' => $staff->id,
                    'service_name' => 'General Consultation',
                    'price_amount' => '2000.00',
                    'currency' => 'PKR',
                    'duration_minutes' => 30,
                    'starts_at' => $start,
                    'ends_at' => $start->copy()->addMinutes(30),
                    'reserved_starts_at' => $start,
                    'reserved_ends_at' => $start->copy()->addMinutes(30),
                    'status' => 'confirmed',
                    'source' => 'dashboard',
                    'idempotency_key' => $key,
                ]);
            };

            return [
                $staffMemberA,
                $staffMemberB,
                $createAppointment($ownConversation, $staffMemberA, 'clinic-privacy-own-appointment'),
                $createAppointment($otherConversation, $staffMemberB, 'clinic-privacy-other-appointment'),
                $service,
            ];
        });

        $this->actingAs($staffA)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/appointments')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Business/Appointments/Index')
            ->has('appointments', 1)
            ->where('appointments.0.id', $ownAppointment->id)
            ->has('customers', 1)
            ->has('staff', 1)
            ->where('staff.0.id', $staffMemberA->id));

        $this->getJson('/business/appointments/availability?service_id='.$service->id.'&date='.now()->addDays(2)->toDateString().'&staff_id='.$staffMemberB->id)
            ->assertUnprocessable();

        $this->post('/business/appointments/holds', [
            'customer_id' => $ownConversation->customer_id,
            'service_id' => $service->id,
            'staff_id' => $staffMemberB->id,
            'starts_at' => now()->addDays(3)->utc()->format('Y-m-d\\TH:i:sP'),
            'idempotency_key' => 'clinic-privacy-foreign-staff-hold',
            'source' => 'dashboard',
        ])->assertSessionHasErrors('staff_id');

        $this->post('/business/appointments/holds', [
            'customer_id' => $otherConversation->customer_id,
            'service_id' => $service->id,
            'staff_id' => $staffMemberA->id,
            'starts_at' => now()->addDays(3)->utc()->format('Y-m-d\\TH:i:sP'),
            'idempotency_key' => 'clinic-privacy-foreign-patient-hold',
            'source' => 'dashboard',
        ])->assertNotFound();

        $this->actingAs($manager)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/appointments')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Business/Appointments/Index')
            ->has('appointments', 2)
            ->has('customers', 3)
            ->has('staff', 2));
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
        $this->activatePaidWorkspace($tenant);
        $tenant->users()->attach($staffB->id, ['role' => 'staff', 'status' => 'active']);
        $tenant->users()->attach($manager->id, ['role' => 'manager', 'status' => 'active']);

        [$own, $other, $unassigned] = TenantContext::runForTenant($tenant->id, function () use ($staffA, $staffB): array {
            $create = function (string $phone, ?int $assignedUserId): Conversation {
                $customer = Customer::query()->create(['whatsapp_wa_id' => $phone]);

                return Conversation::query()->create([
                    'customer_id' => $customer->id,
                    'status' => 'open',
                    'automation_state' => 'AUTO_ACTIVE',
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
