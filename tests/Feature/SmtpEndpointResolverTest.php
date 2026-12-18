<?php

namespace Tests\Feature;

use App\Services\Mail\SmtpEndpointResolver;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SmtpEndpointResolverTest extends TestCase
{
    public function test_public_dns_hostname_is_pinned_to_an_address_while_tls_keeps_the_hostname(): void
    {
        $resolver = new SmtpEndpointResolver(
            static fn (string $host): array => [
                ['ip' => '93.184.216.34', 'type' => 'A'],
                ['ip' => '1.1.1.1', 'type' => 'A'],
            ],
        );

        $this->assertSame([
            'connect_host' => '93.184.216.34',
            'peer_name' => 'smtp.example.com',
        ], $resolver->resolve('smtp.example.com'));
    }

    public function test_private_reserved_and_special_use_ipv4_addresses_are_rejected(): void
    {
        $resolver = new SmtpEndpointResolver();

        foreach ([
            '127.0.0.1',
            '10.0.0.1',
            '169.254.169.254',
            '100.64.0.1',
            '192.0.2.10',
            '198.18.0.1',
            '203.0.113.10',
            '224.0.0.1',
        ] as $host) {
            try {
                $resolver->resolve($host);
                $this->fail('Expected private or reserved SMTP host to be rejected: '.$host);
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_hostname_is_rejected_when_any_dns_answer_is_private(): void
    {
        $resolver = new SmtpEndpointResolver(
            static fn (string $host): array => [
                ['ip' => '8.8.8.8', 'type' => 'A'],
                ['ip' => '10.10.0.5', 'type' => 'A'],
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $resolver->resolve('smtp.example.com');
    }

    public function test_reserved_local_and_test_hostnames_are_rejected_without_dns_lookup(): void
    {
        $resolver = new SmtpEndpointResolver(
            static function (string $host): array {
                throw new \RuntimeException('DNS lookup should not run for reserved hostnames.');
            },
        );

        foreach (['localhost', 'smtp.local', 'smtp.internal', 'smtp.example.test'] as $host) {
            try {
                $resolver->resolve($host);
                $this->fail('Expected reserved SMTP hostname to be rejected: '.$host);
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }
}
