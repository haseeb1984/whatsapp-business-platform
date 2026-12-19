<?php

namespace Tests\Feature;

use App\Database\Connectors\NeonPostgresConnector;
use App\Database\Connections\NeonPostgresConnection;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class NeonEndpointConfigurationTest extends TestCase
{
    public function test_neon_endpoint_is_passed_as_a_postgres_startup_option(): void
    {
        $config = [
            'host' => 'ep-test.us-east-2.aws.neon.tech',
            'port' => 5432,
            'database' => 'neondb',
            'charset' => 'utf8',
            'sslmode' => 'require',
            'neon_endpoint' => 'ep-test',
        ];

        $method = new ReflectionMethod(NeonPostgresConnector::class, 'getDsn');
        $dsn = $method->invoke(new NeonPostgresConnector(), $config);

        $this->assertStringContainsString("options='endpoint=ep-test'", $dsn);
    }

    public function test_neon_connection_selects_the_registered_neon_driver(): void
    {
        $this->assertSame('neon', config('database.connections.neon.driver'));
        $this->assertSame('pgsql', config('database.connections.pgsql.driver'));
    }

    public function test_neon_named_connection_uses_the_custom_postgres_connector(): void
    {
        if (env('NEON_CONNECTOR_TEST') !== '1') {
            $this->markTestSkipped('The Neon connector integration check runs in the PostgreSQL CI job.');
        }

        $connection = DB::connection('neon');

        $this->assertInstanceOf(NeonPostgresConnection::class, $connection);
        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame(1, (int) $connection->selectOne('select 1 as result')->result);
    }

    public function test_neon_connection_exposes_the_postgres_driver_dialect(): void
    {
        $connection = new NeonPostgresConnection(null, 'neondb', '', ['driver' => 'neon']);

        $this->assertSame('pgsql', $connection->getDriverName());
    }

    public function test_neon_endpoint_rejects_dsn_parameter_injection(): void
    {
        $config = [
            'host' => 'ep-test.us-east-2.aws.neon.tech',
            'port' => 5432,
            'database' => 'neondb',
            'charset' => 'utf8',
            'sslmode' => 'require',
            'neon_endpoint' => "ep-test;sslmode=disable",
        ];

        $method = new ReflectionMethod(NeonPostgresConnector::class, 'getDsn');
        $dsn = $method->invoke(new NeonPostgresConnector(), $config);

        $this->assertStringNotContainsString('endpoint=', $dsn);
        $this->assertStringNotContainsString('sslmode=disable', $dsn);
    }

    public function test_postgres_dsn_omits_neon_endpoint_option_when_not_configured(): void
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'whatsapp_business',
            'charset' => 'utf8',
            'sslmode' => 'require',
            'neon_endpoint' => null,
        ];

        $method = new ReflectionMethod(NeonPostgresConnector::class, 'getDsn');
        $dsn = $method->invoke(new NeonPostgresConnector(), $config);

        $this->assertStringNotContainsString('options=', $dsn);
    }
}
