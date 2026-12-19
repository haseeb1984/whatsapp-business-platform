<?php

namespace App\Database\Connections;

use Illuminate\Database\PostgresConnection;

class NeonPostgresConnection extends PostgresConnection
{
    /**
     * Expose the underlying PostgreSQL dialect to Laravel and application code.
     *
     * The internal "neon" driver name only selects the custom connector; query,
     * schema, migration, and feature checks must still see PostgreSQL.
     */
    public function getDriverName(): string
    {
        return 'pgsql';
    }
}
