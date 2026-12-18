<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ReadinessController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::connection()->select('SELECT 1');
            $databaseReady = true;
        } catch (Throwable) {
            $databaseReady = false;
        }

        $migrationsReady = false;
        if ($databaseReady) {
            try {
                $migrationTable = (string) config('database.migrations.table', 'migrations');
                if ($migrationTable !== '' && Schema::hasTable($migrationTable)) {
                    $appliedMigrations = DB::table($migrationTable)->pluck('migration')->all();
                    $availableMigrations = array_keys(app('migrator')->getMigrationFiles([database_path('migrations')]));
                    $migrationsReady = array_diff($availableMigrations, $appliedMigrations) === [];
                }
            } catch (Throwable) {
                $migrationsReady = false;
            }
        }

        $queueReady = false;
        if ($databaseReady) {
            try {
                $queueTable = config('queue.connections.database.table', 'jobs');
                $queueReady = config('queue.default') !== 'database'
                    || (is_string($queueTable)
                        && $queueTable !== ''
                        && Schema::hasColumns($queueTable, [
                            'id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at',
                        ]));
            } catch (Throwable) {
                $queueReady = false;
            }
        }

        $ready = $databaseReady && $migrationsReady && $queueReady;

        return response()->json([
            'status' => $ready ? 'ready' : 'degraded',
            'checks' => [
                'database' => $databaseReady,
                'migrations' => $migrationsReady,
                'queue_storage' => $queueReady,
            ],
        ], $ready ? 200 : 503);
    }
}
