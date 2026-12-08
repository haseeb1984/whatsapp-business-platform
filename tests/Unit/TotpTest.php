<?php

namespace Tests\\Unit;

use App\\Support\\Security\\Totp;
use PHPUnit\\Framework\\TestCase;

class TotpTest extends TestCase
{
    public function test_totp_matches_rfc_6238_sha1_six_digit_vector(): void
    {
        $totp = new Totp;
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        $this->assertSame('287082', $totp->codeAtCounter($secret, 1));
        $this->assertTrue($totp->verify($secret, '287082', 59, 0));
    }

    public function test_totp_accepts_only_codes_within_the_configured_clock_window(): void
    {
        $totp = new Totp;
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $currentCode = $totp->codeAtCounter($secret, 10);

        $this->assertTrue($totp->verify($secret, $currentCode, 300, 0));
        $this->assertFalse($totp->verify($secret, $currentCode, 600, 0));
        $this->assertFalse($totp->verify($secret, '12345', 300));
        $this->assertFalse($totp->verify('invalid', '123456', 300));
    }

    public function test_generated_secret_is_suitable_for_authenticator_apps(): void
    {
        $totp = new Totp;
        $secret = $totp->generateSecret();

        $this->assertSame(52, strlen($secret));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]+$/', $secret);
        $this->assertTrue($totp->verify($secret, $totp->codeAtCounter($secret, 100), 3000, 0));
        $this->assertStringStartsWith('otpauth://totp/', $totp->provisioningUri($secret, 'admin@example.test'));
    }
}
