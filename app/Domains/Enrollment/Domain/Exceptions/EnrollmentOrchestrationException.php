<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Domain\Exceptions;

use App\Domains\Enrollment\Domain\Enums\EnrollmentOrchestrationRejectionCode;
use RuntimeException;

final class EnrollmentOrchestrationException extends RuntimeException
{
    public function __construct(
        public readonly EnrollmentOrchestrationRejectionCode $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function for(
        EnrollmentOrchestrationRejectionCode $reasonCode,
        string $message,
    ): self {
        return new self($reasonCode, $message);
    }
}
