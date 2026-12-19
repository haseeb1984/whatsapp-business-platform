<?php
namespace Tests\Feature;
use App\Models\AuditEvent;
use App\Models\SupportAccessGrant;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class SupportAccessGrantTest extends TestCase {
 use RefreshDatabase;
 public function test_tenant_admin_requests_scoped_support_window_and_platform_owner_approves_with_expiry(): void {
  [$tenant,$owner]=$this->tenantAndOwner(); config(['platform.admin_emails'=>['platform@example.test']]); $platform=$this->user('platform@example.test');
  $this->actingAs($owner)->withSession(['current_tenant_id'=>$tenant->id])->post('/business/support-access',['purpose'=>'Help diagnose the calendar connection health indicator.','scopes'=>['integration_health','booking_configuration'],'duration_hours'=>2])->assertRedirect();
  $grant=SupportAccessGrant::firstOrFail(); $this->assertSame('requested',$grant->status); $this->assertSame($tenant->id,$grant->tenant_id);
  $this->actingAs($platform)->withSession(['platform_mfa_verified_user_id' => (string) $platform->id])->post('/platform/support-access/'.$grant->id.'/approve')->assertRedirect();
  $grant->refresh(); $this->assertSame('approved',$grant->status); $this->assertTrue($grant->expires_at->equalTo($grant->approved_at->addHours(2))); $this->assertTrue($grant->isActive());
  $this->assertSame(2,AuditEvent::where('subject_id',$grant->id)->whereIn('event',['tenant.support_access.requested','platform.support_access.approved'])->count());
 }
 public function test_tenant_admin_can_revoke_approval_and_expired_window_is_inactive(): void {
  [$tenant,$owner]=$this->tenantAndOwner(); $grant=SupportAccessGrant::create(['tenant_id'=>$tenant->id,'requested_by_user_id'=>$owner->id,'purpose'=>'Review the business profile configuration issue.','scopes'=>['business_profile'],'duration_hours'=>1,'status'=>'approved','approved_at'=>now()->subHours(2),'expires_at'=>now()->subHour()]);
  $this->assertFalse($grant->isActive()); $grant->update(['approved_at'=>now(),'expires_at'=>now()->addHour()]);
  $this->actingAs($owner)->withSession(['current_tenant_id'=>$tenant->id])->post('/business/support-access/'.$grant->id.'/revoke')->assertRedirect();
  $grant->refresh(); $this->assertSame('revoked',$grant->status); $this->assertFalse($grant->isActive()); $this->assertSame(1,AuditEvent::where('subject_id',$grant->id)->where('event','tenant.support_access.revoked')->count());
 }
 public function test_staff_cannot_revoke_and_other_tenant_cannot_revoke_grant(): void {
  [$tenant,$owner]=$this->tenantAndOwner(); $staff=$this->user('staff@example.test'); $tenant->users()->attach($staff->id,['role'=>'staff','status'=>'active']);
  $grant=SupportAccessGrant::create(['tenant_id'=>$tenant->id,'requested_by_user_id'=>$owner->id,'purpose'=>'Review the connection health for this support issue.','scopes'=>['integration_health'],'duration_hours'=>1,'status'=>'approved','approved_at'=>now(),'expires_at'=>now()->addHour()]);
  $this->actingAs($staff)->withSession(['current_tenant_id'=>$tenant->id])->post('/business/support-access/'.$grant->id.'/revoke')->assertForbidden();
  $other=Tenant::create(['name'=>'Other','slug'=>'other-'.random_int(1000,9999)]); $otherOwner=$this->user('other@example.test'); $other->users()->attach($otherOwner->id,['role'=>'business_admin','status'=>'active']); $this->activatePaidWorkspace($other);
  $this->actingAs($otherOwner)->withSession(['current_tenant_id'=>$other->id])->post('/business/support-access/'.$grant->id.'/revoke')->assertNotFound(); $this->assertSame('approved',$grant->fresh()->status);
 }
 public function test_platform_admin_cannot_approve_already_decided_request(): void {
  [$tenant,$owner]=$this->tenantAndOwner(); config(['platform.admin_emails'=>['platform@example.test']]); $platform=$this->user('platform@example.test');
  $grant=SupportAccessGrant::create(['tenant_id'=>$tenant->id,'requested_by_user_id'=>$owner->id,'purpose'=>'Review integration health and business configuration.','scopes'=>['integration_health'],'duration_hours'=>1,'status'=>'rejected']);
  $this->actingAs($platform)->withSession(['platform_mfa_verified_user_id' => (string) $platform->id])->post('/platform/support-access/'.$grant->id.'/approve')->assertStatus(409); $this->assertSame('rejected',$grant->fresh()->status);
 }

 public function test_platform_owner_can_view_only_active_tenant_approved_diagnostic_scopes(): void {
  [$tenant,$owner]=$this->tenantAndOwner(); config(['platform.admin_emails'=>['platform@example.test']]); $platform=$this->user('platform@example.test');
  $grant=SupportAccessGrant::create(['tenant_id'=>$tenant->id,'requested_by_user_id'=>$owner->id,'purpose'=>'Review integration health for the reported connection issue.','scopes'=>['integration_health'],'duration_hours'=>1,'status'=>'approved','approved_at'=>now(),'expires_at'=>now()->addHour()]);
  $this->actingAs($platform)->withSession(['platform_mfa_verified_user_id' => (string) $platform->id])->get('/platform/support-access/'.$grant->id.'/diagnostics')->assertOk()->assertInertia(fn($page)=>$page->component('Platform/SupportAccessDiagnostics')->where('tenant.name',$tenant->name)->has('diagnostics.integration_health')->missing('diagnostics.business_profile'));
  $grant->update(['expires_at'=>now()->subMinute()]);
  $this->actingAs($platform)->withSession(['platform_mfa_verified_user_id' => (string) $platform->id])->get('/platform/support-access/'.$grant->id.'/diagnostics')->assertForbidden();
  $grant->update(['expires_at'=>now()->addHour(),'status'=>'revoked','revoked_at'=>now()]);
  $this->actingAs($platform)->withSession(['platform_mfa_verified_user_id' => (string) $platform->id])->get('/platform/support-access/'.$grant->id.'/diagnostics')->assertForbidden();
  $this->assertSame(1,AuditEvent::where('subject_id',$grant->id)->where('event','platform.support_access.diagnostics_viewed')->count());
 }


 public function test_platform_support_diagnostics_are_denied_after_requesting_admin_loses_membership(): void {
  [$tenant,$owner]=$this->tenantAndOwner(); config(['platform.admin_emails'=>['platform@example.test']]); $platform=$this->user('platform@example.test');
  $grant=SupportAccessGrant::create(['tenant_id'=>$tenant->id,'requested_by_user_id'=>$owner->id,'purpose'=>'Review integration health for the reported connection issue.','scopes'=>['integration_health'],'duration_hours'=>2,'status'=>'approved','approved_at'=>now(),'expires_at'=>now()->addHours(2)]);
  $tenant->users()->updateExistingPivot($owner->id,['role'=>'staff']);
  $this->actingAs($platform)->withSession(['platform_mfa_verified_user_id' => (string) $platform->id])->get('/platform/support-access/'.$grant->id.'/diagnostics')->assertForbidden();
  $this->assertSame(0,AuditEvent::where('subject_id',$grant->id)->where('event','platform.support_access.diagnostics_viewed')->count());
 }

 public function test_tenant_cannot_request_unknown_scope_or_duration_outside_one_to_four_hours(): void {
  [$tenant,$owner]=$this->tenantAndOwner();
  $this->actingAs($owner)->withSession(['current_tenant_id'=>$tenant->id])
   ->post('/business/support-access',['purpose'=>'Need help checking our integration configuration.','scopes'=>['integration_health','customer_messages'],'duration_hours'=>5])
   ->assertSessionHasErrors(['scopes.1','duration_hours']);
  $this->assertSame(0,SupportAccessGrant::count());
 }
 private function tenantAndOwner(): array { $owner=$this->user('owner'.random_int(100,999).'@example.test'); $tenant=Tenant::create(['name'=>'Support Tenant','slug'=>'support-'.random_int(1000,9999)]); $tenant->users()->attach($owner->id,['role'=>'business_admin','status'=>'active']); $this->activatePaidWorkspace($tenant); return [$tenant,$owner]; }
 private function user(string $email): User { $u=User::create(['name'=>'Test User','email'=>$email,'password'=>'StrongPassword123']); $u->forceFill(['email_verified_at'=>now()])->save(); if(in_array(mb_strtolower($email),config('platform.admin_emails',[]),true)){ $u->forceFill(['platform_mfa_secret'=>app(\App\Support\Security\Totp::class)->generateSecret(),'platform_mfa_enabled_at'=>now()])->save(); } return $u; }
}
