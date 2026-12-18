<?php

namespace App\Services\Mail;

use InvalidArgumentException;
use Closure;

class SmtpEndpointResolver
{
    private Closure $dnsLookup;

    public function __construct(?Closure $dnsLookup = null)
    {
        $this->dnsLookup = $dnsLookup ?? static fn (string $host): array => dns_get_record($host, DNS_A) ?: [];
    }

    /**
     * Resolve once and pin the SMTP socket to a public IPv4 address. TLS still
     * verifies the original DNS name, preventing DNS rebinding to private hosts.
     *
     * @return array{connect_host: string, peer_name: string}
     */
    public function resolve(string $host): array
    {
        $host = trim($host);
        if ($host === '') {
            throw new InvalidArgumentException('Enter a valid public SMTP host.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (! $this->isPublicIpv4($host)) {
                throw new InvalidArgumentException('SMTP hosts must resolve to a public IPv4 address.');
            }

            return ['connect_host' => $host, 'peer_name' => $host];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || ! str_contains($host, '.')) {
            throw new InvalidArgumentException('Enter a public SMTP DNS hostname or public IPv4 address.');
        }

        $hostname = strtolower(rtrim($host, '.'));
        foreach (['.localhost', '.local', '.internal', '.home', '.lan', '.test', '.example', '.invalid', '.onion', '.arpa'] as $suffix) {
            if ($hostname === ltrim($suffix, '.') || str_ends_with($hostname, $suffix)) {
                throw new InvalidArgumentException('Private and reserved SMTP hostnames are not allowed.');
            }
        }

        try {
            $records = ($this->dnsLookup)($hostname);
        } catch (\Throwable) {
            throw new InvalidArgumentException('The SMTP hostname could not be resolved to a public address.');
        }

        $addresses = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = is_array($record) ? ($record['ip'] ?? null) : null;
            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }

        $addresses = array_values(array_unique($addresses));
        if ($addresses === []) {
            throw new InvalidArgumentException('The SMTP hostname must resolve to a public IPv4 address.');
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicIpv4($address)) {
                throw new InvalidArgumentException('SMTP hostnames resolving to private or reserved networks are not allowed.');
            }
        }

        return ['connect_host' => $addresses[0], 'peer_name' => $hostname];
    }

    private function isPublicIpv4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        $number = unpack('N', $packed)[1];
        foreach ([
            '0.0.0.0/8',
            '100.64.0.0/10',
            '192.0.0.0/24',
            '192.0.2.0/24',
            '192.88.99.0/24',
            '198.18.0.0/15',
            '198.51.100.0/24',
            '203.0.113.0/24',
            '224.0.0.0/4',
        ] as $cidr) {
            [$network, $prefix] = explode('/', $cidr);
            $networkNumber = unpack('N', inet_pton($network))[1];
            $mask = (0xFFFFFFFF << (32 - (int) $prefix)) & 0xFFFFFFFF;
            if (($number & $mask) === ($networkNumber & $mask)) {
                return false;
            }
        }

        return true;
    }
}
