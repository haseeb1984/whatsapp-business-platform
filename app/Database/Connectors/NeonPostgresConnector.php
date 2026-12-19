<?php

namespace App\\Database\\Connectors;

use Illuminate\\Database\\Connectors\\PostgresConnector;

class NeonPostgresConnector extends PostgresConnector
{
    /**
     * Add Neon's endpoint startup parameter without the PostgreSQL "-c" prefix.
     *
     * Neon requires the raw libpq startup option "endpoint=<id>" for clients
     * that cannot provide TLS SNI. Laravel's generic server_options adds "-c",
     * which is intended for PostgreSQL GUCs and is not Neon's documented format.
     */
    protected function getDsn(array $config)
    {
        $endpoint = $config['neon_endpoint'] ?? null;
        unset($config['neon_endpoint'], $config['server_options']);

        $dsn = parent::getDsn($config);

        if (is_string($endpoint) && preg_match('/^[a-z0-9-]+$/i', $endpoint)) {
            $dsn .= ";options='endpoint={$endpoint}'";
        }

        return $dsn;
    }
}
