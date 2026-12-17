<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX tenants_single_internal_workspace ON tenants (is_internal) WHERE is_internal = TRUE');
            return;
        }

        if ($driver === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX tenants_single_internal_workspace ON tenants (is_internal) WHERE is_internal = 1');
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS tenants_single_internal_workspace');
        }
    }
};
