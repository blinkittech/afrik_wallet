<?php

namespace App\Middleware\Providers\Adapters\CamPay;

use RuntimeException;

final class CamPayVerificationException extends RuntimeException
{
    public function __construct(
        public readonly string $stage,
        public readonly ?int $httpStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('CamPay verification failed during '.$stage.'.', 0, $previous);
    }
}
