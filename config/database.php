<?php
return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql', 'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'), 'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'whatsapp_business'), 'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''), 'charset' => 'utf8', 'prefix' => '',
            // Keep endpoint fallback available when existing deployments still use DB_CONNECTION=pgsql.
            'neon_endpoint' => env('DB_ENDPOINT'),
            'prefix_indexes' => true, 'search_path' => 'public', 'sslmode' => env('DB_SSLMODE', 'require'),
        ],
        'neon' => [
            // Internal driver key selects the Neon connector; its connection
            // class reports the PostgreSQL dialect to Laravel.
            'driver' => 'neon', 'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'), 'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'whatsapp_business'), 'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''), 'charset' => 'utf8', 'prefix' => '',
            // Neon endpoint routing fallback for hosts whose PDO/libpq lacks TLS SNI support.
            'neon_endpoint' => env('DB_ENDPOINT'),
            'prefix_indexes' => true, 'search_path' => 'public', 'sslmode' => env('DB_SSLMODE', 'require'),
        ],
        'sqlite' => [
            'driver' => 'sqlite', 'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '', 'foreign_key_constraints' => true,
        ],
    ],
    'migrations' => ['table' => 'migrations', 'update_date_on_publish' => true],
];
