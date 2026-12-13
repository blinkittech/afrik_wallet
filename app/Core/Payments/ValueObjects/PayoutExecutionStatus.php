<?php

namespace App\Core\Payments\ValueObjects;

enum PayoutExecutionStatus: string
{
    case PENDING = 'pending';
    case PROCESSING = 'processing';
    case SUCCESSFUL = 'successful';
    case FAILED = 'failed';
    case UNKNOWN = 'unknown';
}
