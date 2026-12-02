<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;

return new class extends Migration {
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION protect_junction_internal_workspace()
                RETURNS trigger AS $$
                BEGIN
                    IF OLD.is_internal = TRUE THEN
                        IF TG_OP = 'DELETE' THEN
                            RAISE EXCEPTION 'The Junction Systems internal workspace cannot be deleted';
                        END IF;

                        IF NEW.status <> 'active'
                            OR NEW.is_internal IS DISTINCT FROM TRUE
                            OR NEW.internal_key IS DISTINCT FROM 'junction-systems' THEN
                            RAISE EXCEPTION 'The Junction Systems internal workspace lifecycle is protected';
                        END IF;
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER tenants_protect_junction_internal_workspace
                BEFORE UPDATE OR DELETE ON tenants
                FOR EACH ROW EXECUTE FUNCTION protect_junction_internal_workspace();
            SQL);

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER tenants_protect_junction_internal_workspace_update
                BEFORE UPDATE OF status, is_internal, internal_key ON tenants
                FOR EACH ROW
                WHEN OLD.is_internal = 1
                    AND (NEW.status <> 'active'
                        OR NEW.is_internal <> 1
                        OR NEW.internal_key IS NOT 'junction-systems')
                BEGIN
                    SELECT RAISE(ABORT, 'The Junction Systems internal workspace lifecycle is protected');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER tenants_protect_junction_internal_workspace_delete
                BEFORE DELETE ON tenants
                FOR EACH ROW
                WHEN OLD.is_internal = 1
                BEGIN
                    SELECT RAISE(ABORT, 'The Junction Systems internal workspace cannot be deleted');
                END;
            SQL);
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS tenants_protect_junction_internal_workspace ON tenants');
            DB::unprepared('DROP FUNCTION IF EXISTS protect_junction_internal_workspace()');
        }

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS tenants_protect_junction_internal_workspace_update');
            DB::unprepared('DROP TRIGGER IF EXISTS tenants_protect_junction_internal_workspace_delete');
        }
    }
};
