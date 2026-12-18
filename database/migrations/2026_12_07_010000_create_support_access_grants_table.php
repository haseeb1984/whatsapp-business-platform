<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
 public function up(): void {
  Schema::create('support_access_grants', function (Blueprint $table): void {
   $table->uuid('id')->primary(); $table->uuid('tenant_id');
   $table->foreignId('requested_by_user_id')->constrained('users')->cascadeOnDelete();
   $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
   $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
   $table->string('purpose',1000); $table->json('scopes'); $table->unsignedSmallInteger('duration_hours')->default(1);
   $table->string('status',20)->default('requested'); $table->timestampTz('approved_at')->nullable();
   $table->timestampTz('expires_at')->nullable(); $table->timestampTz('revoked_at')->nullable(); $table->timestampsTz();
   $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
   $table->index(['tenant_id','status']); $table->index(['status','expires_at']);
  });
  if (DB::getDriverName()==='pgsql') {
   DB::statement("ALTER TABLE support_access_grants ADD CONSTRAINT support_access_grants_status_check CHECK (status IN ('requested','approved','rejected','revoked'))");
   DB::statement("ALTER TABLE support_access_grants ADD CONSTRAINT support_access_grants_duration_check CHECK (duration_hours BETWEEN 1 AND 4)");
  }
 }
 public function down(): void { Schema::dropIfExists('support_access_grants'); }
};