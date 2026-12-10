<?php

namespace Tests\Unit\Security;

use App\Services\Security\TwoFactorService;
use PHPUnit\Framework\TestCase;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorServiceTest extends TestCase
{
    public function test_totp_verification_returns_the_matching_unix_time_step(): void
    {
        $service = new TwoFactorService(new Google2FA());
        $google2fa = new Google2FA();
        $secret = $service->generateSecret();
        $currentStep = intdiv(time(), 30);
        $code = $google2fa->getCurrentOtp($secret);

        $this->assertSame(
            $currentStep,
            $service->verifyCodeAndGetTimeStep($secret, $code)
        );
    }

    public function test_totp_verification_rejects_malformed_codes(): void
    {
        $service = new TwoFactorService(new Google2FA());
        $secret = $service->generateSecret();

        $this->assertNull($service->verifyCodeAndGetTimeStep($secret, '12345'));
        $this->assertNull($service->verifyCodeAndGetTimeStep($secret, '1234567'));
        $this->assertNull($service->verifyCodeAndGetTimeStep($secret, 'abcdef'));
    }
}
