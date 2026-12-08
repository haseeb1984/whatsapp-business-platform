<?php

namespace App\\Support\\Security;

class Totp
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(int $length = 32): string
    {
        if ($length < 20 || $length > 64) {
            throw new \\InvalidArgumentException('TOTP secret length must be between 20 and 64 bytes.');
        }

        $bytes = random_bytes($length);
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $secret = '';
        foreach (str_split($bits, 5) as $chunk) {
            $secret .= self::BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $secret;
    }

    public function provisioningUri(string $secret, string $account, string $issuer = 'Junction WA'): string
    {
        $label = rawurlencode($issuer.':'.$account);

        return 'otpauth://totp/'.$label.'?'.http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => 6,
            'period' => 30,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function verify(string $secret, string $code, ?int $timestamp = null, int $window = 1): bool
    {
        return $this->matchingCounter($secret, $code, $timestamp, $window) !== null;
    }

    public function matchingCounter(string $secret, string $code, ?int $timestamp = null, int $window = 1): ?int
    {
        if (! preg_match('/^\\d{6}$/', $code) || $window < 0 || $window > 2 || strlen($this->decodeBase32($secret)) < 20) {
            return null;
        }

        $counter = intdiv($timestamp ?? time(), 30);

        for ($offset = -$window; $offset <= $window; $offset++) {
            $candidate = $counter + $offset;
            if ($candidate >= 0 && hash_equals($this->codeAtCounter($secret, $candidate), $code)) {
                return $candidate;
            }
        }

        return null;
    }

    public function codeAtCounter(string $secret, int $counter): string
    {
        $key = $this->decodeBase32($secret);
        if (strlen($key) < 20 || $counter < 0) {
            throw new \\InvalidArgumentException('A valid TOTP secret and counter are required.');
        }

        $message = pack('N2', ($counter >> 32) & 0xffffffff, $counter & 0xffffffff);
        $hash = hash_hmac('sha1', $message, $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $binary = unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff;

        return str_pad((string) ($binary % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    private function decodeBase32(string $secret): string
    {
        $secret = strtoupper(rtrim($secret, '='));
        if ($secret === '' || preg_match('/[^A-Z2-7]/', $secret)) {
            return '';
        }

        $bits = '';
        foreach (str_split($secret) as $character) {
            $bits .= str_pad(decbin(strpos(self::BASE32_ALPHABET, $character)), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr(bindec($chunk));
            }
        }

        return $bytes;
    }
}
