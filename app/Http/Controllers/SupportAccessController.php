<?php
namespace App\Http\Controllers;
use App\Models\AuditEvent;
use App\Models\SupportAccessGrant;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

 public function diagnostics(Request $request,SupportAccessGrant $grant): Response {
  [$grantData,$tenantData,$summary]=DB::transaction(function() use($request,$grant): array {
   $activeGrant=SupportAccessGrant::whereKey($grant->getKey())->lockForUpdate()->firstOrFail();
   abort_unless($activeGrant->status==='approved' && $activeGrant->isActive(),403,'This support approval is expired or revoked.');
   $tenant=Tenant::query()->whereKey($activeGrant->tenant_id)->lockForUpdate()->firstOrFail();
   abort_unless($tenant->status==='active',403,'The business workspace is not active.');
   $requesterMembership=DB::table('tenant_user')->where('tenant_id',$activeGrant->tenant_id)->where('user_id',$activeGrant->requested_by_user_id)->lockForUpdate()->first();
   abort_unless($requesterMembership && $requesterMembership->status==='active' && $requesterMembership->role==='business_admin',403,'The business administrator who requested this support access no longer has active administrator access.');
   $summary=[];
   foreach($activeGrant->scopes as $scope) {
    abort_unless(in_array($scope,self::SCOPES,true),403,'The approval contains an unsupported scope.');
    $summary[$scope]=match($scope) {
     'business_profile'=>['workspace'=>['name'=>$tenant->name,'slug'=>$tenant->slug,'status'=>$tenant->status,'timezone'=>$tenant->timezone,'business_type'=>$tenant->business_type],'profile_records'=>$this->tenantTableCount('business_profiles',$tenant->id)],
     'business_hours'=>['configured_intervals'=>$this->tenantTableCount('business_hours',$tenant->id)],
     'catalog_configuration'=>['products'=>$this->tenantTableCount('products',$tenant->id),'services'=>$this->tenantTableCount('services',$tenant->id)],
     'booking_configuration'=>['booking_policies'=>$this->tenantTableCount('booking_policies',$tenant->id),'holidays'=>$this->tenantTableCount('business_holidays',$tenant->id)],
     'integration_health'=>['whatsapp_connections_by_status'=>$this->tenantStatusCounts('whatsapp_connections',$tenant->id),'calendar_connections_by_status'=>$this->tenantStatusCounts('google_calendar_connections',$tenant->id)],
    };
   }
   $this->audit($request,$activeGrant,'platform.support_access.diagnostics_viewed',['scopes'=>array_keys($summary)]);
   return [[
    'id'=>$activeGrant->id,'purpose'=>$activeGrant->purpose,'scopes'=>$activeGrant->scopes,
    'approved_at'=>$activeGrant->approved_at?->toISOString(),'expires_at'=>$activeGrant->expires_at?->toISOString(),
   ],['name'=>$tenant->name,'slug'=>$tenant->slug],$summary];
  });
  return Inertia::render('Platform/SupportAccessDiagnostics',['grant'=>$grantData,'tenant'=>$tenantData,'diagnostics'=>$summary]);
 }
 private function tenantTableCount(string $table,string $tenantId): int {
  return Schema::hasTable($table) ? (int) DB::table($table)->where('tenant_id',$tenantId)->count() : 0;
 }

 private function tenantStatusCounts(string $table,string $tenantId): array {
  if (!Schema::hasTable($table) || !Schema::hasColumn($table,'status')) return [];
  return DB::table($table)->where('tenant_id',$tenantId)->select('status',DB::raw('COUNT(*) as total'))->groupBy('status')->orderBy('status')->pluck('total','status')->map(fn($total)=>(int)$total)->all();
 }

 private function audit(Request $request,SupportAccessGrant $g,string $event,array $metadata): void {
  AuditEvent::create(['tenant_id'=>$g->tenant_id,'actor_user_id'=>$request->user()->getKey(),'event'=>$event,'subject_type'=>'support_access_grant','subject_id'=>(string)$g->getKey(),'ip_address'=>$request->ip(),'user_agent'=>substr((string)$request->userAgent(),0,1000),'metadata'=>$metadata,'created_at'=>now()]);
 }
}