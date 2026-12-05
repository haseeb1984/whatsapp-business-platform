<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('conversation_notes', function (Blueprint $table): void {
            $table->dropForeign(['created_by_user_id']);
            $table->foreignId('created_by_user_id')->nullable()->change();
            $table->foreign('created_by_user_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('conversation_notes')->whereNull('created_by_user_id')->exists()) {
            throw new RuntimeException('Cannot roll back system-authored notes while notes without a user author exist. Reassign them before rollback.');
        }

        Schema::table('conversation_notes', function (Blueprint $table): void {
            $table->dropForeign(['created_by_user_id']);
            $table->foreignId('created_by_user_id')->nullable(false)->change();
            $table->foreign('created_by_user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }
};
