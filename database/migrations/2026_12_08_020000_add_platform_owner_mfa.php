<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('platform_mfa_secret')->nullable();
            $table->timestamp('platform_mfa_enabled_at')->nullable();
        });

        Schema::create('platform_mfa_recovery_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash', 64)->unique();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_mfa_recovery_codes');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['platform_mfa_secret', 'platform_mfa_enabled_at']);
        });
    }
};
