<?php

namespace Tests\Unit\Providers;

use App\Middleware\Payments\ValueObjects\PayoutProviderError;
use App\Middleware\Contracts\Providers\PayoutProviderException;
use PHPUnit\Framework\TestCase;

class PayoutProviderExceptionTest extends TestCase
{
    public function test_confirmed_rejection_can_be_marked_as_definitive_non_acceptance(): void
    {
        $exception = new PayoutProviderException(PayoutProviderError::REJECTED, 'Provider confirmed rejection.', true);
        self::assertTrue($exception->definitiveNoAcceptance);
        self::assertSame(PayoutProviderError::REJECTED, $exception->error);
    }

    public function test_timeout_cannot_be_marked_as_definitive_non_acceptance(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PayoutProviderException(PayoutProviderError::TIMEOUT, 'Provider timed out.', true);
    }
}
