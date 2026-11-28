<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Application\DTOs;

/**
 * Command for the Task 11.4 canonical enrollment orchestration.
 *
 * The enrollment data is the existing canonical DTO. Account options are
 * explicit and optional. Actor, tenant, role, purpose and invitation secrets
 * are never accepted from the caller.
 */
final readonly class EnrollmentOrchestrationCommand
{
    public function __construct(
        public CreateEnrollmentData $enrollment,
        public ?StudentAccountRequest $studentAccount = null,
        public ?GuardianAccountRequest $guardianAccount = null,
    ) {
    }

    public function hasAccountRequest(): bool
    {
        return $this->studentAccount !== null || $this->guardianAccount !== null;
    }

    public static function withoutAccounts(CreateEnrollmentData $enrollment): self
    {
        return new self($enrollment);
    }
}
