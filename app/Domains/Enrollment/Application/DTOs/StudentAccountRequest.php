<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Application\DTOs;

use App\Domains\User\DTOs\StudentEligibilityEvidence;

/**
 * Explicit, opt-in Student account request for one enrolled Student.
 *
 * Identity fields are application evidence, not authorization. The Task 11.2
 * service still performs the Task 11.1 school-scoped identity checks before it
 * creates or reuses an account.
 */
final readonly class StudentAccountRequest
{
    public function __construct(
        public StudentEligibilityEvidence $eligibilityEvidence,
        public string $email,
        public string $firstName,
        public string $lastName,
        public ?string $phone = null,
    ) {
    }
}
