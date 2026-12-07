<?php
namespace App\Http\Controllers;
use App\Models\AuditEvent;
use App\Models\SupportAccessGrant;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
class SupportAccessController extends Controller {
 private const SCOPES=['business_profile','business_hours','catalog_configuration','booking_configuration','integration_health'];
 public function tenantIndex(): Response {
  $id=app(TenantContext::class)->id();
  return Inertia::render('Business/SupportAccess',['grants'=>SupportAccessGrant::where('tenant_id',$id)->with('requester:id,name,email','decider:id,name,email','revoker:id,name,email')->latest()->get(),'allowedScopes'=>self::SCOPES]);
 }
 public function requestAccess(Request $request): RedirectResponse {
  $v=$request->validate(['purpose'=>['required','string','min:10','max:1000'],'scopes'=>['required','array','min:1','max:5'],'scopes.*'=>['required','string',Rule::in(self::SCOPES),'distinct'],'duration_hours'=>['required','integer','min:1','max:4']]);
  $id=app(TenantContext::class)->id();
  DB::transaction(function() use($request,$v,$id): void {
   $g=SupportAccessGrant::create(['tenant_id'=>$id,'requested_by_user_id'=>$request->user()->getKey(),'purpose'=>trim($v['purpose']),'scopes'=>array_values(array_unique($v['scopes'])),'duration_hours'=>$v['duration_hours'],'status'=>'requested']);
   $this->audit($request,$g,'tenant.support_access.requested',['scopes'=>$g->scopes,'duration_hours'=>$g->duration_hours]);
  });
  return back()->with('success','Request submitted. No access is granted until a Platform Owner approves it.');
 }
 public function platformIndex(): Response {
  return Inertia::render('Platform/SupportAccess',['grants'=>SupportAccessGrant::with('tenant:id,name,slug','requester:id,name,email','decider:id,name,email','revoker:id,name,email')->latest()->paginate(30)]);
 }
 public function approve(Request $request,SupportAccessGrant $grant): RedirectResponse {
  DB::transaction(function() use($request,$grant): void {
   $g=SupportAccessGrant::whereKey($grant->getKey())->lockForUpdate()->firstOrFail(); abort_unless($g->status==='requested',409);
   $tenant=Tenant::whereKey($g->tenant_id)->lockForUpdate()->firstOrFail(); abort_unless($tenant->status==='active',409,'The business workspace is not active.');
   $membership=DB::table('tenant_user')->where('tenant_id',$g->tenant_id)->where('user_id',$g->requested_by_user_id)->first();
   abort_unless($membership && $membership->status==='active' && $membership->role==='business_admin',409,'The requesting business administrator no longer has active access.');
   $g->update(['status'=>'approved','decided_by_user_id'=>$request->user()->getKey(),'approved_at'=>now(),'expires_at'=>now()->addHours($g->duration_hours)]);
   $this->audit($request,$g,'platform.support_access.approved',['scopes'=>$g->scopes,'duration_hours'=>$g->duration_hours,'expires_at'=>$g->expires_at->toISOString()]);
  });
  return back()->with('success','Approval recorded with automatic expiry. This does not enable impersonation or data access.');
 }
 public function reject(Request $request,SupportAccessGrant $grant): RedirectResponse {
  DB::transaction(function() use($request,$grant): void {
   $g=SupportAccessGrant::whereKey($grant->getKey())->lockForUpdate()->firstOrFail(); abort_unless($g->status==='requested',409);
   $g->update(['status'=>'rejected','decided_by_user_id'=>$request->user()->getKey()]);
   $this->audit($request,$g,'platform.support_access.rejected',['scopes'=>$g->scopes]);
  });
  return back()->with('success','Request rejected.');
 }
 public function tenantRevoke(Request $request,SupportAccessGrant $grant): RedirectResponse {
  abort_unless($grant->tenant_id===app(TenantContext::class)->id(),404);
  $this->revoke($request,$grant,'tenant.support_access.revoked');
  return back()->with('success','Approval revoked.');
 }
 public function platformRevoke(Request $request,SupportAccessGrant $grant): RedirectResponse {
  $this->revoke($request,$grant,'platform.support_access.revoked');
  return back()->with('success','Approval revoked.');
 }
 private function revoke(Request $request,SupportAccessGrant $grant,string $event): void {
  DB::transaction(function() use($request,$grant,$event): void {
   $g=SupportAccessGrant::whereKey($grant->getKey())->lockForUpdate()->firstOrFail(); abort_unless($g->status==='approved' && $g->revoked_at===null,409);
   $g->update(['status'=>'revoked','revoked_by_user_id'=>$request->user()->getKey(),'revoked_at'=>now()]);
   $this->audit($request,$g,$event,['scopes'=>$g->scopes]);
  });
 }
 private function audit(Request $request,SupportAccessGrant $g,string $event,array $metadata): void {
  AuditEvent::create(['tenant_id'=>$g->tenant_id,'actor_user_id'=>$request->user()->getKey(),'event'=>$event,'subject_type'=>'support_access_grant','subject_id'=>(string)$g->getKey(),'ip_address'=>$request->ip(),'user_agent'=>substr((string)$request->userAgent(),0,1000),'metadata'=>$metadata,'created_at'=>now()]);
 }
}